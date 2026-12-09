<?php

namespace Database\Seeders;

use App\Models\Book;
use Illuminate\Database\Seeder;

class BookSeeder extends Seeder
{
    public function run(): void
    {
        $books = [
            // Fiksi
            ['Laskar Pelangi', 'Fiksi', 8],
            ['Bumi Manusia', 'Fiksi', 5],
            ['Negeri 5 Menara', 'Fiksi', 7],
            // Teknologi
            ['Clean Code', 'Teknologi', 4],
            ['The Pragmatic Programmer', 'Teknologi', 4],
            ['Eloquent JavaScript', 'Teknologi', 6],
            // Sejarah
            ['Sapiens', 'Sejarah', 5],
            ['Guns, Germs, and Steel', 'Sejarah', 1],
            ['Sejarah Indonesia Modern', 'Sejarah', 3],
        ];

        foreach ($books as [$title, $genre, $stock]) {
            Book::updateOrCreate(['title' => $title], ['genre' => $genre, 'stock' => $stock]);
        }
    }
}
