# Desain Offline-First POS-DMASIV

Status: fondasi backend perangkat dan monitoring sudah dibuat pada branch `feature/offline-first-pos`; alur checkout offline, kuota stok, grant, IndexedDB, dan sync engine masih tahap berikutnya.
Target: seluruh POS (toko utama dan lokasi event) dapat beroperasi saat internet terputus.

## 1. Prinsip arsitektur

- Online-first saat koneksi tersedia, offline-capable saat jaringan hilang.
- MySQL adalah sumber pencatatan pusat; IndexedDB menjadi penyimpanan operasional sementara di perangkat.
- Transaksi lokal belum final di server sebelum server mengakuinya.
- Setiap transaksi memiliki UUID/idempotency key stabil yang tidak berubah saat retry.
- Antrean transaksi tidak boleh dihapus otomatis.
- Service Worker hanya menyajikan app shell dan aset statis; jangan cache respons API sensitif secara sembarang.

## 2. Komponen

### Frontend (Vue 3 + Vite)
- Service Worker: precache app shell, JS/CSS/font/icon; navigasi fallback ke shell.
- IndexedDB: device, catalog snapshot, stock quota, customer snapshot opsional, event snapshot, pending sales, sync attempts, conflict records.
- Offline repository: baca/tulis transaksi dan snapshot secara atomik.
- Connectivity monitor: navigator.onLine bukan bukti server tersedia; status online hanya jika health-check API berhasil.
- Sync engine: antrean FIFO per perangkat, retry exponential backoff dengan jitter, batch kecil, idempotency key stabil, status per transaksi.
- POS UI: indikator koneksi, jumlah pending, status kuota stok, label transaksi offline dan panel konflik.
- Device enrollment: perangkat didaftarkan saat online dan dapat dicabut Owner/Admin.

### Backend (Laravel + MySQL)
- Device registry dan revocation.
- Offline session grant bertanda tangan server, berumur pendek, berisi user/device/permissions/scope lokasi/event; tidak menyimpan password.
- Snapshot bootstrap per perangkat dan lokasi.
- Alokasi kuota stok offline per perangkat/lokasi/produk.
- Endpoint sinkronisasi idempotent yang menjalankan aturan checkout server yang sama.
- Audit log untuk alokasi, transaksi offline, hasil sync, konflik, dan pencabutan perangkat.

## 3. Alur operasional

### A. Persiapan saat online
1. User login online dengan Sanctum.
2. Perangkat didaftarkan dan diberi device ID.
3. Server mengeluarkan offline grant bertanda tangan dengan masa berlaku terbatas.
4. Perangkat mengunduh app shell, produk/harga, kategori, lokasi, event dan assignment yang diizinkan, serta data minimum yang dibutuhkan.
5. Server mengalokasikan kuota stok offline per produk untuk perangkat dan lokasi.
6. Frontend menyimpan snapshot dan kuota di IndexedDB; timestamp dan versi snapshot dicatat.
7. POS menampilkan status Siap offline hanya jika grant dan snapshot masih valid.

### B. Penjualan saat online
- Checkout tetap menggunakan endpoint online saat ini.
- Client membuat UUID idempotency key satu kali untuk satu niat transaksi.
- Jika request timeout setelah server mungkin telah commit, client mencari hasil berdasarkan idempotency key atau mengulang payload yang sama; jangan membuat key baru.

### C. Penjualan saat offline
1. Validasi offline grant, expiry, device binding, role/permission, lokasi dan event.
2. Validasi produk aktif pada snapshot dan harga snapshot yang berlaku.
3. Pastikan kuota offline produk cukup; kurangi kuota lokal dalam satu transaksi IndexedDB atomik.
4. Default pembayaran offline hanya tunai. Pembayaran digital tidak boleh dianggap lunas tanpa konfirmasi penyedia pembayaran.
5. Simpan sale, item, payment, snapshot harga, cashier, device, waktu perangkat, dan UUID secara atomik di IndexedDB.
6. Tampilkan nomor lokal unik seperti OFF-device-sequence dan status OFFLINE_PENDING.
7. Cetak struk dengan label OFFLINE - BELUM TERSINKRONISASI; jangan tampilkan nomor sale server.
8. Jika penyimpanan lokal gagal/penuh, batalkan checkout dan jangan tampilkan sukses.

