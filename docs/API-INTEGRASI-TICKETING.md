# API Contract: Integrasi QC FiberMap ⇄ Ticketing

Versi kontrak: **v1** · diperbarui 3 Desember 2026
Status:
- **Bagian 4.1/4.2 sudah berjalan.** API baca Ticketing sudah ada (dokumentasi: https://ticketing.qcnetwork.net/webdocapi, perlu login), dan FiberMap menariknya tiap 10 menit (Tahap 1).
- **Bagian 5 (API FiberMap untuk Ticketing) sudah dibuat** (Tahap 3) dan menunggu dipakai Ticketing.
- **Bagian 4.3 (kirim lokasi dari FiberMap)** masih rencana (Tahap 2): menunggu API dari Ticketing.

---

## 1. Latar belakang dan keputusan

| Keputusan | Isi |
|---|---|
| Master data pelanggan | **Ticketing.** Nama, telepon (WA) dan alamat dibuat dan diubah di Ticketing. Di FiberMap, untuk pelanggan yang tertaut, kolom ini **baca-saja**. |
| Data jaringan | Disimpan di **kedua** aplikasi, tapi **acuannya FiberMap**: POP/OLT/ODC/ODP, port, kabel drop, ONT SN, paket, dan foto instalasi. Sinkron tidak pernah mengubah data jaringan FiberMap. Kalau ODP/port di Ticketing berbeda, FiberMap hanya menampilkannya di halaman admin "Integrasi Ticketing" agar data Ticketing dibetulkan. |
| Kunci penghubung | **`id` pelanggan di Ticketing = `customer_code` di FiberMap** (contoh `202501058`, `2013.0599`). Selalu berupa **string**, jangan dikonversi ke angka, karena titik dan nol di depan harus tetap utuh. |
| Cara integrasi | **Hanya lewat API HTTPS.** Tidak ada akses langsung ke database aplikasi lain. |
| Lokasi (lat/lng) | Disimpan di **kedua** aplikasi. Sampai API kirim-lokasi (4.3) ada, **lokasi FiberMap yang dipakai**: lokasi Ticketing hanya mengisi pelanggan FiberMap yang belum punya titik. Selisih lebih dari 20 m ditampilkan di halaman admin. |
| Pelanggan Ticketing yang belum ada di FiberMap | Disimpan sebagai daftar salinan (`ticketing_customers`) dan **dipilih saat teknisi mengisi port ODP**. FiberMap tidak membuat pelanggan tanpa port, karena POP/area pelanggan diambil dari ODP-nya. |

Akibatnya, FiberMap menyimpan **salinan baca-saja** nama/telepon/alamat dari Ticketing dan tidak mengizinkan data itu diubah di FiberMap.

## 2. Konvensi umum

- **Base URL**
  - Ticketing: `https://ticketing.qcnetwork.net/api/v1` (batas 120 request per menit)
  - FiberMap: `https://odp.qcnetwork.net/api/v1` (Tahap 3)
- **Format:** JSON UTF-8. Header `Accept: application/json` wajib, dan `Content-Type: application/json` untuk request yang punya body.
- **Waktu:** ISO 8601 dengan zona waktu, misalnya `2026-11-27T14:05:00+07:00`.
- **Koordinat:** derajat desimal WGS84, 7 angka di belakang koma; `lat` dan `lng` terpisah. Nilai `null` berarti lokasi belum diketahui.
- **Nama field:** `snake_case`, dalam bahasa Inggris, sama di kedua aplikasi.
- **Paginasi** (endpoint daftar): `?page=1&per_page=100` (maksimal 500). Respons:
  ```json
  { "data": [ ... ], "meta": { "page": 1, "per_page": 100, "total": 336, "last_page": 4 } }
  ```
- **Error:** format bawaan Laravel.
  ```json
  { "message": "Pelanggan tidak ditemukan.", "errors": { "lat": ["..."] } }
  ```
  | Kode | Arti |
  |---|---|
  | 200 / 201 | Berhasil |
  | 401 | Token tidak ada atau salah |
  | 403 | Token valid, tapi tidak punya izin untuk aksi ini |
  | 404 | `customer_code` / ODP tidak ditemukan |
  | 409 | Konflik: data di sisi penerima lebih baru (lihat 4.3) |
  | 422 | Validasi gagal (`errors` berisi detail per field) |
  | 429 | Terlalu banyak request; ulangi setelah header `Retry-After` |
  | 5xx | Gangguan server; boleh dicoba ulang dengan jeda bertahap |

## 3. Autentikasi

- Setiap aplikasi menerbitkan **token API** untuk aplikasi lainnya, dikirim di header `Authorization: Bearer <token>`.
  | Token | Diterbitkan oleh | Dipakai oleh | Isi |
  |---|---|---|---|
  | `TICKETING_API_TOKEN` | Ticketing (admin Ticketing) | FiberMap | baca pelanggan (4.1, 4.2); nanti juga kirim lokasi (4.3) |
  | `FIBERMAP_API_TOKEN` | FiberMap (di `.env` FiberMap) | Ticketing | baca data jaringan dan coverage (bagian 5), hanya-baca |
- `FIBERMAP_API_TOKEN` adalah satu token acak di `.env` server FiberMap, bukan Sanctum, karena pemakainya hanya Ticketing dan API-nya hanya-baca.
  - Buat dengan `php -r "echo bin2hex(random_bytes(32));"`, isi di `.env` FiberMap, lalu berikan ke admin Ticketing lewat jalur aman.
  - Kosong = API FiberMap tertutup (`401`).
  - Mengganti token = ganti nilainya di `.env` FiberMap dan Ticketing.
- Token disimpan di `.env` masing-masing, tidak pernah di repo atau di chat.
- Batas laju: Ticketing 120 request/menit; FiberMap **60 request/menit**.
- Hanya lewat HTTPS. Kedua aplikasi ada di server yang sama (`ticketing-qcnet`), tapi tetap memanggil lewat domain HTTPS.

---

## 4. API yang disediakan Ticketing (dipakai FiberMap)

### 4.1 `GET /customers` — daftar pelanggan (untuk sinkronisasi) · **sudah ada**

Token Bearer dari admin Ticketing. Di FiberMap disimpan di `.env` server sebagai `TICKETING_API_URL` dan `TICKETING_API_TOKEN`.

| Query | Keterangan |
|---|---|
| `updated_since` | Opsional. Hanya pelanggan yang berubah setelah waktu ini, dalam waktu lokal Ticketing (WIB), misalnya `2026-12-01T00:00:00`. |
| `q`, `has_location`, `olt`, `odp` | Filter lain (tidak dipakai FiberMap). |
| `page`, `per_page` | Paginasi, `per_page` 1–500. FiberMap memakai 500. |

Respons `200` (format asli Ticketing):
```json
{
  "data": [
    {
      "id": "202501058",
      "name": "Rika Contoh",
      "phone": "6282220000001",
      "address": "Makam Dowo",
      "latitude": -7.0519816,
      "longitude": 109.7136385,
      "maps_url": "https://www.google.com/maps?q=-7.0519816,109.7136385",
      "network": { "olt": "OLT-1", "odc": "ODC-3", "odp": "ODP-12", "odp_port": 4, "updated_at": "2026-12-01T10:00:00+07:00" },
      "created_at": "2026-11-01T09:00:00+07:00",
      "updated_at": "2026-12-01T10:00:00+07:00"
    }
  ],
  "meta": { "page": 1, "per_page": 100, "total": 1234, "last_page": 13 },
  "links": { "next": "...?page=2", "prev": null }
}
```

Yang dilakukan FiberMap dengan data ini (`php artisan ticketing:sinkron`, terjadwal tiap 10 menit):
- Semua pelanggan disalin ke tabel `ticketing_customers`.
- Untuk pelanggan FiberMap dengan `customer_code` = `id`:
  - `name`, `phone`, `address` ditimpa;
  - `latitude`/`longitude` hanya mengisi titik yang kosong;
  - `network` **tidak** dipakai untuk mengubah FiberMap, hanya dibandingkan.
- Tarikan berikutnya memakai `updated_since` = waktu sinkron terakhir dikurangi 5 menit.
- Pelanggan yang hilang dari respons tidak dihapus di FiberMap.
- **Belum ada di API Ticketing:** status pelanggan (aktif/putus) dan pelanggan yang dihapus. Kalau nanti ditambahkan, FiberMap bisa memakainya untuk menandai port yang perlu dibebaskan (tetap lewat konfirmasi admin).

### 4.2 `GET /customers/{id}` — satu pelanggan · **sudah ada**

Respons berisi satu objek seperti di 4.1. Error berbentuk `{ "message": "..." }`: `401` token salah, `404` tidak ada, `422` filter salah, `429` terlalu banyak request.

### 4.3 `PUT /customers/{id}/location` — FiberMap mengirim lokasi · **belum ada (Tahap 2)**

Perlu dibuat di Ticketing, termasuk field `location_updated_at` di respons 4.1 untuk aturan konflik di bawah. Selama belum ada, lokasi FiberMap yang dipakai (lihat bagian 1).

Dipakai saat teknisi mengambil titik GPS pelanggan di FiberMap.

Body:
```json
{
  "lat": -7.0123456,
  "lng": 109.6543210,
  "measured_at": "2026-11-27T13:58:00+07:00",
  "source": "fibermap",
  "measured_by": "Teknisi Andi"
}
```

Aturan:
- `lat` wajib, antara -90 dan 90; `lng` wajib, antara -180 dan 180; `measured_at` wajib.
- **Yang terakhir diukur yang menang:** kalau `location_updated_at` di ticketing **lebih baru** dari `measured_at`, ticketing menolak dengan `409` dan mengembalikan lokasi miliknya:
  ```json
  { "message": "Lokasi di ticketing lebih baru.", "current": { "lat": -7.01, "lng": 109.65, "location_updated_at": "2026-11-27T14:00:00+07:00" } }
  ```
  FiberMap lalu memakai lokasi dari ticketing.
- Idempoten: mengirim data yang sama dua kali hasilnya sama.
- Respons `200`: objek pelanggan terbaru seperti di 4.2.

---

## 5. API yang disediakan FiberMap (dipakai Ticketing) · **sudah dibuat (Tahap 3)**

Base URL `https://odp.qcnetwork.net/api/v1`, token `FIBERMAP_API_TOKEN` (bagian 3), hanya `GET`.

FiberMap adalah acuan data jaringan; Ticketing memakai API ini untuk memperbarui salinan `network` miliknya. Error berbentuk `{ "message": "..." }`: `401` token salah/kosong, `404` tidak ditemukan, `422` parameter salah, `429` terlalu banyak request.

### 5.1 `GET /customers/{customer_code}/network` — data jaringan pelanggan

Dipakai di halaman tiket, supaya helpdesk dan teknisi langsung tahu jalur jaringan pelanggan.

Respons `200`:
```json
{
  "customer_code": "2013.0599",
  "lat": -7.0123456,
  "lng": 109.6543210,
  "ont_sn": "ZTEGC1234567",
  "package": "20 Mbps",
  "pop": { "code": "DRO", "name": "POP Doro" },
  "olt": { "code": "OLT-DRO-1", "pon": "1/3" },
  "odc": { "code": "MS-01", "splitter_ratio": "1:8", "port": 3 },
  "odp": {
    "code": "DRO-ODP-05",
    "lat": -7.0120000,
    "lng": 109.6540000,
    "splitter_ratio": "1:8",
    "port": 4,
    "used_ports": 6,
    "capacity": 8,
    "status": "aktif"
  },
  "drop_cable": { "code": "DC-0123", "cores": 2, "length_m": 145 },
  "updated_at": "2026-11-26T08:30:00+07:00"
}
```

- Field yang belum ada datanya bernilai `null`, misalnya `drop_cable` kalau kabel drop belum digambar, atau `olt` kalau ODC belum dihubungkan ke PON.
- `odc.port` = port ODC yang mengisi ODP ini (bisa `null`). `updated_at` = perubahan terakhir pelanggan, port atau ODP-nya.
- `map_url` dari usulan awal **belum ada**, karena peta FiberMap belum bisa dibuka langsung ke satu pelanggan.
- `404` kalau `customer_code` belum terdaftar atau belum dipasang di port ODP mana pun.
- Nama/telepon/alamat **tidak** dikirim, karena masternya ada di ticketing.

### 5.2 `GET /odps/{odp_code}/customers` — pelanggan dalam satu ODP

Dipakai saat ada gangguan di satu ODP, untuk melihat pelanggan mana saja yang terdampak. Semua port ODP dikirim, termasuk yang kosong.

Respons `200`:
```json
{
  "odp": { "code": "DRO-ODP-05", "status": "aktif", "capacity": 8 },
  "customers": [
    { "port": 1, "customer_code": "2013.0599", "port_status": "terpakai" },
    { "port": 2, "customer_code": null, "port_status": "kosong" }
  ]
}
```

### 5.3 `GET /coverage?lat=&lng=` — cek coverage untuk tiket pemasangan baru

Sama dengan halaman Cek Coverage di FiberMap. Jarak dihitung lewat jalan kalau server routing tersedia, dan garis lurus kalau tidak.

Respons `200`:
```json
{
  "status": "tercover",
  "radius": 250,
  "distance_mode": "jalan",
  "nearest": { "code": "DRO-ODP-05", "distance": 140, "free_ports": 2, "lat": -7.012, "lng": 109.654 },
  "available": [ { "code": "DRO-ODP-05", "distance": 140, "free_ports": 2, "lat": -7.012, "lng": 109.654 } ]
}
```

- `status`: `tercover`, `penuh`, atau `tidak_tercover`.
- `nearest`: ODP terdekat yang masih punya port kosong dalam radius. Kalau tidak ada, ODP penuh terdekat. Kalau itu juga tidak ada, ODP dengan port kosong terdekat di luar radius (maks. 3 km). `null` kalau tidak ada sama sekali.
- `available`: maksimal 5 ODP dengan port kosong dalam radius.

---

## 6. Alur sinkronisasi

1. **Sinkron awal (sekali, Tahap 1):** `php artisan ticketing:sinkron --penuh` mengambil semua pelanggan. Pelanggan FiberMap yang kodenya tidak cocok tampil di tab **Belum tertaut** halaman admin "Integrasi Ticketing" dan ditautkan manual oleh admin. Data FiberMap per 23-11-2026: 336 pelanggan, 205 berkode. Tidak ada yang dihapus otomatis.
2. **Sinkron berkala (Tahap 1):** setiap 10 menit lewat scheduler, `GET /customers?updated_since=<sinkron terakhir − 5 menit>`. Admin juga bisa menekan **Sinkron sekarang**.
3. **Pelanggan baru di lapangan (Tahap 1):** saat mengisi port ODP, teknisi memilih pelanggan dari daftar Ticketing. Kode, nama, WA dan alamat terisi dan terkunci, dan lokasi Ticketing mengisi titik kalau masih kosong.
4. **Lokasi dari lapangan (Tahap 2):** saat teknisi menyimpan titik pelanggan tertaut, FiberMap menandainya lalu scheduler memanggil `PUT .../location` dan mengulang kalau gagal. Server tidak memakai queue worker.
5. **Tiket (Tahap 3):** saat tiket dibuka, Ticketing memanggil `GET /customers/{id}/network` dan menampilkannya. Hasilnya boleh di-cache maksimal 5 menit.

## 7. Yang masih perlu dipastikan

1. ~~Apakah Ticketing punya tabel pelanggan~~: sudah ada (API 4.1).
2. **Status pelanggan** (aktif/putus) dan pelanggan yang dihapus belum dikirim API Ticketing.
3. **POP/area pelanggan baru:** diambil dari ODP tempat pelanggan dipasang (sudah begitu di FiberMap).
4. Apakah **5.2** dan **5.3** dibutuhkan di Tahap 3, atau cukup 5.1 dulu.

## 8. Catatan implementasi (untuk kedua repo)

- FiberMap: route di `routes/api.php` (prefix `/api/v1`), dijaga middleware `EnsureIntegrationToken` (token `FIBERMAP_API_TOKEN`) dan batas 60 request/menit.
- Semua endpoint di bawah prefix `/api/v1`. Perubahan yang tidak kompatibel masuk ke `/api/v2`, dan v1 tetap jalan sampai pihak lain sudah pindah.
- Setiap request dan respons integrasi dicatat di log (tanpa token) untuk menelusuri masalah.
- Masing-masing repo menulis feature test untuk endpoint yang disediakannya, sesuai contoh JSON di dokumen ini.
