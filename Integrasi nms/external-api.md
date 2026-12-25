# External API dan Webhook Status ONU (untuk Fiber Manager)

Dokumen ini cukup untuk integrasi tanpa bertanya ke tim Provolt. Semua isi sudah dicocokkan dengan kode backend.

Base URL (ganti sesuai deployment):

```text
https://<host-provolt>/api/ext/v1
```

Untuk development lokal: `http://localhost:3500/api/ext/v1`.

## 1. Ringkasan dan alur yang disarankan

External API bersifat read-only, ditambah satu aksi: refresh status 1 ONU. Tidak ada provisioning, reboot, atau ubah konfigurasi dari luar.

Alur yang disarankan:

1. **Sinkron awal.** Ambil semua ONU dengan `GET /onus` (paginasi), atau cari per pelanggan dengan `GET /onus/lookup?sn=...` / `?pppoe=...`.
2. **Simpan kunci ONU:** `olt_id` + `pon_port` + `onu_id`. Nilai ini stabil dan dipakai di semua endpoint.
3. **Ikuti webhook** `onu.status_changed` untuk perubahan status (bagian 6).
4. **Refresh saat detail dibuka.** Panggil `POST /olts/{olt_id}/onus/{pon_port}/{onu_id}/refresh` saat halaman detail pelanggan dibuka, supaya status dan redaman segar.

Format kunci di seluruh respons dan webhook:

- `pon_port` = `"1/2/13"` (tanpa prefix `gpon-olt_`)
- `onu_id` = integer
- `pon_type` = `"gpon"`
- Di path URL dan query `pon_port`, tanda `/` ditulis `-`: `1-2-13`

## 2. Mendapatkan API key

Admin Provolt membuat key lewat menu **Integration → API Eksternal**:

1. Buat key: isi nama dan (opsional) Webhook URL (`http://` atau `https://`, maks 500 karakter).
2. Provolt menampilkan **sekali** `api_key` (format `qcnet_...`) dan `webhook_secret` (format `whsec_...`). Salin saat itu juga. Keduanya tidak bisa dilihat lagi.
3. Aksi lain: ubah nama/Webhook URL, **rotate secret** (secret baru ditampilkan sekali), **revoke** (key langsung ditolak dengan `revoked_api_key`), dan **Test webhook** (mengirim `ping`).

Kirim key hanya lewat header `X-API-Key`:

```bash
curl -H "X-API-Key: qcnet_xxxxxxxx..." https://<host-provolt>/api/ext/v1/olts
```

Key di query string **ditolak** dengan `401 invalid_api_key`. Jangan simpan key di log atau repositori.

## 3. Endpoint

Semua respons JSON. Data ONU diambil dari cache Provolt (diperbarui poller global), kecuali `refresh` yang membaca langsung dari OLT.

### 3.1 `GET /olts`

```bash
curl -H "X-API-Key: $KEY" https://<host-provolt>/api/ext/v1/olts
```

```json
{
  "data": [
    { "id": 1, "name": "olt-kdw", "model": "C320", "online": true, "onu_count": 3248, "watcher": "active" }
  ]
}
```

- `online`: ada cache ONU untuk OLT ini.
- `onu_count`: jumlah ONU di cache.
- `watcher`: `active`, `degraded`, atau `unsupported`.
  - `active`: poller status berjalan normal.
  - `degraded`: OLT didukung, tetapi tidak ada putaran poll yang diterima dalam 3× interval poll (default 3 menit), misalnya OLT tidak terjangkau lewat SNMP. Webhook bisa tertunda atau hilang sampai pulih; sinkron ulang lewat `GET /onus`.
  - `unsupported`: tidak ada webhook status (tidak punya OID status SNMP yang didukung). Pakai `refresh` atau `GET /onus` untuk OLT tersebut.
- Tidak ada IP atau kredensial OLT.

### 3.2 `GET /onus`

Query (semua opsional):

