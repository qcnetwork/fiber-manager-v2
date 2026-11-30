<?php

namespace App\Http\Controllers;

use App\Exceptions\QcnetPsbException;
use App\Http\Requests\StoreInstallRequest;
use App\Models\InstallRequest;
use App\Models\User;
use App\Services\QcnetPsb;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class InstallRequestController extends Controller
{
    public function index(Request $request, QcnetPsb $psb): Response
    {
        $user = $request->user();
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'user_id' => ['nullable', 'integer'],
        ]);
        if (! $user->isAdministrator()) {
            unset($filters['user_id']);
        }

        $requests = InstallRequest::query()
            ->visibleTo($user)
            ->when($filters['q'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q->where('name', 'like', "%{$s}%")->orWhere('phone_wa', 'like', "%{$s}%")))
            ->when($filters['user_id'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        $syncError = null;
        if ($requests->isNotEmpty()) {
            try {
                $remote = collect($psb->registrations())
                    ->filter(fn ($r) => is_numeric($r['id'] ?? null))
                    ->keyBy(fn ($r) => (int) $r['id']);
                foreach ($requests as $row) {
                    if ($r = $remote->get($row->qcnet_id)) {
                        $row->fill([
                            'status' => $r['status'] ?? $row->status,
                            'status_note' => $r['status_note'] ?? null,
                            'status_updated_at' => $r['status_updated_at'] ?? null,
                        ]);
                        if ($row->isDirty()) {
                            $row->save();
                        }
                    }
                }
            } catch (QcnetPsbException) {
                $syncError = 'Status terbaru dari QCNet belum bisa diambil, menampilkan data terakhir.';
            }
        }

        return Inertia::render('InstallRequests', [
            'requests' => $requests->through(fn (InstallRequest $r) => [
                ...$r->only('id', 'qcnet_id', 'name', 'phone_wa', 'package_name', 'address', 'status', 'status_note', 'status_updated_at', 'submitted_by_name'),
                'created_at' => $r->created_at->toIso8601String(),
            ]),
            'filters' => (object) $filters,
            'users' => $user->isAdministrator() ? User::orderBy('name')->get(['id', 'name']) : [],
            'showSubmitter' => $user->isAdministrator(),
            'syncError' => $syncError,
        ]);
    }

    public function create(Request $request, QcnetPsb $psb): Response
    {
        $packages = [];
        $pricingError = null;

        if ($psb->configured()) {
            try {
                $packages = collect($psb->pricing())->map(fn ($p) => [
                    'id' => $p['id'],
                    'label' => QcnetPsb::packageName($p['name'], $p['speed'], $p['price']),
                    'category' => $p['category'],
                ])->all();
            } catch (QcnetPsbException $e) {
                $pricingError = $e->getMessage();
            }
        }

        $coord = fn (string $key, int $limit) => is_numeric($request->query($key)) && abs((float) $request->query($key)) <= $limit
            ? (float) $request->query($key)
            : null;
        $lat = $coord('lat', 90);
        $lng = $coord('lng', 180);

        return Inertia::render('InstallRequestForm', [
            'packages' => $packages,
            'configured' => $psb->configured(),
            'pricingError' => $pricingError,
            'initial' => $lat !== null && $lng !== null ? ['lat' => $lat, 'lng' => $lng] : ['lat' => null, 'lng' => null],
            'submitterName' => $request->user()->name,
        ]);
    }

    public function store(StoreInstallRequest $request, QcnetPsb $psb): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validated();

        try {
            $packageName = $this->packageName($data, $psb);
        } catch (QcnetPsbException $e) {
            return $this->fail($e->getMessage());
        }

        $phoneDigits = $this->digits($data['phone_wa']);
        // Never released on success: it is what blocks an accidental re-send.
        $lock = Cache::lock('install-request:'.$user->id.':'.$phoneDigits, 60);
        if (! $lock->get()) {
            return $this->fail('Request yang sama baru saja dikirim, tunggu 1 menit.');
        }

        $note = trim((string) ($data['note'] ?? ''));
        $fields = [
            ...collect($data)->only(['name', 'phone_wa', 'address', 'lat', 'lng', 'email', 'province', 'city', 'district', 'village'])->filter(fn ($v) => filled($v))->all(),
            'package_name' => $packageName,
            'keterangan_teknisi' => $note === '' ? $user->name : $user->name.' — '.$note,
        ];

        try {
            $qcnetId = $psb->register($fields, $request->file('photo'))['id'] ?? null;
            if (! is_numeric($qcnetId)) {
                throw new QcnetPsbException('Respon QCNet tidak berisi ID.', true);
            }
        } catch (QcnetPsbException $e) {
            if (! $e->uncertain) {
                $lock->forceRelease(); // definite failure: allow retry

                return $this->fail($e->getMessage());
            }
            $qcnetId = $this->findSubmitted($psb, $data['name'], $phoneDigits);
            if ($qcnetId === null) {
                return $this->fail('Status pengiriman tidak pasti. Cek ke helpdesk sebelum mengirim ulang supaya tidak dobel.');
            }
        }

        try {
            InstallRequest::create([
                'user_id' => $user->id,
                'submitted_by_name' => $user->name,
                'qcnet_id' => (int) $qcnetId,
                'name' => $data['name'],
                'phone_wa' => $data['phone_wa'],
                'address' => $data['address'],
                'package_name' => $packageName,
                'note' => $note === '' ? null : $note,
                'lat' => $data['lat'],
                'lng' => $data['lng'],
            ]);
        } catch (Throwable) {
            Log::error('install request saved to QCNet but not locally', ['qcnet_id' => (int) $qcnetId, 'user_id' => $user->id]);

            // Lock stays held: it blocks an accidental re-send.
            return $this->fail("Request #$qcnetId sudah terkirim ke QCNet tetapi gagal disimpan di FiberMap. Jangan kirim ulang, hubungi admin.");
        }

        return to_route('install-requests.index')->with('notice', "Request #$qcnetId terkirim, status Pending");
    }

    /** Package label built server-side; regular packages must exist in QCNet pricing. */
    private function packageName(array $data, QcnetPsb $psb): string
    {
        if ($data['package'] === 'custom') {
            return QcnetPsb::customPackageName((int) $data['custom_mbps'], (int) $data['custom_price']);
        }

        $found = collect($psb->pricing())->firstWhere('id', (int) $data['package']);
        if (! $found) {
            throw ValidationException::withMessages(['package' => 'Paket tidak valid.']);
        }

        return QcnetPsb::packageName($found['name'], $found['speed'], $found['price']);
    }

    /** After an uncertain register: look for the record among recent QCNet ones not yet saved here. */
    private function findSubmitted(QcnetPsb $psb, string $name, string $phoneDigits): ?int
    {
        try {
            $recent = array_slice($psb->registrations(), 0, 20);
        } catch (QcnetPsbException) {
            return null;
        }

        $name = mb_strtolower(trim($name));
        foreach ($recent as $row) {
            if (is_numeric($row['id'] ?? null)
                && $this->digits((string) ($row['phone_wa'] ?? '')) === $phoneDigits
                && mb_strtolower(trim((string) ($row['name'] ?? ''))) === $name
                && ! InstallRequest::where('qcnet_id', $row['id'])->exists()) {
                return (int) $row['id'];
            }
        }

        return null;
    }

    private function digits(string $value): string
    {
        return preg_replace('/\D/', '', $value);
    }

    private function fail(string $message): RedirectResponse
    {
        return back()->withInput(request()->except('photo'))->withErrors(['submit' => $message]);
    }
}
