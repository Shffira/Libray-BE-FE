# library-api

REST API Perpustakaan Digital (Laravel + MySQL + Sanctum).
Instalasi, konfigurasi `.env`, migration/seeder, dan cara menjalankan ada di **README di root repo**.

Ringkas:
```bash
cp .env.example .env && php artisan key:generate   # sesuaikan DB_*
php artisan migrate --seed
php artisan serve --port=8000
php artisan test
```
Kontrak endpoint: `../docs/API_CONTRACT.md`