| Param | Arti |
|---|---|
| `olt_id` | filter OLT (integer) |
| `pon_port` | filter port, bentuk `1-2-13` |
| `status` | filter label status, tidak peka huruf besar/kecil (mis. `los`, `online`) |
| `sn` | filter serial number (spasi diabaikan, tidak peka huruf besar/kecil) |
| `page` | default 1 (nilai < 1 menjadi 1) |
| `limit` | default 100, rentang 1–500 (di luar rentang menjadi 100) |

```bash
curl -H "X-API-Key: $KEY" "https://<host-provolt>/api/ext/v1/onus?olt_id=1&status=los&limit=50"
```

```json
{
  "data": [
    {
      "olt_id": 1, "olt_name": "olt-kdw", "pon_type": "gpon",
      "pon_port": "1/2/13", "onu_id": 7,
      "serial_number": "ZTEGC0FFEE01", "pppoe_username": "",
      "name": "Pelanggan A",
      "status": "LOS", "status_code": 2,
      "rx_power": -23.4, "tx_power": 2.1,
      "updated_at": "2026-12-05T09:01:02Z"
    }
  ],
  "total": 1, "limit": 50, "page": 1
}
```

- `pppoe_username` di daftar ini selalu `""` (hanya diisi di lookup, detail, dan refresh).
- `updated_at`: waktu poll global terakhir (RFC3339 UTC), bukan waktu perubahan ONU. Bisa `""` sebelum poll pertama selesai.
- `olt_id` bukan angka atau `pon_port` tidak valid → `400 bad_request`.

### 3.3 `GET /onus/lookup`

Parameter: `sn` dan/atau `pppoe`. Minimal salah satu. **`sn` dicoba dulu**, baru `pppoe`. Pencocokan persis, tidak peka huruf besar/kecil.

```bash
curl -H "X-API-Key: $KEY" "https://<host-provolt>/api/ext/v1/onus/lookup?pppoe=pelanggan_a@qc.net"
```

```json
{
  "matched_by": "pppoe",
  "data": {
    "olt_id": 1, "olt_name": "olt-kdw", "pon_type": "gpon",
    "pon_port": "1/2/13", "onu_id": 7,
    "serial_number": "ZTEGC0FFEE01", "pppoe_username": "pelanggan_a@qc.net",
    "name": "Pelanggan A", "status": "Online", "status_code": 4,
    "rx_power": -23.4, "tx_power": 2.1, "updated_at": "2026-12-05T09:01:02Z"
  }
}
```

- `matched_by`: `"sn"` atau `"pppoe"`.
- Tidak ketemu → `404 not_found`. Kedua parameter kosong → `400 bad_request`.
- **Lookup PPPoE bergantung pada sinkronisasi.** Kolom PPPoE Provolt diisi dari running-config OLT. Sebelum diisi, lookup `pppoe` hampir selalu `404`. Admin menjalankan sinkronisasi per OLT lewat `POST /api/setup/olts/:id/sync-pppoe` (endpoint admin dengan JWT; backup config OLT lalu isi `pppoe_username`; balasan `202` + `job_id`). Lookup lewat `sn` tidak membutuhkan ini.

### 3.4 `GET /olts/{olt_id}/onus/{pon_port}/{onu_id}`

```bash
curl -H "X-API-Key: $KEY" https://<host-provolt>/api/ext/v1/olts/1/onus/1-2-13/7
```

```json
{
  "data": {
    "olt_id": 1, "olt_name": "olt-kdw", "pon_type": "gpon",
    "pon_port": "1/2/13", "onu_id": 7,
    "serial_number": "ZTEGC0FFEE01", "pppoe_username": "pelanggan_a@qc.net",
    "name": "Pelanggan A", "status": "Online", "status_code": 4,
    "rx_power": -23.4, "tx_power": 2.1, "updated_at": "2026-12-05T09:01:02Z",
    "olt_rx_power": -22.8, "onu_rx_power": -23.4,
    "last_online": "", "last_offline": "", "offline_reason": "", "uptime": "",
    "onu_type": "ZTE-F660"
  }
}
```