### D. Sinkronisasi saat online kembali
1. Health-check server berhasil dan grant/device masih valid.
2. Ambil transaksi PENDING secara FIFO.
3. Kirim satu per satu atau batch kecil ke endpoint sync.
4. Server validasi device, grant, user, scope, kuota alokasi, product, location/event, payment, idempotency dan fingerprint payload.
5. Server mengunci allocation dan stock balance dalam transaksi DB; mengurangi kuota server dan stok aktual secara atomik; menjalankan aturan checkout yang sama dengan online checkout.
6. Retry dengan key dan payload identik mengembalikan hasil sale yang sama, tidak membuat sale/mutasi stok baru.
7. Response accepted menyimpan server sale ID/number dan status SYNCED.
8. Response conflict/rejected menyimpan alasan dan payload; status NEEDS_REVIEW. Tidak menghapus transaksi lokal atau mengubahnya diam-diam.
9. Setelah sinkronisasi, refresh snapshot dan kuota.

## 4. Kuota stok offline dan konsistensi multi-device

Tanpa alokasi kuota per perangkat, dua perangkat offline dapat menjual stok yang sama secara bersamaan. Karena itu, offline sales hanya dapat menggunakan stok yang telah dialokasikan server untuk device + location + product.

Contoh: stok bebas produk X = 50. Server membagikan 10 unit ke perangkat A dan 8 unit ke perangkat B. A dan B hanya dapat memakai kuota masing-masing; stok yang tidak dialokasikan tidak boleh dijual offline.

Tabel backend yang disarankan:
- pos_devices: UUID, user registrant, label, platform, last_seen_at, revoked_at.
- offline_grants: device, user, scope lokasi/event, permission snapshot, issued_at, expires_at, signature/hash, revoked_at.
- offline_stock_allocations: device, location, product, allocated_quantity, consumed_quantity, expires_at, status; unique device+location+product+allocation batch.
- offline_sync_batches (opsional): device, batch UUID, status, received_at, completed_at.
- offline_sync_conflicts: device, local transaction UUID, reason, payload reference, resolution metadata.

Constraint penting: unique device UUID; unique sales.idempotency_key tetap menjadi pertahanan deduplikasi; consumption allocation dan stock decrement harus berada dalam satu DB transaction dengan row locks.

## 5. Kebijakan fitur offline

| Fitur | Kebijakan |
|---|---|
| Scan barcode dan cari produk | Ya, dari snapshot |
| Penjualan tunai | Ya, selama grant/snapshot/quota valid |
| Struk | Ya, ditandai belum tersinkron |
| Kasir toko dan event | Ya, hanya scope yang telah diizinkan |
| Harga | Gunakan snapshot; harga baru berlaku setelah refresh |
| Customer/member | Hanya data yang sudah tersimpan; pendaftaran/edit dibatasi |
| Diskon member | Hanya jika aturan dan tier tersimpan di snapshot |
| Promosi sederhana | Hanya promosi yang sudah di-cache dan masih berlaku |
| Voucher dengan limit global | Tidak |
| Redeem poin/perubahan saldo poin | Tidak |
| QRIS/transfer/debit/kredit | Tidak dianggap lunas offline |
| Refund, void, koreksi stok, transfer stok | Online dan berotorisasi |
| Tutup shift | Catat hitung kas lokal; finalisasi/rekonsiliasi setelah sync |
| Tutup event | Online setelah seluruh perangkat sync dan rekonsiliasi |

## 6. Autentikasi dan keamanan perangkat

