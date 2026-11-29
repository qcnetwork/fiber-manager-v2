# Request Pemasangan di dalam FiberMap

## Tujuan

Menu "Request Pemasangan" sekarang membuka `https://qcnetwork.net/daftar-adm` di luar aplikasi. Sales (dan role lain yang punya menu ini) harus bisa mendaftarkan PSB langsung dari FiberMap, lalu melihat riwayat request miliknya sendiri beserta status dari helpdesk.

QCNet hanya punya satu akun bersama untuk sales. Pemisahan per orang dilakukan di FiberMap.

## Goals

- Form PSB di dalam FiberMap yang mengirim ke `POST https://qcnetwork.net/api/psb/register`.
- Riwayat request per user FiberMap, dengan status terbaru dari QCNet.
- `keterangan_teknisi` terisi otomatis dengan `users.name` user FiberMap yang login, ditambah catatan opsional dari form: `Budi` atau `Budi — rumah pojok cat hijau` (muncul di Telegram helpdesk sebagai `Didaftarkan oleh: <akun> (<isi>)`). Nama selalu di depan dan tidak bisa diedit user.

## Non-goals

- Mengubah atau menghapus request (API tidak mendukung; status hanya diubah helpdesk).
- Menampilkan request lama yang dikirim sebelum fitur ini ada.
- Mengubah backend QCNet (`qcnet-website`).

## Anti-goals

- Kredensial atau token QCNet sampai ke browser, log, atau respon.
- Test otomatis atau dev lokal yang mengirim pendaftaran asli ke QCNet produksi.
- Login berulang sampai akun kena rate limit (10 per 15 menit per IP).

## Constraints (dari API, sudah dicek di `backend-go`)

- Login `POST /psb/login` (JSON) memberi JWT 24 jam + `expires_at` (Unix detik).
- Register `multipart/form-data`. Wajib: `name`, `phone_wa`, `address`, `package_name`, `lat`, `lng`, `photo` (jpg/jpeg/png/webp/heic/heif, maks 10 MB). Opsional: `email`, `province`, `city`, `district`, `village`, `keterangan_teknisi`. Respon `200` berisi `data.id`.
- `GET /psb/registrations` mengembalikan semua request milik akun QCNet (`registered_by`), urut `id desc`, tanpa limit, semua kolom termasuk `status`, `status_note`, `status_updated_at`.
- Error berbentuk `{"error": ...}` atau `{"msg": ...}`. `401` di luar login: login ulang sekali lalu ulangi. `500` register: jangan retry otomatis.
- `package_name` format: `<name> (<angka speed> Mbps) - Rp <harga titik ribuan>/bln`, dari `GET /public/pricing` (`speed` berupa teks `"25 Mbps"`).
- Setiap register membuat data asli + notifikasi Telegram; tidak bisa dibatalkan.

## Approaches

| | Cara | Trade-off |
|---|---|---|
| **A (dipilih)** | FiberMap simpan tabel `install_requests` (user_id + `qcnet_id`), status diambil dari `/psb/registrations` dicocokkan lewat `qcnet_id` | Tambah 1 tabel. Pemisahan pasti per akun FiberMap; riwayat tetap tampil saat API down |
| B | Tanpa tabel, filter `/psb/registrations` berdasarkan `keterangan_teknisi` == nama user | Rapuh: nama kembar/ganti nama mencampur data; API down = riwayat kosong |

User memilih A.

## Desain

**Backend**

