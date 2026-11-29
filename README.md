# POS-DMASIV

POS-DMASIV adalah satu aplikasi Laravel untuk Point of Sale, inventori, pelanggan/member, promosi, event sales, dan sinkronisasi POS offline.

## Arsitektur satu aplikasi

Repository ini menggunakan satu root Laravel standar:
- `app/`: controller, model, service.
- `routes/`: web dan API.
- `resources/`: Blade, Vue 3, CSS.
- `database/`: migration dan seeder.
- `public/`: entry point web, hasil build Vite, service worker.
- `vendor/`: dependensi Composer (dibuat saat instalasi).

Tidak ada aplikasi backend dan frontend terpisah. Vue 3 dibundel ke aset statis melalui Vite dan disajikan oleh Laravel. Node.js hanya diperlukan ketika build, bukan untuk menjalankan website.

## Stack
- Laravel 13 / PHP 8.3+
- MySQL 8+ atau MariaDB yang kompatibel
- Vue 3 + Vite + Tailwind CSS
- Laravel Sanctum
- Spatie Laravel Permission

## Instalasi lokal
1. Siapkan PHP 8.3+, Composer 2, Node.js 20.19+ atau 22.12+, dan MySQL.
2. Jalankan `composer install`.
3. Salin `.env.example` menjadi `.env`, lalu isi koneksi database.
4. Jalankan `php artisan key:generate`.
5. Jalankan `php artisan migrate --seed`.
6. Jalankan `npm install` lalu `npm run build`.
7. Jalankan `php artisan serve`.

## Deploy ke Plesk

Panduan khusus produksi: [docs/DEPLOY_PLESK.md](docs/DEPLOY_PLESK.md).

Domain target: **https://pos.masivers.id**. Plesk harus mengarahkan document root ke folder `public/`, bukan root repository. Konfigurasikan PHP 8.3+, MySQL, APP_KEY dan environment production sebelum membuka website untuk umum.

## Pengujian
- `php artisan test`
- `npm run build`

Jangan deploy ke produksi sebelum CI lulus dan checklist QA diselesaikan.

## Offline POS
Rancangan dan status implementasi: [docs/OFFLINE_FIRST_POS.md](docs/OFFLINE_FIRST_POS.md). Fitur offline tetap harus diuji pada beberapa perangkat fisik sebelum digunakan untuk transaksi produksi.