Field tambahan dibanding daftar: `olt_rx_power`, `onu_rx_power`, `last_online`, `last_offline`, `offline_reason`, `uptime`, `onu_type`. Endpoint ini hanya membaca cache, tanpa akses langsung ke OLT. `last_online`, `last_offline`, `offline_reason`, `uptime` terisi bila detail ONU baru saja dibuka di Provolt (cache detail berumur pendek), selain itu string kosong.

`olt_id`, `pon_port`, atau `onu_id` tidak valid → `400 bad_request`. OLT atau ONU tidak ada → `404 not_found`.

### 3.5 `POST /olts/{olt_id}/onus/{pon_port}/{onu_id}/refresh`

Membaca status satu ONU langsung dari OLT lewat SNMP GET. Ada limiter khusus (bagian 5).

```bash
curl -X POST -H "X-API-Key: $KEY" https://<host-provolt>/api/ext/v1/olts/1/onus/1-2-13/7/refresh
```

```json
{
  "olt_id": 1, "olt_name": "olt-kdw", "pon_type": "gpon",
  "pon_port": "1/2/13", "onu_id": 7,
  "serial_number": "ZTEGC0FFEE01", "pppoe_username": "pelanggan_a@qc.net",
  "name": "Pelanggan A", "status": "Online", "status_code": 4,
  "rx_power": -23.4, "tx_power": 2.1, "updated_at": "2026-12-05T09:01:02Z",
  "cached": false, "stale": false
}
```

Respons datar (tanpa pembungkus `data`). Field tambahan:

- `cached: true`: hasil sukses dipakai ulang dalam **10 detik** terakhir, tidak ada pembacaan baru.
- `stale: true` + `"error": "olt_unreachable"`: OLT tidak menjawab atau timeout. Tetap `200` dengan data cache terakhir. Kegagalan di-cache 3 detik. Jangan anggap `status` valid saat `stale: true`.
- `error` hanya muncul saat gagal.
- Jika status berubah, event webhook dikirim seperti biasa (`"source": "refresh"`).
- ONU tidak dikenal → `404 not_found`.

## 4. Kode status ONU

| `status_code` | `status` |
|---|---|
| 1 | Logging |
| 2 | LOS |
| 3 | Sync |
| 4 | Online |
| 5 | Dying Gasp |
| 6 | Auth Failed |
| 7 | Offline |
| 0 atau kode lain | Unknown |

Catatan: data dari fallback Telnet bisa menampilkan `status: "Offline"` dengan `status_code: 2` (LOS), karena Telnet tidak membedakan keduanya. Untuk logika otomatis, pakai `status_code`.

`1 Logging` dan `3 Sync` adalah status **transisi**. Keduanya bisa muncul di `GET /onus`, tetapi tidak memicu webhook dan tidak mengubah "status terakhir yang dilaporkan". ONU yang reboot Online → LOS → Logging → Online hanya menghasilkan event Online→LOS dan LOS→Online.

## 5. Error dan rate limit

Semua error memakai bentuk yang sama:

```json
{ "error": { "code": "invalid_api_key", "message": "Missing or invalid API key" } }
```

| HTTP | `code` | Arti |
|---|---|---|
| 401 | `invalid_api_key` | header hilang, salah, atau key di query string |
| 401 | `revoked_api_key` | key sudah dicabut |
| 400 | `bad_request` | parameter tidak valid |
| 404 | `not_found` | OLT/ONU tidak ada, atau path tidak dikenal di bawah `/api/ext/v1` |
| 429 | `rate_limited` | melewati batas, header `Retry-After: 60` |
| 500 | `internal_error` | kegagalan internal (mis. database tidak bisa diakses saat memeriksa API key); aman untuk dicoba ulang |

`olt_unreachable` bukan error HTTP. Kode ini hanya muncul di field `error` pada respons refresh.

Rate limit per API key, jendela 1 menit:

- Semua endpoint: **120/menit** (env `EXT_API_RATE_PER_MIN`)
- `refresh`: **20/menit** sebagai batas tambahan (env `EXT_API_REFRESH_PER_MIN`)

