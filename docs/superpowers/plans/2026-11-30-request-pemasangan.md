# Request Pemasangan Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Form PSB + riwayat ber-pagination di dalam FiberMap, mengirim ke API PSB QCNet lewat backend Laravel.

**Architecture:** Service `QcnetPsb` membungkus API QCNet (token di-cache, retry 401 sekali). Tabel lokal `install_requests` memisahkan riwayat per user FiberMap dan menyimpan `qcnet_id`; status disinkron dari `/psb/registrations` saat riwayat dibuka. Dua halaman Inertia (riwayat, form) + tombol dari Cek Coverage.

**Tech Stack:** Laravel 13, PHPUnit 12 (`Http::fake`), Inertia + Vue 3 TS, Tailwind, Leaflet (`NetworkMap.vue`).

**Spec:** `docs/superpowers/specs/2026-11-30-request-pemasangan-design.md`

## Global Constraints

- Kredensial dari env `QCNET_PSB_USER`, `QCNET_PSB_PASS`; base URL `QCNET_PSB_URL` default `https://qcnetwork.net/api`. Token/password tidak boleh muncul di respon Inertia, log, atau pesan error.
- Test tidak boleh menyentuh jaringan: setiap test QCNet memanggil `Http::preventStrayRequests()` + `Http::fake()`.
- Register **tidak pernah di-retry** kecuali sekali setelah `401` (token kedaluwarsa).
- `keterangan_teknisi` = `users.name` atau `users.name . ' — ' . note`. `note` maks 200 karakter.
- Paket: `<name> (<angka speed> Mbps) - Rp <harga titik ribuan>/bln`; custom: `Paket Custom (<mbps> Mbps) - Rp <harga>/bln`, mbps 1–10000, harga > 0. Disusun di server.
- Foto wajib: `jpg,jpeg,png,webp,heic,heif`, maks 10240 KB.
- Riwayat: `paginate(20)` + `withQueryString()`, urut `id` desc.
- Teks UI bahasa Indonesia, mengikuti gaya halaman yang ada.
- HTTP client QCNet pakai `->withOptions(['verify' => CaBundle::getSystemCaRootBundlePath()])` dan timeout (pola `GoogleMapsLink`).

## Review Focus

1. **QCNet down / kredensial kosong saat buka form atau riwayat** — halaman tetap terbuka: form menampilkan pesan dan tombol kirim nonaktif; riwayat tampil dari data lokal + peringatan. → test di Task 3 & 4.
2. **Nomor WA beda format** (`0812-3456 7890` vs `081234567890`) saat pencocokan hasil tidak pasti — tetap cocok. → test di Task 3.
3. **Paket hilang dari pricing** di antara buka form dan submit — ditolak 422 dengan pesan di field `package`, tidak terkirim. → test di Task 3.
4. **Sales mengakses riwayat orang lain lewat `?user_id=`** — filter diabaikan untuk non-admin. → test di Task 4.
5. **`lat`/`lng` di query string Cek Coverage tidak valid** (`?lat=abc`) — form terbuka dengan lokasi kosong, tanpa error. → test di Task 3 (`create`).

---

### Task 1: Service `QcnetPsb`

**Files:**
- Modify: `config/services.php`
- Modify: `.env.example` (tambah 3 baris `QCNET_PSB_*` kosong, kecuali URL)
- Create: `app/Services/QcnetPsb.php`
- Create: `app/Exceptions/QcnetPsbException.php`
- Test: `tests/Feature/QcnetPsbTest.php`

**Interfaces:**
- Produces:
  - `QcnetPsb::configured(): bool`
  - `QcnetPsb::pricing(): array` — list `['id'=>int,'name'=>string,'speed'=>string,'price'=>int,'category'=>string]`, cache 10 menit (key `qcnet_psb.pricing`).
  - `QcnetPsb::register(array $fields, UploadedFile $photo): array` — mengembalikan `data` dari respon (berisi `id`).
  - `QcnetPsb::registrations(): array` — list record mentah dari API.
  - `QcnetPsb::packageName(string $name, string $speed, int $price): string`, `QcnetPsb::customPackageName(int $mbps, int $price): string` (static).
  - `QcnetPsbException extends RuntimeException` dengan `public readonly bool $uncertain` (true = timeout/koneksi/5xx pada register) dan `public readonly ?int $status`. `getMessage()` = pesan aman untuk user (isi `error`/`msg` dari QCNet bila 4xx).
