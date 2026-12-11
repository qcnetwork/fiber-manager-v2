<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import type { BreadcrumbItem } from '@/types';
import { Head } from '@inertiajs/vue3';
import { Check, CircleAlert, CircleCheck, Copy } from '@lucide/vue';
import { computed, ref } from 'vue';

const props = defineProps<{
    baseUrl: string;
    tokenConfigured: boolean;
    coverageRadius: number;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Dokumentasi API', href: '/admin/api-docs' }];

const toc = [
    { id: 'token', title: 'Token' },
    { id: 'memanggil', title: 'Cara memanggil' },
    { id: 'endpoint', title: 'Data yang bisa diambil' },
    { id: 'network', title: 'Jaringan pelanggan' },
    { id: 'odp', title: 'Pelanggan per ODP' },
    { id: 'coverage', title: 'Cek coverage' },
    { id: 'contoh', title: 'Contoh di aplikasi' },
    { id: 'error', title: 'Kode error' },
];

// ---- Code samples
const samples = computed(() => ({
    headers: `Authorization: Bearer <token>
Accept: application/json`,
    curl: `curl -H "Authorization: Bearer <token>" -H "Accept: application/json" \\
  "${props.baseUrl}/customers/202501058/network"`,
    env: `FIBERMAP_API_URL=${props.baseUrl}
FIBERMAP_API_TOKEN=<token dari admin FiberMap>`,
    network: `{
  "customer_code": "202501058",
  "lat": -7.0519816,
  "lng": 109.7136385,
  "ont_sn": "ZTEGC1234567",
  "package": "20 Mbps",
  "pop": { "code": "DRO", "name": "POP Doro" },
  "olt": { "code": "OLT-DRO-1", "pon": "1/3" },
  "odc": { "code": "MS-01", "splitter_ratio": "1:8", "port": 3 },
  "odp": {
    "code": "DRO-ODP-05",
    "lat": -7.012,
    "lng": 109.654,
    "splitter_ratio": "1:8",
    "port": 4,
    "used_ports": 6,
    "capacity": 8,
    "status": "aktif"
  },
  "drop_cable": { "code": "DC-0123", "cores": 2, "length_m": 145 },
  "updated_at": "2026-12-03T08:30:00+00:00"
}`,
    odp: `{
  "odp": { "code": "DRO-ODP-05", "status": "aktif", "capacity": 8 },
  "customers": [
    { "port": 1, "customer_code": "202501058", "port_status": "terpakai" },
    { "port": 2, "customer_code": null, "port_status": "kosong" },
    { "port": 3, "customer_code": null, "port_status": "terpakai" }
  ]
}`,
    coverage: `{
  "status": "tercover",
  "radius": ${props.coverageRadius},
  "distance_mode": "jalan",
  "nearest": { "code": "DRO-ODP-05", "distance": 140, "free_ports": 2, "lat": -7.012, "lng": 109.654 },
  "available": [
    { "code": "DRO-ODP-05", "distance": 140, "free_ports": 2, "lat": -7.012, "lng": 109.654 }
  ]
}`,
    laravel: `use Illuminate\\Support\\Facades\\Http;

$fibermap = Http::baseUrl(env('FIBERMAP_API_URL'))
    ->withToken(env('FIBERMAP_API_TOKEN'))
    ->acceptJson()
    ->timeout(10);

// ID pelanggan selalu string; rawurlencode agar titik/garis miring aman.
$res = $fibermap->get('/customers/'.rawurlencode($customerId).'/network');
$jaringan = $res->successful() ? $res->json() : null; // 404 = belum terpasang di FiberMap

$terdampak = $fibermap->get('/odps/'.rawurlencode('DRO-ODP-05').'/customers')->json('customers');
$coverage  = $fibermap->get('/coverage', ['lat' => -7.0125, 'lng' => 109.6545])->json();`,
    php: `$ch = curl_init(getenv('FIBERMAP_API_URL') . '/customers/' . rawurlencode('202501058') . '/network');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 10,
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . getenv('FIBERMAP_API_TOKEN'), 'Accept: application/json'],
]);
$body = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$jaringan = $status === 200 ? json_decode($body, true) : null;`,
    error: `{ "message": "Token tidak ada atau tidak valid." }`,
}));

const copied = ref<string | null>(null);
async function copy(key: keyof typeof samples.value) {
    try {
        await navigator.clipboard.writeText(samples.value[key]);
        copied.value = key;
        setTimeout(() => copied.value === key && (copied.value = null), 1500);
    } catch {
        /* clipboard blocked: the text can still be selected */
    }
}
</script>

<template>
    <Head title="Dokumentasi API" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="mx-auto flex w-full max-w-6xl flex-1 gap-8 p-4">
            <!-- Table of contents -->
            <nav class="sticky top-4 hidden h-fit w-48 shrink-0 text-sm lg:block" aria-label="Daftar isi">
                <div class="mb-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase">Daftar isi</div>
                <ol class="flex flex-col gap-1">
                    <li v-for="(item, i) in toc" :key="item.id">
                        <a :href="`#${item.id}`" class="text-muted-foreground hover:text-foreground">{{ i + 1 }}. {{ item.title }}</a>
                    </li>
                </ol>
            </nav>

            <article class="api-doc min-w-0 flex-1">
                <h1 class="text-2xl font-bold">Dokumentasi API FiberMap</h1>
                <p class="mt-1 text-muted-foreground">
                    API untuk aplikasi lain (Ticketing) membaca data jaringan dari QC FiberMap: jalur jaringan pelanggan, pelanggan per ODP, dan cek
                    coverage.
                </p>

                <dl class="mt-4 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 rounded-lg border bg-card p-4 text-sm">
                    <dt class="text-muted-foreground">Base URL</dt>
                    <dd class="font-mono break-all">{{ baseUrl }}</dd>
                    <dt class="text-muted-foreground">Metode</dt>
                    <dd>GET, respons JSON (hanya-baca)</dd>
                    <dt class="text-muted-foreground">Batas</dt>
                    <dd>60 request per menit</dd>
                    <dt class="text-muted-foreground">Token di server ini</dt>
                    <dd>
                        <span v-if="tokenConfigured" class="inline-flex items-center gap-1 text-green-700 dark:text-green-400"
                            ><CircleCheck class="size-4" /> Sudah diatur, API terbuka</span
                        >
                        <span v-else class="inline-flex items-center gap-1 text-amber-700 dark:text-amber-400"
                            ><CircleAlert class="size-4" /> Belum diatur, semua request ditolak (401)</span
                        >
                    </dd>
                </dl>

                <p class="mt-3 rounded-md bg-muted/60 p-3 text-sm">
                    FiberMap adalah <b>acuan data jaringan</b> (POP, OLT, ODC, ODP, port, kabel drop, ONT SN). Nama, nomor WA dan alamat pelanggan
                    <b>tidak</b> dikirim, karena masternya ada di Ticketing. ID pelanggan di Ticketing sama dengan <code>customer_code</code> di
                    FiberMap.
                </p>

                <!-- 1. Token -->
                <h2 id="token">1. Token</h2>
                <p>Akses memakai satu token rahasia khusus untuk Ticketing. Token dibuat oleh admin server FiberMap:</p>
                <ol>
                    <li>Buat token acak: <code>php8.3 -r "echo bin2hex(random_bytes(32));"</code></li>
                    <li>
                        Isi di <code>.env</code> FiberMap: <code>FIBERMAP_API_TOKEN=&lt;token&gt;</code>, lalu
                        <code>php8.3 artisan config:cache</code>.
                    </li>
                    <li>Berikan token ke admin Ticketing lewat jalur aman, untuk disimpan di <code>.env</code> Ticketing.</li>
                </ol>
                <p class="note">
                    Token sama seperti password: jangan ditulis di chat, jangan di-commit ke Git, dan jangan dipakai di JavaScript yang berjalan di
                    browser. Panggil API dari backend. Untuk mengganti token, ubah nilainya di <code>.env</code> kedua aplikasi. Kalau token di
                    FiberMap dikosongkan, API tertutup.
                </p>

                <!-- 2. Calling -->
                <h2 id="memanggil">2. Cara memanggil</h2>
                <p>Setiap request membawa dua header:</p>
                <div class="code">
                    <button type="button" class="copy" @click="copy('headers')">
                        <component :is="copied === 'headers' ? Check : Copy" class="size-3.5" />
                    </button>
                    <pre>{{ samples.headers }}</pre>
                </div>
                <p>Contoh dengan curl:</p>
                <div class="code">
                    <button type="button" class="copy" @click="copy('curl')">
                        <component :is="copied === 'curl' ? Check : Copy" class="size-3.5" />
                    </button>
                    <pre>{{ samples.curl }}</pre>
                </div>
                <p>Dengan Postman: method GET, isi URL, tab Authorization → Bearer Token → tempel token, lalu Send.</p>

                <!-- 3. Endpoints -->
                <h2 id="endpoint">3. Data yang bisa diambil</h2>
                <table>
                    <thead>
                        <tr>
                            <th>Data</th>
                            <th>Endpoint</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>Jalur jaringan satu pelanggan</td>
                            <td><code>GET /customers/{id}/network</code></td>
                        </tr>
                        <tr>
                            <td>Semua port satu ODP dan pelanggannya</td>
                            <td><code>GET /odps/{kode}/customers</code></td>
                        </tr>
                        <tr>
                            <td>Cek coverage satu titik</td>
                            <td><code>GET /coverage?lat=&amp;lng=</code></td>
                        </tr>
                    </tbody>
                </table>

                <!-- 4. Network -->
                <h2 id="network">4. Jaringan pelanggan</h2>
                <h3><code>GET /customers/{id}/network</code></h3>
                <p>
                    Untuk halaman tiket: helpdesk dan teknisi langsung tahu pelanggan tersambung ke mana. <code>{id}</code> = ID pelanggan Ticketing
                    (= <code>customer_code</code> FiberMap), selalu string, misalnya <code>202501058</code> atau <code>2013.0599</code>. Encode dengan
                    <code>rawurlencode</code>.
                </p>
                <div class="code">
                    <button type="button" class="copy" @click="copy('network')">
                        <component :is="copied === 'network' ? Check : Copy" class="size-3.5" />
                    </button>
                    <pre>{{ samples.network }}</pre>
                </div>
                <table>
                    <thead>
                        <tr>
                            <th>Field</th>
                            <th>Isi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td><code>lat</code>, <code>lng</code></td>
                            <td>Titik rumah pelanggan di FiberMap (bisa <code>null</code>).</td>
                        </tr>
                        <tr>
                            <td><code>pop</code></td>
                            <td>POP/area pelanggan.</td>
                        </tr>
                        <tr>
                            <td><code>olt</code></td>
                            <td>OLT dan port PON (<code>slot/port</code>) yang mengisi ODC. <code>null</code> kalau ODC belum dihubungkan ke PON.</td>
                        </tr>
                        <tr>
                            <td><code>odc</code></td>
                            <td>ODC yang mengisi ODP; <code>port</code> = port ODC ke ODP ini (bisa <code>null</code>).</td>
                        </tr>
                        <tr>
                            <td><code>odp</code></td>
                            <td>
                                ODP pelanggan, <code>port</code> pelanggan di ODP, jumlah port terpakai, kapasitas, status (<code>aktif</code>,
                                <code>rencana</code>, …).
                            </td>
                        </tr>
                        <tr>
                            <td><code>drop_cable</code></td>
                            <td>Kabel drop ke rumah (panjang dalam meter). <code>null</code> kalau belum digambar.</td>
                        </tr>
                        <tr>
                            <td><code>updated_at</code></td>
                            <td>Perubahan terakhir pelanggan, port atau ODP-nya (UTC).</td>
                        </tr>
                    </tbody>
                </table>
                <p><b>404</b> kalau ID tidak ada di FiberMap, atau pelanggan belum dipasang di port ODP mana pun.</p>
                <p class="note">
                    Hasilnya boleh di-cache di Ticketing maksimal 5 menit. Jangan menarik semua pelanggan satu per satu secara berkala.
                </p>

                <!-- 5. ODP -->
                <h2 id="odp">5. Pelanggan per ODP</h2>
                <h3><code>GET /odps/{kode}/customers</code></h3>
                <p>
                    Saat ada gangguan di satu ODP, untuk melihat pelanggan mana saja yang terdampak. Semua port dikirim, termasuk yang kosong.
                    <code>customer_code</code> <code>null</code> pada port <code>terpakai</code> berarti port dipakai tapi pelanggannya belum dicatat.
                </p>
                <div class="code">
                    <button type="button" class="copy" @click="copy('odp')">
                        <component :is="copied === 'odp' ? Check : Copy" class="size-3.5" />
                    </button>
                    <pre>{{ samples.odp }}</pre>
                </div>
                <p>
                    <code>port_status</code>: <code>kosong</code>, <code>terpakai</code>, <code>booking</code>, <code>rusak</code>. <b>404</b> kalau
                    kode ODP tidak ada.
                </p>

                <!-- 6. Coverage -->
                <h2 id="coverage">6. Cek coverage</h2>
                <h3><code>GET /coverage?lat=-7.0125&amp;lng=109.6545</code></h3>
                <p>
                    Sama dengan halaman Cek Coverage di FiberMap, untuk tiket pemasangan baru (PSB). Radius sekarang <b>{{ coverageRadius }} m</b>.
                    Jarak dihitung lewat jalan kalau server routing tersedia (<code>distance_mode: "jalan"</code>), selain itu garis lurus
                    (<code>"lurus"</code>).
                </p>
                <div class="code">
                    <button type="button" class="copy" @click="copy('coverage')">
                        <component :is="copied === 'coverage' ? Check : Copy" class="size-3.5" />
                    </button>
                    <pre>{{ samples.coverage }}</pre>
                </div>
                <table>
                    <thead>
                        <tr>
                            <th>Field</th>
                            <th>Isi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td><code>status</code></td>
                            <td>
                                <code>tercover</code> (ada ODP aktif dengan port kosong dalam radius), <code>penuh</code> (ada ODP dalam radius tapi
                                penuh), <code>tidak_tercover</code>.
                            </td>
                        </tr>
                        <tr>
                            <td><code>nearest</code></td>
                            <td>
                                ODP terdekat yang masih punya port kosong dalam radius. Kalau tidak ada: ODP penuh terdekat. Kalau itu juga tidak ada:
                                ODP dengan port kosong terdekat di luar radius (maks. 3 km). <code>null</code> kalau tidak ada sama sekali.
                            </td>
                        </tr>
                        <tr>
                            <td><code>available</code></td>
                            <td>Maksimal 5 ODP dengan port kosong dalam radius, terdekat dulu. <code>distance</code> dalam meter.</td>
                        </tr>
                    </tbody>
                </table>

                <!-- 7. Examples -->
                <h2 id="contoh">7. Contoh di aplikasi</h2>
                <p>Simpan di konfigurasi aplikasi Ticketing:</p>
                <div class="code">
                    <button type="button" class="copy" @click="copy('env')">
                        <component :is="copied === 'env' ? Check : Copy" class="size-3.5" />
                    </button>
                    <pre>{{ samples.env }}</pre>
                </div>
                <h3>Laravel</h3>
                <div class="code">
                    <button type="button" class="copy" @click="copy('laravel')">
                        <component :is="copied === 'laravel' ? Check : Copy" class="size-3.5" />
                    </button>
                    <pre>{{ samples.laravel }}</pre>
                </div>
                <h3>PHP</h3>
                <div class="code">
                    <button type="button" class="copy" @click="copy('php')">
                        <component :is="copied === 'php' ? Check : Copy" class="size-3.5" />
                    </button>
                    <pre>{{ samples.php }}</pre>
                </div>

                <!-- 8. Errors -->
                <h2 id="error">8. Kode error</h2>
                <table>
                    <thead>
                        <tr>
                            <th>Kode</th>
                            <th>Arti</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>401</td>
                            <td>Token tidak ada, salah, atau API belum dibuka (token belum diatur di FiberMap)</td>
                        </tr>
                        <tr>
                            <td>404</td>
                            <td>Pelanggan / ODP tidak ditemukan, atau pelanggan belum terpasang di port</td>
                        </tr>
                        <tr>
                            <td>422</td>
                            <td>Parameter tidak valid (mis. <code>lat</code> bukan angka)</td>
                        </tr>
                        <tr>
                            <td>429</td>
                            <td>Terlalu banyak request (lebih dari 60 per menit), tunggu sebentar</td>
                        </tr>
                    </tbody>
                </table>
                <p>Error berbentuk:</p>
                <div class="code">
                    <button type="button" class="copy" @click="copy('error')">
                        <component :is="copied === 'error' ? Check : Copy" class="size-3.5" />
                    </button>
                    <pre>{{ samples.error }}</pre>
                </div>
            </article>
        </div>
    </AppLayout>
</template>

<style scoped>
.api-doc h2 {
    margin-top: 2.25rem;
    margin-bottom: 0.5rem;
    scroll-margin-top: 1rem;
    border-bottom: 1px solid var(--color-border);
    padding-bottom: 0.25rem;
    font-size: 1.25rem;
    font-weight: 600;
}
.api-doc h3 {
    margin-top: 1rem;
    margin-bottom: 0.5rem;
    font-weight: 600;
}
.api-doc p,
.api-doc ol {
    margin-top: 0.5rem;
    font-size: 0.875rem;
    line-height: 1.6;
}
.api-doc ol {
    list-style: decimal;
    padding-left: 1.25rem;
}
.api-doc :not(pre) > code {
    border-radius: 0.25rem;
    background: var(--color-muted);
    padding: 0.05rem 0.3rem;
    font-size: 0.8em;
}
.api-doc .note {
    border-left: 3px solid #f59e0b;
    background: color-mix(in srgb, #f59e0b 10%, transparent);
    padding: 0.5rem 0.75rem;
    border-radius: 0.25rem;
}
.api-doc table {
    margin-top: 0.5rem;
    width: 100%;
    border-collapse: collapse;
    font-size: 0.875rem;
}
.api-doc th,
.api-doc td {
    border: 1px solid var(--color-border);
    padding: 0.375rem 0.625rem;
    text-align: left;
    vertical-align: top;
}
.api-doc th {
    background: var(--color-muted);
    font-weight: 600;
}
.api-doc .code {
    position: relative;
    margin-top: 0.5rem;
}
.api-doc pre {
    overflow-x: auto;
    border-radius: 0.5rem;
    background: #0f172a;
    padding: 0.75rem 1rem;
    color: #e2e8f0;
    font-size: 0.8rem;
    line-height: 1.5;
}
.api-doc .copy {
    position: absolute;
    top: 0.4rem;
    right: 0.4rem;
    border-radius: 0.25rem;
    background: rgb(255 255 255 / 0.1);
    padding: 0.3rem;
    color: #e2e8f0;
}
.api-doc .copy:hover {
    background: rgb(255 255 255 / 0.2);
}
</style>