Panggilan `refresh` dihitung ke **kedua** batas: batas umum 120/menit dan batas refresh 20/menit. Endpoint lain hanya dihitung ke batas umum.

Saat `429`, tunggu sesuai `Retry-After`.

## 6. Webhook

Isi Webhook URL pada key. Provolt mengirim **satu `POST` per putaran per API key**, berisi array event. Maksimal 500 event per request. Jika lebih, dipecah menjadi beberapa request.

Body (contoh):

```json
{
  "id": "evt_5f0c0c52-3b5e-4d5e-9d7e-1f0a8d0f2a11",
  "type": "onu.status_changed",
  "created_at": "2026-12-05T09:01:02Z",
  "events": [
    {
      "olt_id": 1, "olt_name": "olt-kdw",
      "pon_type": "gpon", "pon_port": "1/2/13", "onu_id": 7,
      "serial_number": "ZTEGC0FFEE01", "pppoe_username": "pelanggan_a@qc.net", "name": "Pelanggan A",
      "from": {"status": "Online", "status_code": 4},
      "to":   {"status": "LOS",    "status_code": 2},
      "rx_power": -23.4,
      "detected_at": "2026-12-05T09:01:01Z",
      "source": "watcher"
    }
  ]
}
```

- `source`: `watcher` (poller status Provolt) atau `refresh` (endpoint refresh).
- `rx_power` berasal dari cache terakhir, bisa basi saat LOS.
- `pppoe_username` bisa `""` bila belum disinkronkan.

Header:

| Header | Isi |
|---|---|
| `Content-Type` | `application/json` |
| `X-Provolt-Event` | `onu.status_changed` atau `ping` |
| `X-Provolt-Delivery` | sama dengan `id` di body |
| `X-Provolt-Timestamp` | unix detik |
| `X-Provolt-Signature` | `sha256=<hex>`, HMAC-SHA256(`webhook_secret`, `timestamp + "." + body`) |

Timestamp dan signature dibuat ulang di setiap percobaan. `id` tetap sama.

### Verifikasi signature

Verifikasi terhadap **body mentah** (byte persis seperti diterima), jangan parse lalu serialisasi ulang. Tolak jika selisih timestamp dengan waktu sekarang lebih dari 5 menit.

Vektor tes (sama dengan `TestSignWebhookMatchesDocVector`): secret `whsec_test`, timestamp `1733389262`, body `{"id":"evt_1"}` menghasilkan

```text
sha256=afb0b7e5925a93b2d22ea48c9bc20c0af6cebb5ed1299f7776b4cdce3cffefeb
```

Node.js (Express, raw body):

```js
const crypto = require('crypto');
const express = require('express');
const app = express();
const SECRET = process.env.PROVOLT_WEBHOOK_SECRET; // whsec_...

// Vektor tes: sign('whsec_test', '1733389262', Buffer.from('{"id":"evt_1"}'))
// = sha256=afb0b7e5925a93b2d22ea48c9bc20c0af6cebb5ed1299f7776b4cdce3cffefeb
function sign(secret, ts, body) {
  return 'sha256=' + crypto.createHmac('sha256', secret).update(`${ts}.`).update(body).digest('hex');
}

app.post('/provolt-webhook', express.raw({ type: 'application/json' }), (req, res) => {
  const ts = req.get('X-Provolt-Timestamp') || '';
  const sig = req.get('X-Provolt-Signature') || '';
  if (!/^\d+$/.test(ts) || Math.abs(Date.now() / 1000 - Number(ts)) > 300) return res.sendStatus(401);
  const want = Buffer.from(sign(SECRET, ts, req.body)); // req.body = Buffer (raw)
  const got = Buffer.from(sig);
  if (want.length !== got.length || !crypto.timingSafeEqual(want, got)) return res.sendStatus(401);

  const payload = JSON.parse(req.body.toString('utf8'));
  // idempoten: abaikan jika payload.id sudah pernah diproses
  res.sendStatus(200);
});
app.listen(9999);
```

Go:

