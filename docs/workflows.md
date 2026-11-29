# Alur Operasional POS-DMASIV

## POS toko
1. Kasir login dan membuka Kasir Toko.
2. Produk dipilih melalui pencarian atau scanner barcode.
3. Pelanggan/member dan kode promo/voucher dapat dipilih.
4. Server memvalidasi harga, diskon, pembayaran dan stok.
5. Stok lokasi toko berkurang dan transaksi tersimpan.
6. Struk dapat dipratinjau atau dicetak pada thermal 58/80 mm.

## Penjualan event
1. Admin membuat event; sistem membuat lokasi stok event.
2. Admin menugaskan Event Manager dan Sales.
3. Barang ditransfer dari lokasi toko ke lokasi event.
4. Sistem mengurangi saldo toko saat pengiriman.
5. Petugas event mengonfirmasi penerimaan; saldo event baru bertambah.
6. Sales hanya dapat checkout pada event yang ditugaskan.
7. Transaksi event memotong stok lokasi event dan mencatat sales.

## Penutupan event
1. Petugas menghitung stok fisik seluruh produk yang masih memiliki saldo.
2. Jumlah fisik dipisahkan menjadi retur layak jual dan rusak.
3. Selisih sistem dengan hitung fisik dicatat sebagai hilang/selisih.
4. Dokumen diajukan dan disetujui oleh pemegang permission penutupan.
5. Setelah persetujuan, stok event dikeluarkan; retur layak jual ditambahkan ke toko.
6. Event dan lokasi stok dinonaktifkan.

## Membership & promosi
- Pelanggan dapat diaktifkan sebagai member pada tier tertentu.
- Diskon tier dihitung pada backend.
- Promosi dapat berlaku untuk pesanan, produk atau kategori dan dapat dibatasi ke tier.
- Voucher dapat dibatasi jumlah pemakaian, tanggal berlaku dan pelanggan tertentu.
- Poin dicatat pada ledger dan snapshot reward transaksi.

## Status offline
Offline checkout belum diaktifkan. Menjual offline memerlukan mekanisme perangkat terdaftar, snapshot harga/diskon yang tervalidasi, antrean transaksi terenkripsi, serta strategi konflik stok saat sinkronisasi.
