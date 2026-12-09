<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Book;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BookController extends Controller
{
    /**
     * GET /api/books?genre=Fiksi&sort_by=title|stock&order=asc|desc
     */
    public function index(Request $request): JsonResponse
    {
        $params = $request->validate([
            'genre' => ['nullable', 'string', 'max:100'],
            'sort_by' => ['nullable', Rule::in(['title', 'stock'])],
            'order' => ['nullable', Rule::in(['asc', 'desc'])],
        ], [
            'sort_by.in' => 'sort_by harus "title" atau "stock".',
            'order.in' => 'order harus "asc" atau "desc".',
        ]);

        $sortBy = $params['sort_by'] ?? 'title';
        $order = $params['order'] ?? 'asc';

        $query = Book::query();

        if (! empty($params['genre'])) {
            $query->where('genre', $params['genre']);
        }

        $query->orderBy($sortBy, $order);
        if ($sortBy !== 'title') {
            $query->orderBy('title'); // urutan sekunder agar hasil stabil
        }

        return response()->json([
            'message' => 'Daftar buku.',
            'data' => $query->get(['id', 'title', 'genre', 'stock']),
        ]);
    }

    public function genres(): JsonResponse
    {
        return response()->json([
            'message' => 'Daftar genre.',
            'data' => Book::query()->distinct()->orderBy('genre')->pluck('genre'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'genre' => ['required', 'string', 'max:100'],
            'stock' => ['required', 'integer', 'min:0'],
        ], [
            'title.required' => 'Judul wajib diisi.',
            'genre.required' => 'Genre wajib diisi.',
            'stock.required' => 'Stok wajib diisi.',
            'stock.integer' => 'Stok harus berupa bilangan bulat.',
            'stock.min' => 'Stok tidak boleh negatif.',
        ]);

        $book = Book::create($data);

        return response()->json([
            'message' => 'Buku berhasil ditambahkan.',
            'data' => $book->only(['id', 'title', 'genre', 'stock']),
        ], 201);
    }

    public function destroy(Book $book): JsonResponse
    {
        $book->delete();

        return response()->json(['message' => 'Buku dihapus. Riwayat peminjaman tetap tersimpan.']);
    }
}
