# POS-DMASIV

POS-DMASIV adalah fondasi sistem manajemen stok dan Point of Sale untuk satu toko utama dengan lokasi stok sementara per event. Sistem mencakup penjualan toko, penjualan sales lapangan, transfer dan retur stok, pelanggan/member, promosi, dan laporan.

## Stack target
- Laravel 13 dengan PHP 8.3+
- MySQL 8+
- Vue 3 + Vite
- Tailwind CSS
- Laravel Sanctum
- Spatie Laravel Permission

## Isi repository
Source overlay aplikasi berada di folder **`starter/`**:
- `starter/app` — model, controller API, service inventory, transfer, checkout, dan penutupan event.
- `starter/database` — migration dan seeder.
- `starter/resources` — Vue screens, routing, API client, CSS, dan cetak struk.
- `starter/routes` — API dan SPA web route.
- `starter/tests` — feature tests.
- `starter/docs` — setup, arsitektur, workflow, QA dan peta layar.

**Penting:** folder `starter/` adalah overlay, bukan skeleton Laravel lengkap. Repository ini belum siap dijalankan langsung dari root. Framework bootstrap seperti `artisan`, `composer.json`, `bootstrap/`, `config/`, dan `vendor/` dibuat melalui Composer/Artisan, lalu isi `starter/` digabungkan ke project Laravel 13. Ikuti [panduan setup](starter/docs/dependencies-and-setup.md).

## Alur stok event
1. Barang disiapkan di gudang utama.
2. Admin membuat event dan menugaskan manager/sales.
3. Transfer mengurangi stok gudang saat dikirim.
4. Stok event bertambah setelah penerima mengonfirmasi barang.
5. POS event memotong stok event dan mencatat sales.
6. Penutupan event mencatat stok fisik, retur layak jual, rusak, dan hilang.
7. Setelah persetujuan, barang layak jual kembali ke gudang utama.

## Modul yang sudah ada pada overlay
- Dashboard dan riwayat transaksi
- POS kasir toko dan POS event
- Produk, kategori, stok, mutasi, penyesuaian, dan transfer
- Manajemen event dan penugasan sales
- Rekonsiliasi/tutup event dan persetujuan retur
- Pelanggan, tier member, diskon, poin, promosi, dan voucher
- Pratinjau/cetak struk thermal 58 mm dan 80 mm melalui browser print

## Status pengembangan
Ini masih fondasi pengembangan. Build Vite dan integrasi MySQL belum diverifikasi dalam lingkungan Laravel lengkap. Offline POS, pembelian supplier end-to-end, refund/void, kas shift, direct printer, dan laporan laba-rugi final masih perlu pengembangan dan pengujian.

Jangan gunakan data produksi sebelum migration, feature tests, kontrol akses, transaksi multi-kasir, alur retur, dan cetak printer diuji pada lingkungan staging.
