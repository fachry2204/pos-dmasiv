# POS-DMASIV — Peta Layar Operasional

| Layar | Route | Endpoint utama |
|---|---|---|
| Dashboard | /dashboard | GET /api/dashboard |
| Kasir toko | /pos/store | products, inventory, customers, POST /sales |
| Kasir event | /pos/event | POS event, active events, event assignment |
| Produk | /products | products, categories |
| Stok gudang | /inventory | inventory summary, locations, adjustments |
| Transfer stok | /transfers | transfers, receive |
| Manajemen event | /events | events, staff, assignments, activate |
| Tutup event | /events/:id/closing | event detail, closing, approval |
| Pelanggan/member | /customers | customers, membership tiers |
| Promosi/voucher | /promotions | promotions, vouchers |
| Transaksi/laporan | /transactions, /reports | sales, sales detail |

## Proses
1. Buat event dan lokasi stok sementara.
2. Tugaskan sales dan manager ke event.
3. Buat transfer dari gudang toko; stok sumber berkurang saat dikirim.
4. Penerima mengonfirmasi barang; stok lokasi event bertambah setelah konfirmasi.
5. Sales melakukan POS event. Server memeriksa assignment, harga, diskon, pembayaran dan stok.
6. Tutup event dengan hitung fisik, pisahkan retur layak jual, rusak, dan hilang.
7. Setelah persetujuan, hanya barang layak jual kembali menambah stok toko.

## Catatan
- Harga, promo dan diskon member dihitung ulang di backend.
- Checkout dan transfer memakai idempotency key.
- Struk menggunakan browser print dialog untuk kertas thermal 58/80 mm.
- Offline POS dan direct printer belum tersedia.
- Build Vite dan integrasi MySQL perlu diuji pada skeleton Laravel 13 lengkap.
