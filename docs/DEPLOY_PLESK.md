# Deploy POS-DMASIV ke Plesk Laravel Toolkit

Domain produksi: **https://pos.masivers.id**

Aplikasi sudah disusun sebagai satu project Laravel pada root repository. Tidak ada deploy backend dan frontend terpisah. Laravel melayani API dan halaman Vue; Vite menghasilkan aset statis ke `public/build`.

## 1. Persyaratan server

- Plesk Obsidian dengan ekstensi **Laravel Toolkit**.
- Ekstensi Git untuk instalasi dari repository.
- PHP 8.3 atau lebih baru untuk Laravel 13.
- Ekstensi PHP: `bcmath`, `ctype`, `curl`, `dom`, `fileinfo`, `intl`, `mbstring`, `openssl`, `pdo_mysql`, `tokenizer`, `xml`, `zip`.
- MySQL 8+ atau MariaDB kompatibel.
- Node.js 20.19+ atau 22.12+ dan npm hanya untuk proses build aset. Node tidak perlu berjalan sebagai service website.

Pastikan DNS `pos.masivers.id` mengarah ke IP hosting Plesk dan subdomain sudah dibuat di Plesk.

## 2. Siapkan database di Plesk

Buka **Websites & Domains → Databases → Add Database**:
1. Buat database khusus, misalnya `pos_masivers`.
2. Buat user database khusus dengan password kuat.
3. Berikan hak akses penuh user tersebut hanya pada database POS.
4. Catat nama database, username, password, dan host database yang ditampilkan Plesk. Host umumnya `localhost`, tetapi gunakan nilai yang ditampilkan server.

Jangan gunakan database produksi yang sudah berisi data aplikasi lain.

## 3. Install melalui Laravel Toolkit

1. Buka **Websites & Domains → pos.masivers.id**.
2. Pilih **Create Website → Laravel** atau buka Laravel Toolkit.
3. Pilih **Install from remote repository**.
4. Masukkan repository GitHub: `https://github.com/fachry2204/pos-dmasiv.git`.
5. Untuk repository private, salin public deploy key yang diberikan Plesk dan tambahkan sebagai read-only Deploy Key di GitHub.
6. Pilih branch stabil yang sudah disetujui dan lolos CI. Jangan deploy branch fitur/draft ke produksi.
7. Install aplikasi di root domain/subdomain tersebut.

Laravel Toolkit mendukung pemasangan dari remote Git repository, pengelolaan environment, Composer, Artisan dan perintah Node.js. Jika pilihan Laravel tidak muncul, administrator Plesk perlu memasang ekstensi Laravel Toolkit.

## 4. Document root wajib ke public

Di **Websites & Domains → Hosting & DNS → Hosting**, atur document root menjadi folder:

`httpdocs/public`

Nama path dapat berbeda sesuai lokasi instalasi Laravel Toolkit. Yang penting document root menunjuk ke folder `public` milik project yang berisi `index.php`.

**Jangan arahkan domain ke root repository.** File `.env`, source PHP, dan konfigurasi aplikasi tidak boleh dapat diakses langsung dari web.

## 5. Atur environment produksi

Di Laravel Toolkit → **Environment variables (.env)**, isi sekurangnya:

```dotenv
APP_NAME="POS-DMASIV"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://pos.masivers.id

DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=nama_database_plesk
DB_USERNAME=user_database_plesk
DB_PASSWORD=password_database_plesk

SESSION_DRIVER=database
SESSION_LIFETIME=120
SESSION_ENCRYPT=true
SESSION_DOMAIN=pos.masivers.id
SESSION_SECURE_COOKIE=true

CACHE_STORE=database
QUEUE_CONNECTION=database
FILESYSTEM_DISK=public
VITE_API_BASE_URL=/api
```

Gunakan kredensial database sebenarnya dari Plesk. Jangan commit file `.env` atau memasukkan password ke GitHub.

## 6. Build aset frontend

Pada Laravel Toolkit → Node.js, pilih Node 20.19+ atau 22.12+, lalu jalankan dari root project:

```bash
npm install
npm run build
```

