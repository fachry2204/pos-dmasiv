# Setup dan Dependency

## Prasyarat
- PHP 8.3 atau lebih baru dan ekstensi yang disyaratkan Laravel.
- Composer 2.
- MySQL 8.0+ atau MariaDB yang kompatibel.
- Node.js 20.19+ dan npm.

## Membuat project Laravel
```bash
composer create-project laravel/laravel pos-dmasiv "^13.0"
cd pos-dmasiv
php artisan install:api
composer require spatie/laravel-permission
php artisan vendor:publish --provider="Spatie\\Permission\\PermissionServiceProvider"
```

Salin isi folder `starter/` ke root project Laravel yang baru dibuat. Paket starter sengaja tidak menyertakan `composer.json`, `artisan`, `bootstrap/`, `config/`, atau `vendor/` agar skeleton framework utama tidak tertimpa. Gabungkan dependency frontend ke package.json project, lalu jalankan `npm install`.

## Aktifkan routing
Pastikan `bootstrap/app.php` memuat API route di blok `withRouting(...)`:
```php
api: __DIR__.'/../routes/api.php',
```

Pastikan middleware alias Spatie tersedia untuk permission/role bila dibutuhkan. Sanctum API token harus diaktifkan dengan `php artisan install:api`.

## Konfigurasi database
Buat database MySQL bernama `pos_dmasiv`, salin `.env.example` menjadi `.env`, isi koneksi database, lalu:
```bash
php artisan key:generate
php artisan migrate --seed
npm install
npm run dev
php artisan serve
```

Buka `http://127.0.0.1:8000`. Buat akun owner pertama secara aman menggunakan Artisan/Tinker atau seeder lokal khusus; jangan menyimpan password owner dalam repository.

## Endpoint utama
- `GET /api/health` — health check.
- `POST /api/login` — login bearer token.
- `GET /api/me` — detail user, role dan permission.
- `POST /api/logout` — cabut token.
- Dashboard, POS, inventory, event, membership, promosi dan riwayat penjualan menggunakan API pada `routes/api.php`.

## Catatan penting
Folder ini merupakan overlay starter, bukan distribusi Laravel lengkap. Jalankan migration hanya pada database development dahulu. Build Vite, feature test, permission per role, transaksi paralel, printer fisik dan seluruh alur retur wajib diuji sebelum produksi.
