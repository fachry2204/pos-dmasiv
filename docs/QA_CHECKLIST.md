# QA Checklist POS-DMASIV

## Automated tests
Jalankan pada project Laravel lengkap:
```bash
php artisan test
php artisan test --filter=SaleCheckoutTest
php artisan test --filter=StockTransferTest
npm install
npm run build
```

Gunakan database testing terpisah. Test `RefreshDatabase` akan membuat ulang skema; jangan arahkan ke database operasional.

## Manual checks
### Login & access
- Owner dapat login/logout.
- Token tidak valid mengembalikan aplikasi ke login.
- Cashier tidak dapat mengelola event.
- Sales hanya dapat menjual pada event yang menugaskan akunnya.

### Inventory
- SKU dan barcode unik.
- Saldo awal serta koreksi masuk/keluar memiliki catatan.
- Barang rusak/hilang mengurangi stok jual.
- Stok tidak boleh minus.
- Scan barcode yang mengirim Enter memilih produk.

### POS & receipt
- Uji cash, QRIS, transfer, debit dan metode pembayaran yang diaktifkan.
- Member mendapat benefit sesuai tier.
- Voucher/promo tidak valid ditolak.
- Retry checkout tidak menggandakan transaksi atau mutasi stok.
- Struk menampilkan produk, snapshot harga, diskon, metode bayar, kasir, pelanggan dan event/lokasi.
- Uji kertas thermal 58 mm dan 80 mm pada printer fisik.

### Event
- Buat event dan tugaskan sales.
- Transfer mengurangi stok toko saat dikirim.
- Stok event bertambah setelah penerimaan dikonfirmasi.
- Penjualan event mengurangi stok event.
- Closing memisahkan retur layak jual, rusak dan hilang.
- Retur layak jual kembali ke toko setelah approval.
- Event dengan saldo nol tetap dapat ditutup.

## Batasan sebelum produksi
- Build Vite dan feature tests harus dijalankan di project Laravel lengkap.
- Print menggunakan browser print dialog; direct printer, auto-cut dan cash drawer belum terintegrasi.
- Offline POS belum diaktifkan; jangan melakukan transaksi saat offline.
- Supplier purchase receipt, refund/void, cash shift, expense dan laporan laba-rugi lengkap masih dalam backlog.
- Load test dan test multi-kasir belum dilakukan.
