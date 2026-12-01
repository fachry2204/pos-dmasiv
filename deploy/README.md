# Deploy otomatis dari GitHub

Setiap push ke `main` memanggil webhook di server, lalu server menjalankan `deploy/deploy.sh`:
ambil commit terbaru, `composer install --no-dev`, build frontend, `migrate --force`, dan cache konfigurasi.
Selama deploy, aplikasi dalam mode maintenance sebentar.

## 1. Siapkan server (sekali)
```bash
cd /home/USER/domains/example.com/public_html
git clone https://github.com/fachry2204/pos-dmasiv.git pos-dmasiv
cd pos-dmasiv
cp .env.example .env            # isi DB_*, APP_URL, APP_KEY, APP_ENV=production, APP_DEBUG=false
php artisan key:generate
cp deploy/deploy.env.example deploy/deploy.env
openssl rand -hex 32            # salin hasilnya ke DEPLOY_SECRET di deploy/deploy.env
chmod +x deploy/deploy.sh
```
Isi `APP_DIR` di `deploy/deploy.env` dengan path absolut folder ini.

## 2. Buat webhook di GitHub
Repository → Settings → Webhooks → Add webhook:
- **Payload URL**: `https://DOMAIN/pos-dmasiv/deploy/github-webhook.php`
- **Content type**: `application/json`
- **Secret**: nilai `DEPLOY_SECRET` yang sama persis
- **Events**: *Just the push event*

Tombol *Recent Deliveries* di GitHub menampilkan respons server. `pong` berarti webhook tersambung.

## 3. Cek log
`storage/logs/deploy.log` mencatat setiap push yang diterima dan hasil deploy.

## Catatan keamanan
- Webhook menolak request tanpa tanda tangan HMAC yang benar.
- `deploy/deploy.env` berisi secret dan tidak masuk git.
- Folder `deploy/` sebaiknya tidak bisa diakses browser selain webhook; cukup pastikan web server hanya menjalankan `github-webhook.php`.
- Deploy hanya berjalan untuk branch `DEPLOY_BRANCH` (default `main`).

## Yang dilakukan setiap deploy
1. **Backup database** (MySQL/MariaDB) ke `storage/backups/` dalam bentuk `.sql.gz`. Hanya `DEPLOY_BACKUP_KEEP` file terbaru yang disimpan (default 10).
2. Ambil kode dari `DEPLOY_BRANCH`, lalu `composer install --no-dev`, `npm ci`, dan `npm run build`.
3. Masuk mode maintenance, lalu `migrate --force`. Dengan `DEPLOY_SEED_ROLES=1`, role dan izin ikut disinkronkan.
4. Bersihkan dan buat ulang cache konfigurasi, route, dan view. Lalu `queue:restart`.
5. Cek `APP_URL/api/health` sampai 5 kali. Kalau gagal, deploy dianggap gagal.
6. Aplikasi kembali online.

## Kalau deploy gagal
- **Kegagalan sebelum kode berubah** (misalnya backup gagal): tidak ada yang diubah, aplikasi tetap berjalan.
- **Kegagalan setelah kode berubah**: skrip otomatis kembali ke commit sebelumnya, menjalankan ulang dependensi dan build, lalu menyalakan aplikasi. Lihat `storage/logs/deploy.log`.
- **Migrasi sudah jalan lalu gagal**: kode dikembalikan, tetapi skema database tidak otomatis dibalik. Sebelum melayani pengguna, cek log. Kalau perlu, pulihkan dari backup terbaru:
  ```bash
  gunzip -c storage/backups/NAMA_FILE.sql.gz | mysql -h HOST -u USER -p NAMA_DATABASE
  ```

## Deploy manual
```bash
cd /home/USER/.../pos-dmasiv && set -a && . deploy/deploy.env && set +a && bash deploy/deploy.sh
```

## Pengaturan keamanan di server (sekali saja)
Isi `.env` di server:

| Variabel | Isi yang disarankan | Fungsi |
|---|---|---|
| `APP_ENV` / `APP_DEBUG` | `production` / `false` | Error tidak menampilkan detail internal |
| `APP_URL` | `https://pos.masivers.id` | Dipakai CORS (hanya alamat ini yang boleh memanggil API) |
| `SANCTUM_EXPIRATION_MINUTES` | `720` (bawaan) | Login berlaku 12 jam, lalu harus masuk lagi |
| `TRUSTED_PROXIES` | `*` bila Plesk/nginx berada di depan PHP | Agar IP asli pengunjung terbaca. Tanpa ini, semua pengguna bisa dianggap satu IP sehingga 5 salah login dari satu orang mengunci semua kasir selama 1 menit |

Lalu pastikan:
1. **Document root domain adalah folder `public`** (bukan folder proyek). Cek di browser: `https://pos.masivers.id/.env`, `/composer.json`, dan `/storage/logs/laravel.log` harus menampilkan halaman aplikasi, bukan isi file.
2. **HTTPS aktif** (kamera pemindai butuh HTTPS). Header HSTS dikirim otomatis saat HTTPS terdeteksi.
3. **`expose_php` dimatikan** di pengaturan PHP Plesk agar versi PHP tidak terlihat (aplikasi sudah menghapus header `X-Powered-By`).
4. Ganti password akun awal lewat menu pengguna: **Ubah password saya** (minimal 10 karakter).
5. Opsional, bersihkan token kedaluwarsa tiap hari lewat cron: `php artisan sanctum:prune-expired --hours=24`.
