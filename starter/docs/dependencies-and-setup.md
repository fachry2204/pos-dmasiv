# Setup Lokal POS-DMASIV

Repository menyediakan kerangka Laravel 13 di root. Domain code dan UI diletakkan pada folder starter dan dimasukkan ke autoload Composer serta konfigurasi Vite.

## Persyaratan
- PHP 8.3+ beserta PDO MySQL, OpenSSL, Mbstring, Tokenizer, XML, Ctype, cURL, DOM dan Fileinfo.
- Composer 2.
- Node.js 20+ dan npm.
- MySQL 8+ (InnoDB).

## Langkah instalasi
Dari root repository jalankan:
    composer install
    copy .env.example .env
    php artisan key:generate

Di macOS/Linux, gunakan cp .env.example .env sebagai pengganti copy.

Buat database MySQL bernama pos_dmasiv, kemudian atur DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, dan DB_PASSWORD pada .env.

Publikasikan migration/config Spatie Permission:
    php artisan vendor:publish --provider="Spatie\Permission\PermissionServiceProvider" --force

Periksa bahwa migration Spatie tercipta di database/migrations, kemudian:
    php artisan migrate --seed
    npm install
    npm run dev

Di terminal lain:
    php artisan serve

Buka http://127.0.0.1:8000.

## Membuat akun Owner awal
Tidak ada password default yang disimpan dalam source code. Buat akun sendiri melalui:
    php artisan tinker

Kemudian jalankan:
    $user = App\Models\User::create([
        'name' => 'Owner',
        'email' => 'owner@contoh.local',
        'password' => Illuminate\Support\Facades\Hash::make('GANTI_PASSWORD_KUAT'),
    ]);
    $user->assignRole('Owner');

## Menjalankan test dan build
    php artisan test
    npm run build

Pastikan ekstensi PDO SQLite terpasang untuk konfigurasi PHPUnit bawaan, atau arahkan environment test ke database test terisolasi. Jangan pernah menjalankan RefreshDatabase terhadap database produksi.

## Catatan struktur
- starter/app: Eloquent models, API controllers dan domain services.
- starter/database/seeders: role, permission, data awal.
- starter/database/migrations: skema domain POS.
- starter/resources: Vue 3, router, API client, style dan receipt.
- starter/tests: feature tests.
- Root database/migrations: migrasi framework dan wrapper skema domain.

Migration Spatie Permission dipublikasikan sesudah composer install; migration pengguna/sesi/cache/queue/Sanctum dan domain POS sudah ada di repository.