- Token disimpan di cache key `qcnet_psb.token` dengan TTL `expires_at - now - 300` detik.

- [ ] **Step 1: Write the failing tests** (`QcnetPsbTest`, `RefreshDatabase` tidak perlu; set config `services.qcnet_psb.*` di `setUp`)

```php
test_package_name_formats()
  QcnetPsb::packageName('Home Basic', '20 Mbps', 166500) === 'Home Basic (20 Mbps) - Rp 166.500/bln'
  QcnetPsb::customPackageName(50, 300000) === 'Paket Custom (50 Mbps) - Rp 300.000/bln'

test_token_is_cached_between_calls()
  fake login → {token:'t1', expires_at: now+86400}, registrations → [] ; call registrations() twice
  Http::assertSentCount(3)  // 1 login + 2 registrations
  each registrations request hasHeader('Authorization', 'Bearer t1')

test_401_triggers_one_relogin_then_retry()
  sequence registrations: 401 then 200 [] ; login twice (t1, t2)
  registrations() === [] ; second registrations request carries 'Bearer t2'

test_second_401_throws()
  registrations always 401 → expectException(QcnetPsbException), uncertain === false

test_register_5xx_is_uncertain()
  register → 500 {"error":"Gagal menyimpan"} → QcnetPsbException uncertain === true; register endpoint sent exactly once

test_register_400_message_is_passed_through()
  register → 400 {"msg":"Ukuran foto maksimal 10MB"} → getMessage() === 'Ukuran foto maksimal 10MB', uncertain === false

test_register_connection_error_is_uncertain()
  register fake throws ConnectionException → uncertain === true

test_register_sends_multipart_with_photo()
  Http::assertSent: url ends '/psb/register', isMultipart(), has field keterangan_teknisi, has file 'photo'

test_not_configured()
  empty user/pass → configured() === false ; registrations() throws QcnetPsbException without any request sent
```

- [ ] **Step 2: Run to verify fail** — `php artisan test --filter=QcnetPsbTest` → FAIL (class not found).

- [ ] **Step 3: Implement** `config/services.php` key `qcnet_psb` (`base_url`, `user`, `pass`) and `QcnetPsb`. Login `POST /psb/login` body JSON `{"username": ..., "password": ...}`, respon `{token, username, role, expires_at}`. Error message dibaca `json('error') ?? json('msg')`, fallback `'Server QCNet error (HTTP <status>)'`. Pesan login gagal tidak memuat kredensial.

- [ ] **Step 4: Run to verify pass** — `php artisan test --filter=QcnetPsbTest` → PASS.

- [ ] **Step 5: Commit** — `git commit -m "Service QcnetPsb untuk API PSB QCNet"`

---

### Task 2: Tabel & model `InstallRequest`

**Files:**
- Create: `database/migrations/2026_11_30_000001_create_install_requests_table.php`
- Create: `app/Models/InstallRequest.php`
- Create: `database/factories/InstallRequestFactory.php`
- Modify: `app/Models/User.php` (relasi `installRequests(): HasMany`)

**Interfaces:**
- Produces: model `InstallRequest` dengan kolom `id, user_id (nullable FK nullOnDelete), submitted_by_name string, qcnet_id unsignedBigInteger unique, name, phone_wa, address text, package_name, note nullable string(200), lat decimal(10,7), lng decimal(10,7), status string default 'Pending', status_note text nullable, status_updated_at string nullable, timestamps`; index `(user_id, id)`. `belongsTo user`. Scope `visibleTo(User $user)`: `isAdministrator()` lihat semua, lainnya `where user_id = $user->id`.
- Factory default menghasilkan data valid dengan `qcnet_id` unik.

- [ ] **Step 1:** Buat migrasi, model, factory, relasi.
- [ ] **Step 2:** `php artisan migrate` (DB Docker) → DONE; `php artisan test --filter=ExampleTest` → PASS (migrasi jalan di sqlite memory).
- [ ] **Step 3: Commit** — `git commit -m "Tabel install_requests"`

