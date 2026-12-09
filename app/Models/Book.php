<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Book extends Model
{
    // Soft delete: buku "dihapus" dari koleksi, tetapi riwayat tetap utuh.
    use SoftDeletes;

    protected $fillable = ['title', 'genre', 'stock'];

    protected $hidden = ['deleted_at'];

    protected function casts(): array
    {
        return ['stock' => 'integer'];
    }
}
