<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\Loan;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LoanController extends Controller
{
    /** GET /api/loans : riwayat peminjaman (terbaru dulu). */
    public function index(): JsonResponse
    {
        $loans = Loan::with('items.book')->latest('id')->get();

        return response()->json([
            'message' => 'Riwayat peminjaman.',
            'data' => $loans->map(fn (Loan $loan) => $this->format($loan))->values(),
        ]);
    }

    public function show(Loan $loan): JsonResponse
    {
        return response()->json([
            'message' => 'Detail peminjaman.',
            'data' => $this->format($loan->load('items.book')),
        ]);
    }

    /**
     * POST /api/loans/preview
     * Validasi + ringkasan sebelum konfirmasi. TIDAK menyimpan apa pun dan TIDAK mengubah stok.
     */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(), $this->messages());
        $lines = $this->resolveLines($data['items'], lock: false);

        return response()->json([
            'message' => 'Ringkasan peminjaman. Belum disimpan; stok belum berubah.',
            'data' => [
                'borrower_name' => $data['borrower_name'],
                'borrower_phone' => $data['borrower_phone'],
                'due_date' => $data['due_date'],
                'items' => $lines->map(fn ($l) => [
                    'book_id' => $l['book']->id,
                    'title' => $l['book']->title,
                    'genre' => $l['book']->genre,
                    'quantity' => $l['quantity'],
                    'stock_available' => $l['book']->stock,
                ])->values(),
                'total_titles' => $lines->count(),
                'total_quantity' => $lines->sum('quantity'),
            ],
        ]);
    }

    /**
     * POST /api/loans
     * Satu transaksi DB: kunci baris buku -> cek stok semua judul -> simpan -> kurangi stok.
     * Jika satu saja judul tidak cukup, SEMUA dibatalkan (rollback) dan stok tetap.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules() + [
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ], $this->messages());

        $key = $data['idempotency_key'] ?? null;

        if ($key && $existing = Loan::with('items.book')->where('idempotency_key', $key)->first()) {
            return $this->duplicateResponse($existing);
        }

        try {
            $loan = DB::transaction(function () use ($data, $key, $request) {
                $lines = $this->resolveLines($data['items'], lock: true);

                $loan = Loan::create([
                    'user_id' => $request->user()->id,
                    'idempotency_key' => $key,
                    'borrower_name' => $data['borrower_name'],
                    'borrower_phone' => $data['borrower_phone'],
                    'due_date' => $data['due_date'],
                ]);

                foreach ($lines as $line) {
                    $loan->items()->create([
                        'book_id' => $line['book']->id,
                        'book_title' => $line['book']->title,
                        'book_genre' => $line['book']->genre,
                        'quantity' => $line['quantity'],
                    ]);
                    $line['book']->decrement('stock', $line['quantity']);
                }

                return $loan;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Dua request dengan key sama masuk bersamaan; yang kedua dianggap duplikat.
            if (! $key) {
                throw $e;
            }

            return $this->duplicateResponse(Loan::with('items.book')->where('idempotency_key', $key)->firstOrFail());
        }

        return response()->json([
            'message' => 'Peminjaman berhasil dicatat.',
            'data' => $this->format($loan->load('items.book')),
        ], 201);
    }

    private function rules(): array
    {
        return [
            'borrower_name' => ['required', 'string', 'max:100'],
            'borrower_phone' => ['required', 'string', 'max:30', 'regex:/^[0-9+\-\s()]{6,30}$/'],
            'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.book_id' => [
                'required', 'integer', 'distinct',
                Rule::exists('books', 'id')->whereNull('deleted_at'),
            ],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
        ];
    }

    private function messages(): array
    {
        return [
            'borrower_name.required' => 'Nama peminjam wajib diisi.',
            'borrower_phone.required' => 'Nomor telepon wajib diisi.',
            'borrower_phone.regex' => 'Nomor telepon hanya boleh berisi angka, spasi, +, -, dan tanda kurung (6-30 karakter).',
            'due_date.required' => 'Tanggal jatuh tempo wajib diisi.',
            'due_date.date_format' => 'Tanggal jatuh tempo harus berformat YYYY-MM-DD.',
            'due_date.after_or_equal' => 'Tanggal jatuh tempo tidak boleh sebelum hari ini.',
            'items.required' => 'Pilih minimal satu buku untuk dipinjam.',
            'items.array' => 'Daftar buku tidak valid.',
            'items.min' => 'Pilih minimal satu buku untuk dipinjam.',
            'items.*.book_id.required' => 'ID buku wajib diisi.',
            'items.*.book_id.integer' => 'ID buku harus berupa angka.',
            'items.*.book_id.distinct' => 'Buku yang sama tidak boleh dipilih lebih dari sekali.',
            'items.*.book_id.exists' => 'Buku tidak ditemukan atau sudah dihapus.',
            'items.*.quantity.required' => 'Jumlah pinjam wajib diisi.',
            'items.*.quantity.integer' => 'Jumlah pinjam harus berupa bilangan bulat.',
            'items.*.quantity.min' => 'Jumlah pinjam minimal 1.',
        ];
    }

    /**
     * Ambil buku (opsional dikunci), lalu pastikan stok cukup untuk SEMUA judul.
     * Mengumpulkan seluruh error stok sekaligus agar pesannya jelas.
     *
     * @return Collection<int, array{book: Book, quantity: int}>
     */
    private function resolveLines(array $items, bool $lock): Collection
    {
        $ids = collect($items)->pluck('book_id')->map(fn ($id) => (int) $id)->sort()->values();

        // Urut berdasarkan id agar penguncian konsisten (mencegah deadlock).
        $query = Book::whereIn('id', $ids)->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }
        $books = $query->get()->keyBy('id');

        $errors = [];
        $lines = collect();

        foreach ($items as $index => $item) {
            $book = $books->get((int) $item['book_id']);
            $quantity = (int) $item['quantity'];

            if (! $book) {
                $errors["items.$index.book_id"] = ['Buku tidak ditemukan atau sudah dihapus.'];

                continue;
            }

            if ($quantity > $book->stock) {
                $errors["items.$index.quantity"] = [
                    "Stok \"{$book->title}\" tidak cukup (tersedia {$book->stock}, diminta {$quantity}).",
                ];

                continue;
            }

            $lines->push(['book' => $book, 'quantity' => $quantity]);
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $lines;
    }

    private function duplicateResponse(Loan $loan): JsonResponse
    {
        return response()->json([
            'message' => 'Transaksi ini sudah dikonfirmasi sebelumnya; tidak diproses ulang dan stok tidak berubah lagi.',
            'duplicate' => true,
            'data' => $this->format($loan->loadMissing('items.book')),
        ], 200);
    }

    private function format(Loan $loan): array
    {
        return [
            'id' => $loan->id,
            'borrower_name' => $loan->borrower_name,
            'borrower_phone' => $loan->borrower_phone,
            'due_date' => $loan->due_date->format('Y-m-d'),
            'created_at' => $loan->created_at->toIso8601String(),
            'total_quantity' => (int) $loan->items->sum('quantity'),
            'items' => $loan->items->map(fn ($item) => [
                'book_id' => $item->book_id,
                'title' => $item->book_title,
                'genre' => $item->book_genre,
                'quantity' => $item->quantity,
                'book_deleted' => (bool) $item->book?->trashed(),
            ])->values(),
        ];
    }
}