(Tanpa test sendiri: perilaku `visibleTo` diuji di Task 4.)

---

### Task 3: Form & kirim request (`create`, `store`)

**Files:**
- Create: `app/Http/Controllers/InstallRequestController.php`
- Create: `app/Http/Requests/StoreInstallRequest.php`
- Modify: `routes/web.php` (grup `['auth','verified']` yang terbuka untuk sales)
- Test: `tests/Feature/InstallRequestTest.php`

**Interfaces:**
- Consumes: `QcnetPsb` (Task 1), `InstallRequest` (Task 2).
- Produces routes: `install-requests.index` GET `/install-requests`, `install-requests.create` GET `/install-requests/create`, `install-requests.store` POST `/install-requests` (middleware `throttle:10,1`).
- `create` Inertia `InstallRequestForm` props: `packages: list{id,label,category}` (label = `packageName(...)`), `configured: bool`, `pricingError: ?string`, `initial: {lat: ?float, lng: ?float}` (dari query, valid hanya bila numerik & dalam rentang lat ±90 / lng ±180), `submitterName: string`.
- `store` input: `name` req max:100, `phone_wa` req regex `/^\+?[0-9\s\-]{8,20}$/`, `address` req max:500, `package` req (`'custom'` atau id pricing), `custom_mbps` required_if custom int 1–10000, `custom_price` required_if custom int min:1, `lat` req numeric between:-90,90, `lng` req numeric between:-180,180, `photo` req file mimes:jpg,jpeg,png,webp,heic,heif max:10240, `email` nullable email, `province|city|district|village` nullable max:100, `note` nullable max:200.
- Sukses: buat `InstallRequest` lalu redirect ke `install-requests.index` dengan flash `success` "Request #<qcnet_id> terkirim, status Pending".
- Gagal: redirect back `withErrors(['submit' => <pesan>])` + input lama (kecuali photo).

- [ ] **Step 1: Write failing tests** (`Http::preventStrayRequests()`; fake `*/psb/login`, `*/public/pricing` → `[{"id":1,"name":"Home 1","price":150000,"speed":"25 Mbps","category":"Home"}]`; `UploadedFile::fake()->image('rumah.jpg')`; user `Role::Sales` bernama `Budi`)

```php
test_sales_can_open_form_with_packages()
  get create → Inertia component 'InstallRequestForm', packages[0].label === 'Home 1 (25 Mbps) - Rp 150.000/bln'

test_form_reads_coordinates_from_query()
  ?lat=-6.2&lng=106.8 → initial == {lat:-6.2,lng:106.8} ; ?lat=abc&lng=1 → initial == {lat:null,lng:null}

test_form_shows_not_configured()
  empty credentials → configured === false, status 200

test_form_survives_pricing_outage()
  pricing → 503 → status 200, packages === [], pricingError not null

test_store_sends_and_saves()
  register → 200 {"data":{"id":42}} ; post valid (package=1, note='rumah pojok')
  assertRedirect(index); InstallRequest where qcnet_id=42, user_id=Budi, submitted_by_name='Budi', package_name='Home 1 (25 Mbps) - Rp 150.000/bln'
  Http::assertSent register: keterangan_teknisi === 'Budi — rumah pojok', package_name as above

test_keterangan_is_name_only_without_note()
  note empty → keterangan_teknisi === 'Budi'

test_custom_package()
  package=custom, custom_mbps=50, custom_price=300000 → sent package_name 'Paket Custom (50 Mbps) - Rp 300.000/bln'

test_unknown_package_rejected()
  package=99 → assertSessionHasErrors('package'), register not sent

test_validation_errors()
  missing photo/name/lat → assertSessionHasErrors(['photo','name','lat']), no register sent

test_uncertain_failure_links_existing_record()
  register → 500 ; registrations → [{"id":77,"name":"siti aminah ","phone_wa":"0812-3456-7890",...}]
  post name='Siti Aminah', phone_wa='081234567890' → redirect index, InstallRequest qcnet_id=77 exists

test_uncertain_failure_without_match_shows_warning()
  register → 500 ; registrations → [] → assertSessionHasErrors('submit') message contains 'tidak pasti'; no InstallRequest

test_uncertain_match_skips_ids_already_saved()
  existing InstallRequest qcnet_id=77 ; registrations returns only id 77 matching → treated as no match

test_client_error_shown_without_lookup()
  register → 400 {"error":"Foto harus berformat ..."} → errors('submit') === that text; registrations endpoint not called

test_double_submit_blocked()
  two identical posts in a row (first succeeds) → second assertSessionHasErrors('submit'), register sent once
```

