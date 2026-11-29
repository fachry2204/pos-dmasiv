# POS-DMASIV — Starter Overlay

Folder ini berisi overlay kode backend Laravel dan frontend Vue untuk digabungkan ke skeleton Laravel 13 baru. Ini bukan project Laravel lengkap: `artisan`, `composer.json`, `bootstrap/`, `config/`, file vendor, dan setup environment framework harus dibuat melalui Composer/Artisan seperti dijelaskan pada `docs/dependencies-and-setup.md`.

## Isi
- `app/`: Eloquent models, API controllers, domain services.
- `database/`: migration dan seeder inti.
- `resources/`: Vue 3 screens, receipt print view, CSS.
- `routes/`: API dan SPA web route.
- `docs/`: alur operasional, setup, QA dan arsitektur.

## Sebelum digunakan
1. Buat skeleton Laravel 13 pada PHP 8.3+.
2. Install Sanctum dan Spatie Permission.
3. Salin isi folder starter ke root project; gabungkan, jangan overwrite framework config tanpa review.
4. Setup DB MySQL development, migrate dan seed.
5. Buat user owner secara lokal.
6. Jalankan feature tests dan Vite production build.
7. Audit permission, transaksi paralel, idempotency, diskon, retur event, dan printer sebelum produksi.

Jangan mengunggah file .env, token, kredensial, atau data pelanggan nyata ke repository.