- Offline access hanya setelah login online dan enrollment perangkat.
- Tidak menyimpan password atau Sanctum personal access token sebagai bukti offline.
- Grant ditandatangani server, dibatasi waktu (usulan awal 12 jam), user, device, lokasi/event dan permission; perubahan/revocation berlaku saat perangkat kembali online.
- Perangkat bersama harus memiliki PIN lokal per user atau login ulang online sebelum pergantian user; PIN hanya verifier lokal yang di-hash dengan Web Crypto, bukan pengganti autentikasi server.
- Data sensitif diminimalkan; customer snapshot dapat dimatikan.
- Sediakan logout/clear local data dan remote revoke.
- IndexedDB tidak dianggap terenkripsi secara default; jangan simpan data rahasia yang tidak diperlukan.

## 7. Status transaksi

- PENDING: tersimpan lokal, menunggu sync.
- SYNCING: sedang dikirim.
- SYNCED: server menerima dan memberikan sale ID/number.
- NEEDS_REVIEW: server menolak atau menemukan konflik; payload tetap tersimpan.
- CANCELLED_LOCAL: hanya draft yang belum dibayar/di-commit lokal, bukan sale yang sudah tercetak sukses.

Status perangkat:
- ONLINE: API health-check berhasil.
- OFFLINE: API tidak dapat dijangkau.
- OFFLINE_READY: offline grant, snapshot dan kuota tersedia serta valid.
- OFFLINE_LIMITED: grant/snapshot/quota kedaluwarsa atau data tidak lengkap.

## 8. Implementasi tahap pertama

Fondasi backend pada branch `feature/offline-first-pos`:
- Tabel `pos_devices` untuk identitas perangkat yang tidak bergantung pada akun kasir.
- Metadata sumber transaksi pada `sales`: `source`, `pos_device_id`, dan `local_transaction_id`.
- API registrasi/list perangkat, pencabutan perangkat, heartbeat jumlah transaksi pending, dan monitoring.
- Kredensial perangkat acak ditampilkan satu kali saat enrollment; server hanya menyimpan SHA-256 hash dan heartbeat memerlukan kredensial tersebut.
- Alokasi stok offline per perangkat/lokasi/produk dibuat dengan row lock dan memeriksa stok bebas setelah reserved stock serta alokasi aktif lain dikurangi.
- Checkout online mengurangi kuota offline aktif dari stok yang dapat dijual sehingga tidak menghabiskan stok yang sudah dicadangkan untuk perangkat offline.
- Perangkat dengan pending count terakhir lebih dari nol tidak dapat dicabut melalui endpoint biasa.
- Dashboard monitoring menampilkan jumlah pending berdasarkan laporan terakhir perangkat. Angka ini adalah laporan terakhir, bukan pembacaan langsung dari IndexedDB; tampilkan waktu laporan agar Admin mengetahui tingkat kesegarannya.

Endpoint tahap pertama (semua di balik Sanctum):
- `GET /api/offline/devices`
- `POST /api/offline/devices`
- `GET /api/offline/devices/{device}/allocations`
- `POST /api/offline/devices/{device}/allocations`
- `PATCH /api/offline/devices/{device}/revoke`
- `POST /api/offline/devices/{device}/heartbeat`
- `GET /api/offline/monitoring`

