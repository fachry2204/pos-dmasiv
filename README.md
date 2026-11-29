# POS-DMASIV

Sistem stok UMKM dan Point of Sale untuk satu toko utama dengan dukungan penjualan event, sales lapangan, pelanggan/member, promosi, dan retur stok.

## Stack
- Laravel 13 / PHP 8.3+
- MySQL 8+
- Vue 3 + Vite
- Tailwind CSS
- Laravel Sanctum
- Spatie Laravel Permission

## Model operasional
Gudang toko menjadi lokasi stok utama. Setiap event mempunyai lokasi stok sementara. Transfer mengurangi stok toko saat dikirim dan menambahkan stok event hanya setelah penerimaan dikonfirmasi. Penjualan POS mengurangi saldo lokasi yang dipilih. Pada penutupan event, stok layak jual kembali ke toko setelah persetujuan; rusak dan hilang dicatat terpisah.

## Modul
- Dashboard operasional
- POS toko dan POS event
- Produk, kategori, stok, mutasi, dan transfer
- Event, penugasan sales, rekonsiliasi dan retur
- Pelanggan, membership, poin, promosi dan voucher
- Riwayat transaksi dan laporan penjualan
- Pratinjau/cetak struk thermal 58/80 mm

## Status
Repository ini sedang dalam tahap fondasi dan pengujian. Lihat paket starter, dokumentasi QA, dan catatan batasan sebelum menjalankan aplikasi. Fitur offline POS, pembelian supplier, refund/void, kas shift, dan direct printer belum dinyatakan siap produksi.
