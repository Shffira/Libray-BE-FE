<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LibraryApiTest extends TestCase
{
    use RefreshDatabase;

    private function login(): User
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        return $user;
    }

    private function makeBook(string $title = 'Buku A', string $genre = 'Fiksi', int $stock = 5): Book
    {
        return Book::create(['title' => $title, 'genre' => $genre, 'stock' => $stock]);
    }

    private function loanPayload(array $items, array $override = []): array
    {
        return array_merge([
            'borrower_name' => 'Budi',
            'borrower_phone' => '081234567890',
            'due_date' => now()->addDays(7)->format('Y-m-d'),
            'items' => $items,
        ], $override);
    }

    // ---------- Auth ----------

    public function test_register_login_logout_flow(): void
    {
        $this->postJson('/api/register', [
            'name' => 'Mei', 'email' => 'mei@example.test',
            'password' => 'password123', 'password_confirmation' => 'password123',
        ])->assertCreated()->assertJsonStructure(['message', 'data' => ['user' => ['id', 'name', 'email'], 'token']]);

        $this->postJson('/api/login', ['email' => 'mei@example.test', 'password' => 'salah'])
            ->assertUnauthorized();

        $login = $this->postJson('/api/login', ['email' => 'mei@example.test', 'password' => 'password123'])
            ->assertOk();
        $token = $login->json('data.token');

        $this->withToken($token)->getJson('/api/books')->assertOk();
        $this->withToken($token)->postJson('/api/logout')->assertOk();

        app('auth')->forgetGuards(); // buang cache user di guard
        $this->withToken($token)->getJson('/api/books')->assertUnauthorized();
    }

    public function test_register_validation(): void
    {
        $this->postJson('/api/register', ['name' => '', 'email' => 'bukan-email', 'password' => '123'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'email', 'password']);
    }

    public function test_protected_endpoints_require_token(): void
    {
        $this->getJson('/api/books')->assertUnauthorized();
        $this->postJson('/api/books', [])->assertUnauthorized();
        $this->getJson('/api/loans')->assertUnauthorized();
        $this->postJson('/api/loans', [])->assertUnauthorized();
        $this->withToken('token-ngawur')->getJson('/api/books')->assertUnauthorized();
    }

    // ---------- Buku ----------

    public function test_create_list_filter_sort_and_delete_books(): void
    {
        $this->login();

        $this->postJson('/api/books', ['title' => 'Zebra', 'genre' => 'Fiksi', 'stock' => 2])->assertCreated();
        $this->makeBook('Apel', 'Fiksi', 9);
        $this->makeBook('Mangga', 'Sejarah', 4);

        $this->getJson('/api/books?sort_by=title&order=asc')
            ->assertJsonPath('data.*.title', ['Apel', 'Mangga', 'Zebra']);
        $this->getJson('/api/books?sort_by=title&order=desc')
            ->assertJsonPath('data.*.title', ['Zebra', 'Mangga', 'Apel']);
        $this->getJson('/api/books?sort_by=stock&order=asc')
            ->assertJsonPath('data.*.title', ['Zebra', 'Mangga', 'Apel']);
        $this->getJson('/api/books?sort_by=stock&order=desc')
            ->assertJsonPath('data.*.title', ['Apel', 'Mangga', 'Zebra']);
        $this->getJson('/api/books?genre=Sejarah')
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Mangga');
        $this->getJson('/api/books?sort_by=ngawur')->assertUnprocessable();

        $id = Book::where('title', 'Zebra')->value('id');
        $this->deleteJson("/api/books/{$id}")->assertOk();
        $this->getJson('/api/books')->assertJsonCount(2, 'data');
        $this->deleteJson("/api/books/{$id}")->assertNotFound();
        $this->deleteJson('/api/books/999999')->assertNotFound();
    }

    public function test_create_book_validation(): void
    {
        $this->login();

        $this->postJson('/api/books', ['title' => '', 'genre' => '', 'stock' => ''])
            ->assertUnprocessable()->assertJsonValidationErrors(['title', 'genre', 'stock']);
        $this->postJson('/api/books', ['title' => 'X', 'genre' => 'Y', 'stock' => -1])
            ->assertUnprocessable()->assertJsonValidationErrors(['stock']);
        $this->postJson('/api/books', ['title' => 'X', 'genre' => 'Y', 'stock' => 'abc'])
            ->assertUnprocessable()->assertJsonValidationErrors(['stock']);
    }

    // ---------- Peminjaman ----------

    public function test_loan_multiple_titles_decrements_stock_in_one_transaction(): void
    {
        $this->login();
        $a = $this->makeBook('A', 'Fiksi', 5);
        $b = $this->makeBook('B', 'Sejarah', 3);

        $this->postJson('/api/loans', $this->loanPayload([
            ['book_id' => $a->id, 'quantity' => 2],
            ['book_id' => $b->id, 'quantity' => 3],
        ]))->assertCreated()->assertJsonPath('data.total_quantity', 5);

        $this->assertSame(3, $a->fresh()->stock);
        $this->assertSame(0, $b->fresh()->stock);
        $this->assertDatabaseCount('loans', 1);
        $this->assertDatabaseCount('loan_items', 2);
    }

    public function test_insufficient_stock_rejects_whole_transaction(): void
    {
        $this->login();
        $a = $this->makeBook('A', 'Fiksi', 5);
        $b = $this->makeBook('B', 'Sejarah', 1);

        $this->postJson('/api/loans', $this->loanPayload([
            ['book_id' => $a->id, 'quantity' => 2],
            ['book_id' => $b->id, 'quantity' => 2],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['items.1.quantity']);

        $this->assertSame(5, $a->fresh()->stock);
        $this->assertSame(1, $b->fresh()->stock);
        $this->assertDatabaseCount('loans', 0);
        $this->assertDatabaseCount('loan_items', 0);
    }

    public function test_invalid_quantity_is_rejected(): void
    {
        $this->login();
        $a = $this->makeBook('A', 'Fiksi', 5);

        foreach ([0, -1, 1.5, 'abc', null] as $bad) {
            $this->postJson('/api/loans', $this->loanPayload([['book_id' => $a->id, 'quantity' => $bad]]))
                ->assertUnprocessable()->assertJsonValidationErrors(['items.0.quantity']);
        }

        $this->assertSame(5, $a->fresh()->stock);
        $this->assertDatabaseCount('loans', 0);
    }

    public function test_required_fields_and_unknown_book(): void
    {
        $this->login();

        $this->postJson('/api/loans', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['borrower_name', 'borrower_phone', 'due_date', 'items']);

        $this->postJson('/api/loans', $this->loanPayload([['book_id' => 999999, 'quantity' => 1]]))
            ->assertUnprocessable()->assertJsonValidationErrors(['items.0.book_id']);

        $a = $this->makeBook();
        $this->postJson('/api/loans', $this->loanPayload(
            [['book_id' => $a->id, 'quantity' => 1]],
            ['due_date' => now()->subDay()->format('Y-m-d')]
        ))->assertUnprocessable()->assertJsonValidationErrors(['due_date']);
    }

    public function test_preview_does_not_change_stock_or_store_anything(): void
    {
        $this->login();
        $a = $this->makeBook('A', 'Fiksi', 5);

        $this->postJson('/api/loans/preview', $this->loanPayload([['book_id' => $a->id, 'quantity' => 2]]))
            ->assertOk()
            ->assertJsonPath('data.total_quantity', 2)
            ->assertJsonPath('data.items.0.title', 'A');

        $this->postJson('/api/loans/preview', $this->loanPayload([['book_id' => $a->id, 'quantity' => 99]]))
            ->assertUnprocessable();

        $this->assertSame(5, $a->fresh()->stock);
        $this->assertDatabaseCount('loans', 0);
    }

    public function test_repeated_confirmation_does_not_duplicate_transaction(): void
    {
        $this->login();
        $a = $this->makeBook('A', 'Fiksi', 5);
        $payload = $this->loanPayload([['book_id' => $a->id, 'quantity' => 2]], ['idempotency_key' => 'abc-123']);

        $this->postJson('/api/loans', $payload)->assertCreated();
        $this->postJson('/api/loans', $payload)->assertOk()->assertJsonPath('duplicate', true);

        $this->assertDatabaseCount('loans', 1);
        $this->assertSame(3, $a->fresh()->stock); // hanya berkurang sekali
    }

    public function test_history_remains_readable_after_book_is_deleted(): void
    {
        $this->login();
        $a = $this->makeBook('Buku Hilang', 'Fiksi', 5);

        $this->postJson('/api/loans', $this->loanPayload([['book_id' => $a->id, 'quantity' => 1]]))->assertCreated();
        $this->deleteJson("/api/books/{$a->id}")->assertOk();

        $this->getJson('/api/loans')
            ->assertOk()
            ->assertJsonPath('data.0.items.0.title', 'Buku Hilang')
            ->assertJsonPath('data.0.items.0.genre', 'Fiksi')
            ->assertJsonPath('data.0.items.0.book_deleted', true);

        // Buku yang sudah dihapus tidak bisa dipinjam lagi.
        $this->postJson('/api/loans', $this->loanPayload([['book_id' => $a->id, 'quantity' => 1]]))
            ->assertUnprocessable();
    }

    public function test_loan_detail_not_found(): void
    {
        $this->login();
        $this->getJson('/api/loans/999999')->assertNotFound();
    }
}