Tahap berikutnya menambahkan:
- Offline grant terikat ke satu perangkat, satu akun kasir, satu lokasi, dan opsional satu event.
- Grant maksimal berlaku 12 jam; hanya satu grant aktif per perangkat. Perangkat yang masih melaporkan transaksi pending tidak dapat menerima grant baru.
- Bootstrap mengembalikan katalog yang hanya berisi produk dengan kuota aktif milik perangkat tersebut.
- Endpoint sync menerima transaksi tunai saja, memvalidasi device token + grant token, memeriksa waktu transaksi terhadap masa grant, dan menggunakan idempotency key deterministik.
- Sinkronisasi mengurangi stok fisik dan mengonsumsi kuota alokasi perangkat dalam transaksi database yang sama.
- Retry dengan ID transaksi lokal yang sama mengembalikan penjualan yang sudah tercatat tanpa mengurangi stok dua kali.
- Alokasi offline tetap dianggap dicadangkan setelah masa grant berakhir sampai perangkat direkonsiliasi atau dicabut secara aman. Ini mencegah stok yang masih mungkin terjual offline dilepas kembali ke penjualan online.
- Pencabutan perangkat hanya mencabut grant. Alokasi stok yang tersisa tetap dicadangkan dan tidak dilepas otomatis.
- Perangkat hilang dapat dicabut dengan `force_lost_device`, konfirmasi admin, dan alasan wajib. Identitas admin serta alasan disimpan pada data perangkat.
- Sisa kuota perangkat hilang tetap menahan stok sampai Admin menjalankan rekonsiliasi kuota secara eksplisit.
- Pelepasan kuota hanya melalui `POST /api/offline/devices/{device}/reconcile-allocations`, wajib disertai konfirmasi admin dan alasan; hasilnya dicatat di `offline_allocation_reconciliations`.
- Sync menggunakan retry bertahap exponential backoff dengan jitter; transaksi yang perlu ditinjau tidak dihapus otomatis.

Endpoint tambahan:
- `POST /api/offline/devices/{device}/grants` (Sanctum; Owner/Admin)
- `POST /api/offline/devices/{device}/reconcile-allocations` (Sanctum; Owner/Admin; wajib konfirmasi dan alasan)
- `POST /api/offline/bootstrap` (Sanctum + X-POS-Device-Token)
- `POST /api/offline/sync` (device token + offline grant token; tidak memerlukan sesi Sanctum kasir)

Batasan tahap sync:
- Pembayaran tunai saja.
- Tanpa member/customer, redeem poin, voucher, dan promosi.
- Transaksi tetap divalidasi ulang oleh backend.
- ID transaksi lokal harus UUID dan tidak boleh dipakai oleh perangkat lain.

Frontend IndexedDB, service worker, layar enrollment perangkat, checkout offline, antrean sync otomatis, konflik/review UI, dan penghapusan lokal 30 hari setelah sync sukses masih perlu dikerjakan. Jangan aktifkan mode offline di kasir sebelum tahap frontend dan QA selesai.

## 9. Urutan implementasi

1. Fondasi backend: device registry, grant, stock allocation, migrations, policies, audit.
2. API bootstrap dan alokasi quota dengan locking dan expiry.
3. IndexedDB repository dan offline app shell/service worker.
4. Offline authentication gate, device enrollment, cached catalog.
5. Offline checkout dan receipt state.
6. Sync API, idempotency, fingerprint, conflict queue dan admin resolution.
7. Dashboard status perangkat, pending sync dan quota.
8. Kas shift, rekonsiliasi cash, dan integrasi laporan.
9. QA multi-device dan race-condition tests.

## 10. Kriteria penerimaan

- POS toko dan event dapat dibuka setelah app shell terpasang dan perangkat memiliki snapshot/grant valid.
- Penjualan tunai offline tetap tersimpan setelah reload/browser restart.
- Setiap transaksi offline tercatat tepat satu kali di server walau request dikirim ulang.
- Kuota offline tidak dapat dipakai lintas device atau lokasi.
- Dua perangkat tidak dapat menghabiskan alokasi yang sama.
- Offline receipt selalu menyatakan belum tersinkron.
- Transaksi pending tidak hilang saat refresh, browser crash, atau koneksi putus.
- Rejected/conflicted transaction tetap dapat ditinjau Admin.
- Device revoked/expired tidak dapat memulai transaksi offline baru setelah grant diketahui tidak valid.
- CI mencakup migration, API feature tests, idempotency, quota race tests, IndexedDB unit tests dan frontend build.