```go
package main

import (
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"io"
	"math"
	"net/http"
	"os"
	"strconv"
	"time"
)

// Vektor tes: sign("whsec_test", "1733389262", []byte(`{"id":"evt_1"}`))
// = sha256=afb0b7e5925a93b2d22ea48c9bc20c0af6cebb5ed1299f7776b4cdce3cffefeb
func sign(secret, ts string, body []byte) string {
	m := hmac.New(sha256.New, []byte(secret))
	m.Write([]byte(ts + "."))
	m.Write(body)
	return "sha256=" + hex.EncodeToString(m.Sum(nil))
}

func handler(w http.ResponseWriter, r *http.Request) {
	body, err := io.ReadAll(io.LimitReader(r.Body, 5<<20))
	if err != nil {
		http.Error(w, "read", http.StatusBadRequest)
		return
	}
	ts := r.Header.Get("X-Provolt-Timestamp")
	n, err := strconv.ParseInt(ts, 10, 64)
	if err != nil || math.Abs(float64(time.Now().Unix()-n)) > 300 {
		http.Error(w, "stale", http.StatusUnauthorized)
		return
	}
	want := sign(os.Getenv("PROVOLT_WEBHOOK_SECRET"), ts, body)
	if !hmac.Equal([]byte(want), []byte(r.Header.Get("X-Provolt-Signature"))) {
		http.Error(w, "bad signature", http.StatusUnauthorized)
		return
	}
	// idempoten: abaikan jika "id" sudah pernah diproses
	w.WriteHeader(http.StatusOK)
}

func main() {
	http.HandleFunc("/provolt-webhook", handler)
	http.ListenAndServe(":9999", nil)
}
```

### Pengiriman, retry, idempotensi

- Timeout 5 detik per percobaan. Sukses = HTTP 2xx. Redirect 3xx tidak diikuti dan dihitung gagal, jadi daftarkan URL final. Balas cepat, proses di belakang.
- Gagal → retry setelah 10 detik, 60 detik, 5 menit (total 4 percobaan). Setelah itu batch dibuang dan hasilnya dicatat sebagai status pengiriman terakhir pada key.
- Antrean di memori, 1 worker per key (urutan terjaga), maksimal 1000 batch. Yang tertua dibuang bila penuh.
- Retry bisa membuat event terkirim lebih dari sekali. Penerima **wajib idempoten** berdasarkan `id`.

### Ping

Tombol **Test webhook** di Provolt mengirim `type: "ping"` dengan format yang sama, `events` berupa array kosong, header `X-Provolt-Event: ping`, tanpa retry. Gunakan untuk memeriksa verifier Anda:

```json
{ "id": "evt_...", "type": "ping", "created_at": "2026-12-05T09:01:02Z", "events": [] }
```

### Aturan deteksi

- Poller status berjalan tiap `EXT_STATUS_POLL_SECONDS` (default 60, minimum 30).
- Putaran pertama setelah Provolt start hanya menjadi baseline, **tanpa event**.
- Event hanya untuk perubahan antar status stabil (bukan `1 Logging` / `3 Sync`).
- ONU baru atau hilang dari tabel tidak dikirim sebagai event.
- Walk SNMP yang kosong atau terlalu pendek (turun lebih dari `REFRESH_SUSPICIOUS_DROP_PERCENT`, default 25%) ditolak tanpa event, sehingga timeout parsial tidak memicu badai "semua offline".

## 7. Batasan

- Latensi deteksi sekitar 60–90 detik.
- ONU yang LOS kurang dari satu putaran tidak terdeteksi.
- Antrean webhook di memori: event yang belum terkirim hilang bila Provolt restart. Sinkron ulang lewat `GET /onus`.
- OLT dengan `watcher: "unsupported"` tidak mengirim webhook; OLT `degraded` tidak mengirim webhook selama poll gagal.
- Lookup PPPoE membutuhkan sinkronisasi PPPoE (bagian 3.3).
- Penerima webhook harus dapat dijangkau dari server Provolt.

Spesifikasi mesin-terbaca: [openapi-external.yaml](openapi-external.yaml) (OpenAPI 3.1).