- `config/services.php`: `qcnet_psb` = `base_url` (`QCNET_PSB_URL`, default `https://qcnetwork.net/api`), `user` (`QCNET_PSB_USER`), `pass` (`QCNET_PSB_PASS`).
- `app/Services/QcnetPsb.php`: login + cache token di Laravel cache sampai `expires_at` (dikurangi margin); `register()`, `registrations()`, `pricing()` (cache beberapa menit); retry sekali saat `401`. Pesan error QCNet dibaca dari `error` atau `msg`.
- Migrasi `install_requests`: `user_id` (nullable, `nullOnDelete` — riwayat tetap ada bila akun dihapus), `submitted_by_name` (salinan nama pengirim saat submit), `qcnet_id` (unik), `note`, `name`, `phone_wa`, `address`, `package_name`, `lat`, `lng`, `status` (default `Pending`), `status_note`, `status_updated_at`, timestamps. Foto tidak disimpan lokal.
- `InstallRequestController`: `index` (riwayat), `create` (form + paket), `store` (validasi, kirim ke QCNet, simpan baris lokal hanya bila sukses).
- **Hasil tidak pasti** (timeout, koneksi putus, 5xx): jangan retry register. Ambil `/psb/registrations`, cari di 20 data terbaru yang `phone_wa`-nya sama (dinormalisasi: hanya digit), `name` sama (tanpa beda huruf besar/kecil & spasi tepi), dan `id`-nya belum ada di tabel lokal. (Tidak memakai `created_at`: QCNet menyimpannya sebagai `Y-m-d H:i:s` tanpa zona waktu.) Ketemu = simpan baris lokal dan tampilkan sukses. Tidak ketemu (atau pengecekan juga gagal) = error "Status pengiriman tidak pasti, cek ke helpdesk sebelum kirim ulang". Error 4xx (validasi QCNet) langsung ditampilkan tanpa pengecekan.
- Double-submit: tombol dinonaktifkan selama kirim; server menolak submit kedua dari user yang sama dengan `phone_wa` sama dalam 60 detik (cache lock).
- Status disinkron saat halaman riwayat dibuka: ambil `/psb/registrations`, update kolom status baris lokal yang `qcnet_id`-nya cocok. Gagal ambil = tampilkan data lokal + peringatan.
- Akses: semua role yang sekarang punya menu. Riwayat: user melihat miliknya sendiri; super_admin & helpdesk melihat semua dengan kolom "Didaftarkan oleh".
- Kredensial kosong: halaman menampilkan "belum dikonfigurasi", tombol kirim nonaktif.

**Frontend**

- `AppSidebar.vue`: menu jadi internal `/install-requests`.
- Halaman riwayat: daftar request (nama, paket, status + catatan helpdesk, tanggal) + tombol "Request baru".
- Halaman form: field wajib + opsional + "Catatan untuk teknisi" (opsional, maks 200 karakter); paket dropdown dari pricing; lokasi lewat klik peta, GPS, atau tempel link Google Maps (pakai ulang `resolveLocation`/`currentPosition` dan `GoogleMapsLink`); foto dikecilkan dengan `compressImage`; dialog ringkasan konfirmasi sebelum kirim.

**Testing**

- Feature test dengan `Http::fake()`: sukses, `401` lalu login ulang, `500` + data ditemukan saat pengecekan (tertaut), `500` + tidak ditemukan (error tidak pasti), validasi, format `keterangan_teknisi`, user hanya melihat miliknya, format paket custom + tolak paket di luar pricing, pagination (halaman 2 berisi data yang benar, filter terbawa).
- Dev lokal tanpa kredensial produksi; uji kirim asli hanya atas izin user.

**Wajib di tahap ini (diminta user)**

- **Paket custom:** dropdown paket punya opsi "Paket Custom". Bila dipilih, muncul input kecepatan (Mbps, bilangan bulat 1–10000) dan harga per bulan (Rp, bilangan bulat > 0). Server menyusun `package_name` = `Paket Custom (<mbps> Mbps) - Rp <harga titik ribuan>/bln`. Paket biasa disusun server dari data pricing (bukan teks dari browser), divalidasi terhadap daftar pricing.
- **Tombol "Daftarkan pelanggan ini" di Cek Coverage:** muncul di hasil cek bila ada ODP dengan port tersedia (`result.available` tidak kosong). Membuka form request dengan `lat`/`lng` terisi dari titik yang dicek (query string), lokasi tetap bisa diubah di form.
- **Pagination riwayat:** server-side `paginate(20)` (pola yang sama dengan `ActivityLogController`), urut terbaru, dengan navigasi halaman. Sinkron status hanya memperbarui baris di halaman yang sedang dibuka (satu panggilan `/psb/registrations` per buka halaman). Helpdesk/super_admin: filter "Didaftarkan oleh" dan pencarian nama/WA pelanggan ikut terbawa saat pindah halaman.

## Keputusan saya (bisa dikoreksi)

- Tombol coverage tidak muncul bila semua ODP terdekat penuh atau di luar jangkauan.
- Akun FiberMap dihapus: riwayat tetap ada, "Didaftarkan oleh" pakai `submitted_by_name`.
- Pencocokan hasil tidak pasti: 20 data terbaru; lock double-submit 60 detik.

## Sisa untuk builder

Nama route, layout komponen form, teks UI, margin cache token.
