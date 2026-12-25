<?php

namespace Tests\Feature;

use App\Enums\PortStatus;
use App\Enums\Role;
use App\Models\Area;
use App\Models\Customer;
use App\Models\NmsOlt;
use App\Models\Odc;
use App\Models\Odp;
use App\Models\Olt;
use App\Models\Onu;
use App\Models\OnuEvent;
use App\Models\Setting;
use App\Models\TicketingCustomer;
use App\Models\TicketingDevice;
use App\Models\User;
use App\Services\NmsSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class NmsSyncTest extends TestCase
{
    use RefreshDatabase;

    private Area $area;

    private Olt $olt;

    private Odp $odp;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.provolt.url' => 'https://nms.test/api/ext/v1', 'services.provolt.key' => 'qcnet_rahasia']);
        Http::preventStrayRequests();
        Sleep::fake();

        // FiberMap OLT mapped to Provolt OLT 1, with one ODC and ODP behind it.
        $this->area = Area::factory()->create();
        $this->olt = Olt::create(['area_id' => $this->area->id, 'code' => 'ZTE-C300', 'name' => 'ZTE-C300', 'lat' => -7.0, 'lng' => 109.7]);
        $this->olt->forceFill(['provolt_olt_id' => 1])->save();
        $oltPort = $this->olt->ports()->create(['slot' => 1, 'port' => 1]);
        $odc = Odc::factory()->create(['area_id' => $this->area->id, 'olt_port_id' => $oltPort->id]);
        $this->odp = Odp::factory()->create(['area_id' => $this->area->id, 'odc_id' => $odc->id, 'code' => 'ODP-KDW-01']);
    }

    private function onu(array $overrides = []): array
    {
        return [
            'olt_id' => 1, 'olt_name' => 'olt-kdw', 'pon_type' => 'gpon', 'pon_port' => '1/2/13', 'onu_id' => 7,
            'serial_number' => 'ZTEGC0FFEE01', 'pppoe_username' => '', 'name' => 'Pelanggan A',
            'status' => 'Online', 'status_code' => 4, 'rx_power' => -23.4, 'tx_power' => 2.1,
            'updated_at' => '2026-12-05T09:01:02Z',
            ...$overrides,
        ];
    }

    private function fakeNms(array ...$onuPages): void
    {
        $sequence = Http::sequence();
        foreach ($onuPages as $page) {
            $sequence->push(['data' => $page, 'total' => count($page), 'limit' => 500, 'page' => 1]);
        }
        Http::fake([
            '*/olts' => Http::response(['data' => [['id' => 1, 'name' => 'olt-kdw', 'model' => 'C300', 'online' => true, 'onu_count' => 4, 'watcher' => 'active']]]),
            '*/onus*' => $sequence,
        ]);
    }

    private function customerOnPort(int $number, array $attributes): Customer
    {
        $customer = Customer::create(['area_id' => $this->area->id, ...$attributes]);
        $this->odp->ports()->where('number', $number)->update(['status' => PortStatus::Terpakai, 'customer_id' => $customer->id]);

        return $customer;
    }

    private function user(Role $role, ?Area $area = null): User
    {
        return User::factory()->create(['role' => $role, 'area_id' => $area?->id]);
    }

    public function test_onus_are_copied_and_matched_to_customers()
    {
        // The SN in FiberMap in its hex notation (5A544547 = ZTEG).
        $bySerial = $this->customerOnPort(1, ['name' => 'Ani', 'ont_sn' => '5A544547 C0FFEE01']);
        $byDevice = $this->customerOnPort(2, ['name' => 'Budi', 'customer_code' => 'T-9']);
        TicketingDevice::create(['serial_number' => 'ZTEGB0000002', 'sn_key' => 'ZTEGB0000002', 'ticketing_customer_id' => 'T-9', 'is_installed' => true]);
        $byName = $this->customerOnPort(3, ['name' => '1/2/13:9 Citra']);
        $this->fakeNms([
            $this->onu(),
            $this->onu(['onu_id' => 8, 'serial_number' => 'ZTEGB0000002', 'name' => 'budi']),
            $this->onu(['onu_id' => 9, 'serial_number' => 'ZTEGC0000009', 'name' => 'citra']),
            $this->onu(['onu_id' => 10, 'serial_number' => 'ZTEGFFFFFFFF', 'name' => 'tak dikenal', 'status' => 'LOS', 'status_code' => 2]),
        ]);

        $result = app(NmsSync::class)->run();

        $this->assertNull($result['error']);
        $this->assertSame([1, 4, 3, 1], [$result['olts'], $result['onus'], $result['matched'], $result['serials_filled']]);
        $this->assertSame([$bySerial->id, 'sn'], [Onu::where('onu_number', 7)->value('customer_id'), Onu::where('onu_number', 7)->value('matched_by')]);
        $this->assertSame('perangkat', Onu::where('customer_id', $byDevice->id)->value('matched_by'));
        $this->assertSame('nama', Onu::where('customer_id', $byName->id)->value('matched_by'));
        // The name match fills the customer's empty ONT SN.
        $this->assertSame('ZTEGC0000009', $byName->fresh()->ont_sn);
        // An unmatched ONU takes the area of the mapped FiberMap OLT.
        $this->assertSame($this->area->id, Onu::where('onu_number', 10)->value('area_id'));
        $this->assertSame('olt-kdw', NmsOlt::find(1)->name);

        Http::assertSent(fn (Request $r) => $r->hasHeader('X-API-Key', 'qcnet_rahasia') && ! str_contains($r->url(), 'qcnet_'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/onus') && str_contains($r->url(), 'olt_id=1') && str_contains($r->url(), 'limit=500'));
    }

    public function test_changes_between_stable_statuses_are_recorded_and_vanished_onus_removed()
    {
        $this->fakeNms(
            [$this->onu()],
            [$this->onu(['status' => 'Logging', 'status_code' => 1])],
            [$this->onu(['status' => 'LOS', 'status_code' => 2, 'rx_power' => 0])],
            [$this->onu(['onu_id' => 8, 'serial_number' => 'ZTEG00000008'])],
            [],
        );
        $sync = app(NmsSync::class);

        $sync->run();
        $this->travel(2)->minutes();
        $sync->run();
        $onu = Onu::sole();
        $this->assertSame([1, 4, null], [$onu->status_code, $onu->stable_code, $onu->status_changed_at]);
        $this->assertSame(0, OnuEvent::count());

        $this->travel(2)->minutes();
        $result = $sync->run();
        $onu->refresh();
        $this->assertSame(1, $result['events']);
        $this->assertSame(['LOS', 2, 2], [$onu->status, $onu->status_code, $onu->stable_code]);
        $this->assertNotNull($onu->status_changed_at);
        // 0 dBm means no reading.
        $this->assertNull($onu->rx_power);
        $this->assertDatabaseHas('onu_events', ['onu_id' => $onu->id, 'from_code' => 4, 'to_code' => 2, 'source' => 'sinkron']);

        // ONU 7 is gone from the OLT: removed with its events.
        $this->travel(2)->minutes();
        $sync->run();
        $this->assertSame([8], Onu::pluck('onu_number')->all());
        $this->assertSame(0, OnuEvent::count());

        // An empty answer (Provolt's cache not filled yet) removes nothing.
        $this->travel(2)->minutes();
        $sync->run();
        $this->assertSame(1, Onu::count());
    }

    public function test_a_failed_sync_is_kept_and_shown_on_the_monitoring_page()
    {
        Http::fake(['*/olts' => Http::response(['error' => ['code' => 'revoked_api_key', 'message' => 'revoked']], 401)]);

        $result = app(NmsSync::class)->run();

        $this->assertStringContainsString('dicabut', $result['error']);
        $this->assertNull(Setting::get(NmsSync::LAST_SYNC_KEY));
        $this->actingAs($this->user(Role::Teknisi, $this->area))->getJson('/monitoring/onus')
            ->assertOk()
            ->assertJson(['configured' => true, 'stale' => true])
            ->assertJsonPath('error', $result['error']);
    }

    public function test_the_onu_tab_lists_problems_and_mass_outages_within_the_users_area()
    {
        $other = Area::factory()->create();
        NmsOlt::create(['id' => 1, 'name' => 'olt-kdw']);
        $make = fn (int $number, int $code, array $extra = []) => Onu::create([
            'nms_olt_id' => 1, 'pon_port' => '1/2/13', 'onu_number' => $number, 'status' => Onu::statusLabel($code),
            'status_code' => $code, 'stable_code' => $code, 'area_id' => $this->area->id, 'status_changed_at' => now(), ...$extra,
        ]);
        $c1 = $this->customerOnPort(1, ['name' => 'Ani']);
        $c2 = $this->customerOnPort(2, ['name' => 'Budi']);
        $make(1, Onu::LOS, ['customer_id' => $c1->id]);
        $make(2, Onu::LOS, ['customer_id' => $c2->id]);
        $make(3, Onu::LOS);
        $make(4, Onu::ONLINE, ['rx_power' => -29.5]);
        $make(5, Onu::ONLINE, ['rx_power' => -20.0]);
        $make(6, Onu::DYING_GASP, ['area_id' => null]);
        $make(7, Onu::LOS, ['area_id' => $other->id, 'pon_port' => '1/1/1']);
        // Down since before the first sync: a problem, but neither new nor part of an outage.
        $make(8, Onu::LOS, ['status_changed_at' => null]);
        $make(9, Onu::LOS, ['status_changed_at' => now()->subDays(3)]);

        $admin = $this->user(Role::AdminArea, $this->area);
        $this->actingAs($admin)->getJson('/monitoring/onus')
            ->assertOk()
            ->assertJsonCount(4, 'problems')
            ->assertJsonPath('page.total', 4);

        $this->getJson('/monitoring/onus?filter=semua')
            ->assertOk()
            ->assertJsonPath('summary.total', 8)
            ->assertJsonPath('summary.los', 5)
            ->assertJsonPath('summary.problems', 7)
            ->assertJsonPath('summary.recent', 4)
            ->assertJsonPath('summary.bad_rx', 1)
            ->assertJsonPath('summary.dying_gasp', 1)
            ->assertJsonCount(7, 'problems')
            ->assertJsonPath('problems.4.rx_power', -29.5)
            ->assertJsonPath('problems.6.status_changed_at', null)
            ->assertJsonPath('pon_outages.0.pon_port', '1/2/13')
            ->assertJsonPath('pon_outages.0.los', 3)
            ->assertJsonPath('pon_outages.0.total', 8)
            ->assertJsonPath('odp_outages.0.code', 'ODP-KDW-01')
            ->assertJsonPath('odp_outages.0.los', 2)
            ->assertJsonPath('olts', null);

        $this->getJson('/monitoring/onus?filter=rx')->assertJsonCount(1, 'problems')->assertJsonPath('problems.0.rx_power', -29.5);
        $this->getJson('/monitoring/onus?filter=semua&page=2')->assertJsonCount(0, 'problems')->assertJsonPath('page.current', 2);
        $this->getJson('/monitoring/onus?q=budi')->assertJsonCount(1, 'results')->assertJsonPath('results.0.odp.code', 'ODP-KDW-01');

        $this->actingAs($this->user(Role::Helpdesk))->getJson('/monitoring/onus')
            ->assertJsonPath('summary.total', 9)
            ->assertJsonPath('olts.nms.0.olt_id', $this->olt->id)
            ->assertJsonPath('olts.fibermap.0.code', 'ZTE-C300');
    }

    public function test_cek_sekarang_reads_the_onu_from_its_olt()
    {
        NmsOlt::create(['id' => 1, 'name' => 'olt-kdw']);
        $onu = Onu::create(['nms_olt_id' => 1, 'pon_port' => '1/2/13', 'onu_number' => 7, 'status' => 'Online', 'status_code' => 4, 'stable_code' => 4, 'area_id' => $this->area->id]);
        Http::fake(['*/olts/1/onus/1-2-13/7/refresh' => Http::sequence()
            ->push($this->onu(['status' => 'LOS', 'status_code' => 2, 'rx_power' => -31.2, 'cached' => false, 'stale' => false]))
            ->push($this->onu(['stale' => true, 'error' => 'olt_unreachable']))]);
        $user = $this->user(Role::Teknisi, $this->area);

        $this->actingAs($user)->post("/monitoring/onus/{$onu->id}/refresh")->assertSessionHas('notice');
        $onu->refresh();
        $this->assertSame([2, -31.2], [$onu->status_code, $onu->rx_power]);
        $this->assertDatabaseHas('onu_events', ['onu_id' => $onu->id, 'from_code' => 4, 'to_code' => 2, 'source' => 'refresh']);

        $this->post("/monitoring/onus/{$onu->id}/refresh")->assertSessionHas('noticeError');
        $this->assertSame(2, $onu->fresh()->status_code);

        $onu->update(['area_id' => Area::factory()->create()->id]);
        $this->post("/monitoring/onus/{$onu->id}/refresh")->assertForbidden();
    }

    public function test_administrators_map_provolt_olts_to_fibermap_olts()
    {
        $this->olt->forceFill(['provolt_olt_id' => null])->save();
        $nms = NmsOlt::create(['id' => 5, 'name' => 'olt-kry']);
        Onu::create(['nms_olt_id' => 5, 'pon_port' => '1/1/1', 'onu_number' => 1, 'status' => 'Online', 'status_code' => 4]);

        $this->actingAs($this->user(Role::AdminArea, $this->area))->put('/admin/nms-olts/5', ['olt_id' => $this->olt->id])->assertForbidden();

        $this->actingAs($this->user(Role::SuperAdmin))->put('/admin/nms-olts/5', ['olt_id' => $this->olt->id])->assertSessionHas('notice');
        $this->assertSame(5, $this->olt->fresh()->provolt_olt_id);
        $this->assertSame($this->area->id, Onu::sole()->area_id);

        $this->put('/admin/nms-olts/5', ['olt_id' => null])->assertSessionHas('notice');
        $this->assertNull($this->olt->fresh()->provolt_olt_id);
        $this->assertSame('olt-kry', $nms->fresh()->name);
    }

    public function test_the_map_shows_customers_by_onu_status()
    {
        NmsOlt::create(['id' => 1, 'name' => 'olt-kdw']);
        $down = $this->customerOnPort(1, ['name' => 'Ani', 'lat' => -7.01, 'lng' => 109.71]);
        $weak = $this->customerOnPort(2, ['name' => 'Budi', 'lat' => -7.02, 'lng' => 109.72]);
        $fine = $this->customerOnPort(3, ['name' => 'Citra', 'lat' => -7.03, 'lng' => 109.73]);
        $noLocation = $this->customerOnPort(4, ['name' => 'Dodi']);
        $left = $this->customerOnPort(5, ['name' => 'Eko (berhenti)', 'lat' => -7.04, 'lng' => 109.74]);
        $onu = fn (Customer $c, int $number, int $code, array $extra = []) => Onu::create([
            'nms_olt_id' => 1, 'pon_port' => '1/2/13', 'onu_number' => $number, 'status' => Onu::statusLabel($code), 'status_code' => $code,
            'stable_code' => $code, 'customer_id' => $c->id, 'area_id' => $this->area->id, ...$extra,
        ]);
        $los = $onu($down, 1, Onu::LOS, ['status_changed_at' => now()->subMinutes(5), 'rx_power' => null]);
        $onu($weak, 2, Onu::ONLINE, ['rx_power' => -28.4]);
        $onu($fine, 3, Onu::ONLINE, ['rx_power' => -21.0]);
        $onu($noLocation, 4, Onu::LOS);
        $onu($left, 5, Onu::DYING_GASP, ['status_changed_at' => null]);
        OnuEvent::create(['onu_id' => $los->id, 'from_code' => 4, 'to_code' => 2, 'source' => 'sinkron', 'detected_at' => now()->subMinutes(5)]);
        $this->actingAs($this->user(Role::Teknisi, $this->area));

        // The "ONU bermasalah" layer: down or weak customers with a location, at any zoom.
        $this->getJson('/map/onus')
            ->assertOk()
            ->assertJsonCount(2, 'problems')
            ->assertJsonFragment(['customer_id' => $down->id, 'status' => 'LOS', 'recent' => true])
            ->assertJsonFragment(['customer_id' => $weak->id, 'rx_power' => -28.4, 'recent' => false])
            ->assertJsonPath('old', null)
            ->assertJsonPath('old_count', 1)
            ->assertJsonPath('truncated', false);

        $this->getJson('/map/onus?old=1')
            ->assertJsonCount(2, 'problems')
            ->assertJsonCount(1, 'old')
            ->assertJsonPath('old.0.customer_id', $left->id);

        // Customer markers carry their ONU status.
        $this->getJson('/map/customers?bbox=109.7,-7.05,109.75,-7.0')
            ->assertOk()
            ->assertJsonFragment(['id' => $fine->id, 'onu' => ['status_code' => 4, 'rx_power' => -21]]);

        // The panel shows the ONU with its last changes.
        $this->getJson("/customers/{$down->id}")
            ->assertOk()
            ->assertJsonPath('customer.onu.status', 'LOS')
            ->assertJsonPath('customer.onu.olt', 'ZTE-C300')
            ->assertJsonPath('customer.onu.events.0.from', 'Online')
            ->assertJsonPath('customer.onu.events.0.to', 'LOS')
            ->assertJsonPath('customer.bad_rx', -27);

        $this->getJson("/customers/{$fine->id}")->assertJsonPath('customer.onu.rx_power', -21);
    }

    public function test_the_command_runs_quietly_until_a_key_is_set()
    {
        config(['services.provolt.key' => null]);

        $this->artisan('nms:sinkron --if-configured')->assertSuccessful();
        $this->artisan('nms:sinkron')->assertFailed();
        $this->actingAs($this->user(Role::Teknisi, $this->area))->getJson('/monitoring/onus')->assertJsonPath('configured', false);
    }

    public function test_onus_matching_a_ticketing_customer_by_name_become_customers_on_the_map()
    {
        $ticketing = fn (string $id, string $name, ?float $lat = -6.98) => TicketingCustomer::create([
            'ticketing_id' => $id, 'name' => $name, 'phone' => '0812', 'address' => 'Jl. Melati', 'lat' => $lat, 'lng' => $lat ? 109.63 : null,
        ]);
        $ticketing('2025.01', 'Eko Prasetyo Gandarum');
        $ticketing('2025.02', 'Sari Sawangan', null); // no location
        $ticketing('2025.03', 'Budi Kembar');
        $ticketing('2025.04', 'Budi Kembar'); // two Ticketing customers: ambiguous
        $ticketing('2025.05', 'Dewi Dua Onu'); // carried by two ONUs: ambiguous
        $ticketing('2025.06', 'Fajar Sudah Ada');
        $existing = Customer::create(['area_id' => $this->area->id, 'customer_code' => '2025.06', 'name' => 'Fajar Sudah Ada']);
        $this->fakeNms([
            $this->onu(['onu_id' => 1, 'serial_number' => 'ZTEGAAAAAAA1', 'name' => '1/2/13:1 EkoPrasetyoGandarum']),
            $this->onu(['onu_id' => 2, 'serial_number' => 'ZTEGAAAAAAA2', 'name' => 'sari sawangan']),
            $this->onu(['onu_id' => 3, 'serial_number' => 'ZTEGAAAAAAA3', 'name' => 'Budi Kembar']),
            $this->onu(['onu_id' => 4, 'serial_number' => 'ZTEGAAAAAAA4', 'name' => 'Dewi Dua Onu']),
            $this->onu(['onu_id' => 5, 'serial_number' => 'ZTEGAAAAAAA5', 'name' => 'dewiduaonu']),
            $this->onu(['onu_id' => 6, 'serial_number' => 'ZTEGAAAAAAA6', 'name' => 'Fajar Sudah Ada', 'status' => 'Dying Gasp', 'status_code' => 5]),
        ], [
            // The next pull: the new customer now matches by its SN, nothing is added twice.
            $this->onu(['onu_id' => 1, 'serial_number' => 'ZTEGAAAAAAA1', 'name' => '1/2/13:1 EkoPrasetyoGandarum']),
        ]);

        $result = app(NmsSync::class)->run();

        $this->assertSame([1, 2], [$result['customers_added'], $result['matched']]);
        $added = Customer::where('customer_code', '2025.01')->firstOrFail();
        $this->assertSame(
            [$this->area->id, 'Eko Prasetyo Gandarum', '0812', 'ZTEGAAAAAAA1', -6.98, 109.63, null],
            [$added->area_id, $added->name, $added->phone, $added->ont_sn, $added->lat, $added->lng, $added->port],
        );
        $this->assertSame([$added->id, 'tiket'], [Onu::where('onu_number', 1)->value('customer_id'), Onu::where('onu_number', 1)->value('matched_by')]);
        // An existing customer with the same code is linked and gets the SN; long-dead ONUs are included.
        $this->assertSame([$existing->id, 'tiket'], [Onu::where('onu_number', 6)->value('customer_id'), Onu::where('onu_number', 6)->value('matched_by')]);
        $this->assertSame('ZTEGAAAAAAA6', $existing->fresh()->ont_sn);
        $this->assertSame(0, Onu::whereIn('onu_number', [2, 3, 4, 5])->whereNotNull('customer_id')->count());
        $this->assertSame(2, Customer::count());

        $again = app(NmsSync::class)->run();
        $this->assertSame([0, 1], [$again['customers_added'], $again['matched']]);
        $this->assertSame('sn', Onu::where('onu_number', 1)->value('matched_by'));
        $this->assertSame(2, Customer::count());

        // The new customer is a normal map customer, without an ODP yet.
        $this->actingAs($this->user(Role::Helpdesk))->getJson('/map/customers?bbox=109,-7.5,110,-6.5')
            ->assertJsonFragment(['customer_code' => '2025.01', 'odp_latlng' => null]);
    }

    public function test_a_hiccup_keeps_the_start_of_an_outage()
    {
        $los = ['status' => 'LOS', 'status_code' => 2];
        $offline = ['status' => 'Offline', 'status_code' => 7];
        $online = ['status' => 'Online', 'status_code' => 4];
        $this->fakeNms(
            // ONU 1 is LOS from before FiberMap watched it; ONU 2 is online.
            [$this->onu(['onu_id' => 1, ...$los]), $this->onu(['onu_id' => 2, ...$online])],
            // The NMS hiccups: everything shows Offline / Online for a few minutes.
            [$this->onu(['onu_id' => 1, ...$offline]), $this->onu(['onu_id' => 2, ...$offline])],
            [$this->onu(['onu_id' => 1, ...$online]), $this->onu(['onu_id' => 2, ...$online])],
            [$this->onu(['onu_id' => 1, ...$los]), $this->onu(['onu_id' => 2, ...$los])],
            // ONU 2 comes back for good and drops again much later: a new outage.
            [$this->onu(['onu_id' => 1, ...$los]), $this->onu(['onu_id' => 2, ...$online])],
            [$this->onu(['onu_id' => 1, ...$los]), $this->onu(['onu_id' => 2, ...$los])],
        );
        $sync = app(NmsSync::class);
        $changedAt = fn (int $n) => Onu::where('onu_number', $n)->first()->status_changed_at;

        $sync->run();
        $this->travel(2)->minutes();
        $sync->run();
        $this->assertNull($changedAt(1)); // LOS → Offline: the same outage, start still unknown
        $offlineAt = $changedAt(2);
        $this->assertNotNull($offlineAt);

        $this->travel(2)->minutes();
        $sync->run();
        $this->travel(2)->minutes();
        $sync->run();
        // Back down after 2 minutes Online: the earlier outage goes on.
        $this->assertNull($changedAt(1));
        $this->assertTrue($changedAt(2)->equalTo($offlineAt));
        $this->assertSame(2, Onu::where('onu_number', 1)->value('status_code'));

        $this->travel(2)->minutes();
        $sync->run();
        $this->travel(30)->minutes();
        $sync->run();
        $this->assertTrue($changedAt(2)->gt($offlineAt->copy()->addMinutes(30)));
        $this->assertNull($changedAt(1));
        // Every move is still recorded.
        $this->assertSame(3, OnuEvent::where('onu_id', Onu::where('onu_number', 1)->value('id'))->count());
    }
}