- [ ] **Step 2: Run** `php artisan test --filter=InstallRequestTest` → FAIL.

- [ ] **Step 3: Implement** controller `create`/`store` + `StoreInstallRequest`. Paket biasa dicari di `pricing()` by id; tidak ketemu → `ValidationException` field `package`. Lock: `Cache::lock('install-request:'.$user->id.':'.digits(phone_wa), 60)->get()` gagal → error submit "Request yang sama baru saja dikirim, tunggu 1 menit". Lock **tidak** dilepas setelah sukses (justru mencegah kirim ulang). Pencocokan hasil tidak pasti: `array_slice(registrations(), 0, 20)` lalu cari `digits(phone_wa)` sama, `mb_strtolower(trim(name))` sama, `id` tidak ada di `install_requests`; exception saat lookup = dianggap tidak cocok. Pesan tidak cocok: "Status pengiriman tidak pasti. Cek ke helpdesk sebelum mengirim ulang supaya tidak dobel."

- [ ] **Step 4: Run** → PASS. Juga `php artisan test` (semua) → PASS.

- [ ] **Step 5: Commit** — `git commit -m "Kirim request pemasangan ke QCNet dari FiberMap"`

---

### Task 4: Riwayat ber-pagination (`index`)

**Files:**
- Modify: `app/Http/Controllers/InstallRequestController.php`
- Test: `tests/Feature/InstallRequestHistoryTest.php`

**Interfaces:**
- `index` Inertia `InstallRequests` props: `requests` (paginator 20, `through` → `id, qcnet_id, name, phone_wa, package_name, address, status, status_note, status_updated_at, submitted_by_name, created_at (ISO)`), `filters: {q?, user_id?}` (object), `users: list{id,name}` (hanya untuk admin, `[]` untuk lainnya), `showSubmitter: bool` (= `isAdministrator()`), `syncError: ?string`.
- Filter: `q` (max 100) cocok `name` atau `phone_wa` (`like`); `user_id` hanya dipakai bila `isAdministrator()`.
- Sinkron: bila halaman berisi baris, panggil `registrations()` sekali; untuk baris yang `qcnet_id` ditemukan, update `status`, `status_note`, `status_updated_at` bila berubah (simpan ke DB, lalu tampilkan nilai baru). Exception → `syncError` = "Status terbaru dari QCNet belum bisa diambil, menampilkan data terakhir." Halaman kosong → tidak memanggil API.

- [ ] **Step 1: Write failing tests**

```php
test_user_sees_only_own_requests()
  Budi 2 rows, Ani 1 row ; Budi index → requests.data count 2, showSubmitter false

test_admin_sees_all_with_submitter_filter()
  helpdesk index → total 3 ; ?user_id=<Ani> → total 1

test_non_admin_user_id_filter_ignored()
  Budi ?user_id=<Ani> → total 2 (own)

test_search_by_name_or_phone()
  ?q=0812 matches phone row ; ?q=siti matches name row

test_pagination_20_per_page_with_query_string()
  25 rows for Budi → page 1 count 20 ; ?page=2 count 5 ; latest first (page1 first id = max id)
  ?q=x&page=2 → next/prev links contain 'q=x'

test_status_synced_from_qcnet()
  row qcnet_id=42 Pending ; registrations → [{"id":42,"status":"Terpasang","status_note":"ok","status_updated_at":"2026-11-30 10:00:00"}]
  data[0].status === 'Terpasang' ; DB updated

test_sync_failure_keeps_local_data()
  registrations → 503 → status 200, syncError not null, data still shown

test_empty_page_does_not_call_qcnet()
  no rows → Http::assertNothingSent()
```

