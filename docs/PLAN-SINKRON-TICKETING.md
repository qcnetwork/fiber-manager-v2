# Plan: Sinkron pelanggan Ticketing → QC FiberMap

> **Status (3 Desember 2026)**
> - **Tahap 1: selesai** di branch `fitur/sinkron-ticketing`. Belum dicoba dengan API Ticketing asli, karena token belum ada. `CustomerFactory` tidak dibuat; test membuat pelanggan langsung.
> - **Tahap 2: menunggu** Ticketing membuat `PUT /customers/{id}/location`.
> - **Tahap 3: selesai.** Berbeda dari rencana awal, **tanpa Sanctum**: satu token `FIBERMAP_API_TOKEN` di `.env` (middleware `EnsureIntegrationToken`), karena pemakainya hanya Ticketing dan API-nya hanya-baca. Ketiga endpoint (5.1, 5.2, 5.3) dibuat; `map_url` belum. Detail respons ada di `docs/API-INTEGRASI-TICKETING.md` bagian 5.

## Konteks

Ticketing sudah punya API baca (https://ticketing.qcnetwork.net/webdocapi, `GET /api/v1/customers`, token Bearer, 120 req/menit, per halaman maks. 500, filter `updated_since`). Sesuai keputusan integrasi, **Ticketing adalah master data pelanggan** (nama, WA, alamat), sedangkan **FiberMap adalah acuan data jaringan** (ODP, port, kabel drop, ONT SN). Saat ini data pelanggan diketik dua kali di dua aplikasi dan bisa berbeda.

Keputusan yang sudah diambil:

| Hal | Keputusan |
|---|---|
| Kunci penghubung | `id` di Ticketing = `customer_code` di FiberMap. Selalu string, tidak dikonversi ke angka. |
| Nama / WA / alamat | Master di Ticketing. Untuk pelanggan yang tertaut, kolom ini **baca-saja** di FiberMap. |
| Data jaringan (OLT/ODC/ODP/port) | Disimpan di kedua aplikasi, **acuannya FiberMap**. Sinkron tidak pernah mengubah data jaringan FiberMap. |
| Lokasi (lat/lng) | Selama API kirim-lokasi belum ada: **lokasi FiberMap tetap**. Lokasi Ticketing hanya mengisi pelanggan yang belum punya titik. Kalau berbeda, masuk daftar "beda lokasi" untuk admin. |
| Pelanggan Ticketing yang belum ada di FiberMap | Disimpan sebagai **daftar terpisah**. Dipilih saat teknisi mengisi port ODP. Tidak ada pelanggan FiberMap yang dibuat tanpa ODP. |
| API kirim-lokasi (FiberMap → Ticketing) | Dibuat nanti oleh Ticketing → Tahap 2. |
| API FiberMap untuk Ticketing | Dibuat nanti → Tahap 3. |

Hasil yang diinginkan: data pelanggan cukup diisi sekali di Ticketing, FiberMap ikut terbarui otomatis tiap 10 menit, dan admin punya satu halaman untuk melihat pelanggan yang belum tertaut atau datanya berbeda.

---

## Tahap 1 (dikerjakan sekarang): tarik pelanggan dari Ticketing

### 1. Konfigurasi dan klien API
- `config/services.php`: entri `ticketing` → `url` (`TICKETING_API_URL`, default `https://ticketing.qcnetwork.net/api/v1`) dan `token` (`TICKETING_API_TOKEN`). Tambahkan juga ke `.env.example` (tanpa nilai token).
- **Baru** `app/Services/TicketingApi.php`, mengikuti pola `app/Services/QcnetPsb.php`:
  - `configured()`, `http()` (Bearer token, `CaBundle`, connectTimeout 5 s, timeout 20 s, `acceptJson`).
  - `customers(?string $updatedSince, int $page)` dengan `per_page=500`, dan `eachCustomer(?since)` yang mengikuti `meta.last_page`.
  - 429 → tunggu sesuai `Retry-After` (maks. sekali), 401 → pesan "token Ticketing tidak valid".
- **Baru** `app/Exceptions/TicketingApiException.php` (pola `QcnetPsbException`).
- Token hanya dipakai di server, tidak pernah dikirim ke browser.

### 2. Database (2 tabel baru, tabel `customers` tidak diubah)
- `ticketing_customers`: salinan semua pelanggan Ticketing.
  `ticketing_id` (string 50, unik), `name`, `phone`, `address`, `lat`, `lng`, `network` (JSON: olt, odc, odp, odp_port, updated_at), `remote_updated_at`, `synced_at`, timestamps.
- `ticketing_sync_runs`: riwayat sinkron. `started_at`, `finished_at`, `mode` (penuh/berubah), jumlah diambil / baru / berubah / pelanggan FiberMap diperbarui, `error`.
- Model `TicketingCustomer` (tanpa scope area; semua staf non-sales boleh mencari) dan `TicketingSyncRun`.
- Waktu sinkron terakhir disimpan di `Setting` (`app/Models/Setting.php`) dengan kunci `ticketing.last_sync_at`.

### 3. Perintah sinkron `php artisan ticketing:sinkron {--penuh}`
- **Baru** `app/Console/Commands/SyncTicketingCustomers.php` + logika di `app/Services/TicketingSync.php` (supaya bisa dipanggil juga dari tombol admin).
- Langkah:
  1. Ambil pelanggan dari Ticketing: `--penuh` = semua, selain itu `updated_since` = waktu sinkron terakhir dikurangi 5 menit (cadangan jam yang tidak sama).
  2. Simpan/perbarui di `ticketing_customers` (upsert per `ticketing_id`).
  3. Untuk pelanggan FiberMap yang `customer_code`-nya sama:
     - nama, WA, alamat → ditimpa dari Ticketing;
     - lat/lng → diisi **hanya kalau FiberMap masih kosong**;
     - data jaringan, paket, ONT SN, status, port → **tidak disentuh**.
  4. Catat hasil di `ticketing_sync_runs`. Waktu sinkron terakhir hanya dimajukan kalau semua halaman berhasil diambil.
- Pelanggan yang hilang dari Ticketing tidak dihapus di FiberMap.
- Jadwal di `routes/console.php`: setiap 10 menit, `withoutOverlapping()`, hanya jalan kalau token sudah diisi. Cron scheduler di server sudah ada.

### 4. Halaman admin "Integrasi Ticketing" (`/admin/ticketing`)
- Hanya untuk super admin dan helpdesk (`EnsureAdministrator`, grup `routes/web.php` prefix `admin`). Menu di `allAdminNavItems` di `resources/js/components/AppSidebar.vue`.
- **Baru** `app/Http/Controllers/Admin/TicketingController.php` + `resources/js/pages/admin/Ticketing.vue`.
- Isi halaman:
  - **Status:** sinkron terakhir, hasilnya, error terakhir, tombol **Sinkron sekarang** (dibatasi 1×/menit).
  - **Ringkasan:** jumlah pelanggan Ticketing, pelanggan FiberMap tertaut / belum tertaut.
  - Tab **Belum tertaut:** pelanggan FiberMap tanpa kode atau kodenya tidak ada di Ticketing. Tombol **Tautkan** → cari pelanggan Ticketing (nama/WA/ID) → kode FiberMap diganti dengan ID Ticketing dan nama/WA/alamat langsung disamakan. Ada konfirmasi yang menampilkan data lama vs data Ticketing.
  - Tab **Beda lokasi:** tertaut, keduanya punya titik, selisih > 20 m. Tampilkan jarak dan tombol buka di peta. Hanya informasi; lokasi FiberMap tetap.
  - Tab **Beda ODP/port:** ODP/port di Ticketing tidak sama dengan ODP/port pelanggan di FiberMap. Informasi untuk membetulkan data Ticketing; FiberMap acuannya.
  - Tab **Belum dipasang di FiberMap:** pelanggan Ticketing tanpa pasangan di FiberMap (hanya daftar + pencarian).

### 5. Form port ODP dan pelanggan
- **Baru** endpoint `GET /ticketing-customers?q=` (non-sales, `canEditNetwork`): 20 hasil teratas yang belum tertaut ke pelanggan FiberMap mana pun, dicari dari ID, nama, WA, alamat.
- `resources/js/components/map/PortDialog.vue` (isi pelanggan saat port diisi): kotak **Cari pelanggan Ticketing**. Memilih pelanggan mengisi kode, nama, WA, alamat, dan lokasi (lokasi hanya kalau masih kosong). Input manual tetap bisa dipakai, misalnya kalau token belum diatur atau pelanggan belum ada di Ticketing.
- `resources/js/components/map/CustomerForm.vue` dan `CustomerPanel.vue`: kalau pelanggan tertaut, nama/WA/alamat/kode tampil terkunci dengan keterangan "Data dari Ticketing, ubah di Ticketing". Panel juga menampilkan label "Tertaut ke Ticketing".
- **Penegakan di server:** helper `Customer::ticketingLink()` (relasi ke `TicketingCustomer` lewat `customer_code`). Di `CustomerController::update` dan `OdpPortController::update`, untuk pelanggan tertaut nilai nama/WA/alamat selalu diambil dari salinan Ticketing, dan kode tidak bisa diganti. Ini juga berlaku saat perubahan teknisi diputar ulang dari approval (`HoldForApproval` memakai controller yang sama).

### 6. Pengujian (`php artisan test`, sqlite in-memory)
- `tests/Feature/TicketingApiTest.php`: `Http::fake` + `Http::preventStrayRequests()` (pola `tests/Feature/QcnetPsbTest.php`). Mencakup paginasi, `updated_since`, 401, 429, dan token kosong.
- `tests/Feature/TicketingSyncTest.php`:
  - nama/WA/alamat ditimpa;
  - lokasi hanya mengisi yang kosong;
  - ODP/port/paket/ONT tidak berubah;
  - kode tetap string (`2013.0599`, `0123` utuh);
  - waktu sinkron tidak maju kalau gagal di tengah;
  - pelanggan yang hilang tidak dihapus.
- `tests/Feature/TicketingAdminTest.php`:
  - akses admin vs teknisi/sales;
  - tautkan pelanggan;
  - daftar beda lokasi dan beda ODP;
  - pencarian `/ticketing-customers` diblokir untuk sales;
  - field terkunci untuk pelanggan tertaut, termasuk lewat approval.
- Tambah `database/factories/CustomerFactory.php` dan `TicketingCustomerFactory.php` (belum ada factory pelanggan).

### 7. Dokumen
- Perbarui `docs/API-INTEGRASI-TICKETING.md` sesuai keputusan di atas:
  - kunci `id`;
  - base URL asli;
  - format respons asli (`latitude`/`longitude`, `network`);
  - data jaringan acuan FiberMap;
  - lokasi FiberMap tetap sampai Tahap 2.
- Commit dokumen itu bersama fitur ini.
- Tambahkan `TICKETING_API_URL` dan `TICKETING_API_TOKEN` ke contoh `.env` di `DEPLOY-SERVER-TICKETING.txt`.

### Peluncuran Tahap 1
1. **Lokal:** backup → migrate → isi token di `.env` → `php artisan ticketing:sinkron --penuh` → buka halaman admin dan periksa angka (data per 23-11: 336 pelanggan, 205 berkode).
2. **Tautkan manual:** pelanggan yang belum tertaut ditautkan dari halaman admin. Ini pekerjaan admin, bisa bertahap.
3. **Server:** ikuti bagian 15 `DEPLOY-SERVER-TICKETING.txt` + isi token, lalu jalankan sinkron penuh sekali. Setelah itu jadwal 10 menit berjalan sendiri.

---

## Tahap 2 (nanti, setelah Ticketing membuat API kirim-lokasi)
- Saat lokasi pelanggan tertaut diubah di FiberMap, FiberMap menandai "perlu dikirim", lalu scheduler mengirim `PUT /customers/{id}/location` tiap 10 menit dan mengulang kalau gagal. Server tidak punya queue worker, jadi tidak memakai queue.
- Aturan konflik: lokasi yang diukur paling akhir yang menang (perlu `location_updated_at` dari Ticketing).
- Daftar "beda lokasi" otomatis berkurang setelah ini jalan.

## Tahap 3 (nanti): API FiberMap untuk Ticketing
- `php artisan install:api` (Sanctum), token khusus untuk Ticketing dengan izin baca.
- `GET /api/v1/customers/{id}/network`: OLT/ODC/ODP/port/kabel drop/ONT SN dari FiberMap (acuan). Ticketing memakainya untuk memperbarui salinan data jaringannya.
- Opsional: `GET /api/v1/odps/{kode}/customers` (pelanggan terdampak) dan `GET /api/v1/coverage?lat=&lng=`.

---

## File utama Tahap 1
- Baru:
  - `app/Services/TicketingApi.php`, `app/Services/TicketingSync.php`, `app/Exceptions/TicketingApiException.php`
  - `app/Models/TicketingCustomer.php`, `app/Models/TicketingSyncRun.php`
  - `app/Console/Commands/SyncTicketingCustomers.php`
  - `app/Http/Controllers/Admin/TicketingController.php`, `app/Http/Controllers/TicketingCustomerController.php`
  - 2 migrasi
  - `resources/js/pages/admin/Ticketing.vue`
  - factory dan 3 file test
- Diubah:
  - `config/services.php`, `.env.example`, `routes/web.php`, `routes/console.php`
  - `app/Models/Customer.php`, `app/Http/Controllers/CustomerController.php`, `app/Http/Controllers/OdpPortController.php`
  - `resources/js/components/AppSidebar.vue`, `resources/js/components/map/PortDialog.vue`, `CustomerForm.vue`, `CustomerPanel.vue`, `resources/js/types/network.ts`
  - `docs/API-INTEGRASI-TICKETING.md`, `DEPLOY-SERVER-TICKETING.txt`

## Verifikasi
- `php artisan test` (semua lulus, termasuk test baru), `vue-tsc`, ESLint, `npm run build`.
- Uji dengan API Ticketing asli di lokal. API hanya-baca, jadi aman untuk Ticketing.
  - Data FiberMap lokal adalah data produksi, jadi backup dulu.
  - Sinkron penuh, lalu cek angka di halaman admin.
  - Cocokkan beberapa pelanggan secara manual dengan halaman Ticketing.
- Cek di browser (desktop + lebar ponsel):
  - cari dan pilih pelanggan Ticketing di form port;
  - kolom terkunci untuk pelanggan tertaut;
  - tautkan dari halaman admin;
  - akun teknisi lewat approval.
- Dikerjakan di branch baru `fitur/sinkron-ticketing`, lalu PR seperti biasa.
