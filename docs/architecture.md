# Arsitektur POS-DMASIV

## Stack
- Laravel 13 / PHP 8.3+
- MySQL 8+
- Vue 3 + Vite
- Tailwind CSS
- Laravel Sanctum
- Spatie Laravel Permission

## Model lokasi
Toko utama adalah lokasi stok induk. Setiap event mempunyai satu lokasi stok sementara yang terhubung ke record event.

## Batas modul
- Catalog: kategori, produk, SKU, barcode dan harga.
- Inventory: saldo per lokasi, mutasi, adjustment dan transfer.
- Event: jadwal, lokasi stok dan penugasan sales.
- POS: checkout toko/event, pembayaran, snapshot item dan struk.
- CRM: pelanggan, membership tier, poin, voucher dan promosi.
- Reporting: omzet dan transaksi berdasarkan kanal, event dan user.

## Invariant data
1. Saldo unik untuk kombinasi product_id dan location_id.
2. Semua mutasi stok berada dalam transaksi database dan menggunakan row lock.
3. Checkout menolak stok tidak mencukupi.
4. Transfer mengurangi sumber saat dikirim; tujuan bertambah setelah penerimaan dikonfirmasi.
5. Penutupan event hanya mengembalikan barang layak jual setelah persetujuan.
6. Rusak/hilang dicatat sebagai stok keluar, bukan retur jual.
7. Diskon dan harga final dihitung di server dan disimpan sebagai snapshot transaksi.
8. Retry checkout/transfer menggunakan idempotency key serta fingerprint payload.
9. Token, password, dan data pelanggan tidak boleh masuk repository.

## Autentikasi dan otorisasi
Sanctum digunakan untuk bearer token SPA/API. Spatie Permission memetakan role Owner, Admin, Cashier, Event Manager, dan Sales. Setiap endpoint memeriksa permission dan assignment event.