- [ ] **Step 2: Run** `php artisan test --filter=InstallRequestHistoryTest` → FAIL.
- [ ] **Step 3: Implement** `index` (pola `ActivityLogController::index`).
- [ ] **Step 4: Run** → PASS; `php artisan test` → PASS.
- [ ] **Step 5: Commit** — `git commit -m "Riwayat request pemasangan dengan pagination"`

---

### Task 5: Halaman Vue, menu, tombol dari Cek Coverage

**Files:**
- Create: `resources/js/pages/InstallRequests.vue`
- Create: `resources/js/pages/InstallRequestForm.vue`
- Modify: `resources/js/components/AppSidebar.vue:21-27` (menu internal `/install-requests`, hapus `external`, hapus komentar "Temporary")
- Modify: `resources/js/pages/Coverage.vue` (tombol di blok hasil, setelah list `result.available`, ~baris 521)

**Interfaces:**
- Consumes: props Task 3 & 4; `NetworkMap` (`pick` prop + `pickMove`/`click` emit), `resolveLocation`, `precisionWarning`, `currentPosition`, `compressImage`, `getJson`; route `map.features` untuk marker ODC/ODP di peta form (opsional, boleh tanpa marker).
- `InstallRequests.vue`: header + tombol "Request baru" (`route('install-requests.create')`); flash `success`; banner `syncError`; untuk admin: input cari `q` + select "Didaftarkan oleh" (`user_id`) yang memanggil `router.get(..., {preserveState: true})`; untuk non-admin: hanya input cari. Daftar: nama, WA, paket, status (badge), `status_note`, tanggal, "oleh <submitted_by_name>" bila `showSubmitter`. Navigasi halaman: salin pola `ActivityLogs.vue:133-146`. Empty state "Belum ada request."
- `InstallRequestForm.vue`: `useForm` Inertia (`forceFormData: true`). Field wajib di atas, opsional dalam bagian "Data tambahan" (dibuka/ditutup). Paket: `<select>` dikelompokkan per `category` + opsi "Paket Custom" → dua input angka. Lokasi: input tempel koordinat/link (pakai `resolveLocation` seperti `CustomerForm.vue:85-95`), tombol GPS, peta `NetworkMap` dengan `pick` yang bisa digeser; `initial` mengisi titik awal. Foto: `<input type="file" accept="image/*" capture="environment">`, `compressImage` sebelum dimasukkan ke form, preview kecil. "Catatan untuk teknisi" (`maxlength=200`) dengan pratinjau `Dikirim sebagai: <submitterName> — <note>`. Tombol "Periksa & kirim" membuka dialog ringkasan (nama, WA, alamat, paket final, koordinat, catatan) → "Kirim" memanggil `form.post`; tombol disabled saat `form.processing` atau `!configured`. Error `submit` tampil sebagai alert di atas tombol.
- `Coverage.vue`: tombol `Daftarkan pelanggan ini` (ikon `ClipboardPen`) tampil bila `result.available.length && point`, `Link` ke `route('install-requests.create', { lat: point.lat.toFixed(7), lng: point.lng.toFixed(7) })`.

- [ ] **Step 1:** Implement ketiga file + sidebar.
- [ ] **Step 2:** `npm run lint` dan `npx vue-tsc --noEmit` → tanpa error; `npm run build` → sukses.
- [ ] **Step 3: Manual check** (QCNet palsu — jangan kirim ke produksi): set `QCNET_PSB_URL` ke server tiruan lokal (mis. `php -S 127.0.0.1:9999 mock.php` di folder scratch, mengembalikan login/pricing/register/registrations statis), jalankan `composer run dev`, login sebagai `sales`. Cek: menu membuka halaman internal; form submit sukses masuk riwayat; Cek Coverage tercover → tombol membuka form dengan koordinat terisi; riwayat >20 baris (seed via tinker factory) menampilkan halaman 2; tampilan HP 375px tidak scroll horizontal. Kembalikan `.env` setelah selesai.
- [ ] **Step 4:** `php artisan test` → PASS.
- [ ] **Step 5: Commit** — `git commit -m "Halaman request pemasangan dan tombol dari Cek Coverage"`