Pastikan file `public/build/manifest.json` terbentuk. Hasil build ini disajikan langsung oleh web server; Node.js tidak perlu selalu hidup.

## 7. Composer dan Artisan

Di Laravel Toolkit → Composer:
```bash
composer install --no-dev --optimize-autoloader --no-interaction
```

Di Laravel Toolkit → Artisan jalankan berurutan:

```bash
key:generate
migrate --force
storage:link
optimize:clear
config:cache
route:cache
view:cache
```

Jalankan `key:generate` hanya pada instalasi pertama saat APP_KEY masih kosong. Jangan mengganti APP_KEY pada instalasi yang sudah menyimpan data/sesi terenkripsi.

Sebelum migrasi database produksi, buat backup database. Jangan menjalankan `migrate:fresh` pada produksi karena perintah itu menghapus tabel dan data.

Jika Plesk meminta perintah Composer sebelum environment siap, isi .env dan database lebih dahulu. Jalankan migrasi hanya setelah koneksi database terverifikasi.

## 8. Hak akses folder

Pastikan user sistem yang menjalankan PHP dapat menulis ke:
- `storage/`
- `bootstrap/cache/`

Gunakan permission dan ownership subscription Plesk; jangan mengubah seluruh project menjadi permission 777.

## 9. SSL dan verifikasi

1. Aktifkan SSL/TLS certificate untuk `pos.masivers.id` melalui Let's Encrypt di Plesk.
2. Aktifkan HTTPS redirect.
3. Buka `https://pos.masivers.id/up` dan pastikan health check Laravel merespons.
4. Buka `https://pos.masivers.id/api/health` dan pastikan API health check merespons.
5. Buka halaman login, login menggunakan akun owner yang dibuat secara aman, lalu uji produk, stok, transaksi, dan cetak struk.
6. Pastikan `https://pos.masivers.id/sw.js` dapat diakses setelah deployment.

## 10. Buat akun Owner pertama

Jangan membuat akun owner dengan password contoh yang dikomit ke repository. Setelah migration dan seeder selesai, buat akun melalui Laravel Toolkit → Artisan → Tinker:

```php
$user = App\\Models\\User::create([
    'name' => 'Owner POS',
    'email' => 'alamat-email-owner-anda',
    'password' => Illuminate\\Support\\Facades\\Hash::make('PASSWORD_KUAT_UNIK'),
]);
$user->assignRole('Owner');
```

Gunakan email dan password kuat milik sendiri. Simpan password di password manager.

## 11. Deployment berikutnya

- Lakukan backup database dan file upload sebelum deployment.
- Pull/deploy hanya branch stabil yang sudah lolos CI.
- Jalankan `composer install --no-dev --optimize-autoloader --no-interaction`.
- Jalankan `npm install && npm run build` jika ada perubahan Vue/CSS/JS.
- Jalankan `php artisan migrate --force` jika release menambah migration.
- Jalankan `php artisan optimize:clear` kemudian cache ulang.
- Jangan pernah menjalankan `migrate:fresh` pada produksi.

## Troubleshooting

- **HTTP 500:** cek Laravel Toolkit → Logs; periksa APP_KEY, koneksi DB, permission storage dan bootstrap/cache.
- **404 pada semua route:** pastikan document root menunjuk ke `public/` dan file `public/.htaccess` tersedia.
- **Vite manifest not found:** jalankan `npm install` dan `npm run build` dari root project.
- **SQLSTATE connection error:** cocokkan host, database, user dan password dengan informasi database Plesk.
- **Storage link tidak ada:** jalankan `php artisan storage:link`.
- **Route/config lama:** jalankan `php artisan optimize:clear`, kemudian cache ulang.
- **Laravel Toolkit tidak tersedia:** minta administrator hosting memasang ekstensi Laravel Toolkit atau gunakan prosedur deploy manual dengan document root yang sama.

## Catatan

Panduan ini menyiapkan struktur dan prosedur deploy. Deploy aktual ke subdomain memerlukan akses Plesk, DNS, database, dan sertifikat SSL milik Abang Bos. Jangan menganggap website sudah live sebelum verifikasi di server selesai.
