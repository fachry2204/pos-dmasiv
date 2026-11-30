# POS-DMASIV

Sistem persediaan dan Point of Sale untuk UMKM dengan satu toko utama, stok sementara per event, penjualan sales lapangan, member, promosi, dan laporan.

## Teknologi
- Laravel 13 / PHP 8.3+
- MySQL 8+
- Vue 3 + Vite
- Tailwind CSS
- Laravel Sanctum
- Spatie Laravel Permission 8

## Status repository
Repository memiliki kerangka aplikasi Laravel di root (artisan, bootstrap, config, routes, public, composer.json). Source domain dan UI Vue berada di folder starter, dipetakan melalui Composer dan konfigurasi Vite. Migration, seeder role/permission, layar operasional dan feature tests juga sudah disiapkan.

**Status belum production-ready.** Build frontend, migration MySQL dan feature tests sudah berhasil pada CI terbaru. Tetap jalankan QA operasional dan pengujian printer/perangkat sebelum penggunaan produksi. Desain offline-first POS terdokumentasi di [docs/OFFLINE_FIRST_POS.md](docs/OFFLINE_FIRST_POS.md); implementasi fitur offline belum dimulai.

## Instalasi lokal
1. Siapkan PHP 8.3+, Composer 2, Node.js 20+ dan MySQL 8+.
2. Clone repository lalu jalankan composer install.
3. Salin .env.example ke .env, buat database pos_dmasiv, isi kredensial MySQL.
4. Jalankan php artisan key:generate.
5. Publikasikan migration Spatie: php artisan vendor:publish --provider="Spatie\Permission\PermissionServiceProvider" --force.
6. Jalankan php artisan migrate --seed.
7. Jalankan npm install, lalu npm run dev.
8. Di terminal lain jalankan php artisan serve, buka http://127.0.0.1:8000.

### Buat akun owner pertama
Setelah migrate dan seed, buat user owner melalui php artisan tinker:
    $user = App\Models\User::create([
        'name' => 'Owner',
        'email' => 'owner@contoh.local',
        'password' => Illuminate\Support\Facades\Hash::make('GANTI_PASSWORD_KUAT'),
    ]);
    $user->assignRole('Owner');

Segera ganti email dan password contoh dengan kredensial milik sendiri. Jangan commit password atau file .env.

## Alur stok event
1. Buat event; sistem menyiapkan lokasi stok event.
2. Tugaskan event manager dan sales.
3. Transfer stok mengurangi gudang saat dikirim.
4. Penerimaan mengisi stok event setelah barang benar-benar diterima.
5. POS event memotong stok event dan mencatat sales.
6. Penutupan mencatat stok fisik, retur layak jual, rusak dan hilang.
7. Setelah approval, hanya retur layak jual yang menambah gudang utama.

## Pengujian
Jalankan php artisan test dan npm run build. Gunakan database testing terpisah. Ikuti docs/QA_CHECKLIST.md sebelum produksi.

## Batasan yang masih dikerjakan
- Implementasi offline-first POS dan sinkronisasi multi-device (rancangan tersedia di docs/OFFLINE_FIRST_POS.md).
- Integrasi printer thermal langsung, auto-cut, dan cash drawer.
- Retur barang ke supplier dan pencatatan hutang/pembayaran ke supplier (pencatatan supplier dan barang masuk sudah tersedia).
- Refund sebagian (partial refund). Void penuh dengan persetujuan supervisor sudah tersedia di halaman Transaksi.
- Biaya operasional dan laporan laba-rugi bersih (laporan laba kotor per produk, kategori, event, sales dan hari sudah tersedia di menu Laporan Laba).
- Feature tests lengkap untuk seluruh role, promosi, loyalty points, closing event dan race condition.
