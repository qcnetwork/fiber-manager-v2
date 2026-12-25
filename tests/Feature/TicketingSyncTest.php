<?php

namespace Tests\Feature;

use App\Enums\PortStatus;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Odp;
use App\Models\Setting;
use App\Models\TicketingCustomer;
use App\Models\TicketingDevice;
use App\Models\TicketingSyncRun;
use App\Services\TicketingSync;
use App\Support\OntSerial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class TicketingSyncTest extends TestCase
{
    use RefreshDatabase;

    private Odp $odp;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.ticketing.url' => 'https://ticketing.test/api/v1', 'services.ticketing.token' => 'rahasia']);
        Http::preventStrayRequests();
        Sleep::fake();

        $this->odp = Odp::factory()->for(Area::factory())->create(['code' => 'ODP-07']);
    }

    private function record(array $overrides = []): array
    {
        return [
            'id' => '202501058',
            'name' => 'Rika Contoh',
            'phone' => '6282220000001',
            'address' => 'Makam Dowo',
            'latitude' => -7.0519816,
            'longitude' => 109.7136385,
            'network' => ['olt' => 'OLT-1', 'odc' => 'ODC-3', 'odp' => 'ODP-12', 'odp_port' => 4],
            'updated_at' => '2026-12-01T10:00:00+07:00',
            ...$overrides,
        ];
    }

    private function fakeCustomers(array $records, array $devices = []): void
    {
        Http::fake([
            '*/customers*' => Http::response(['data' => $records, 'meta' => ['page' => 1, 'last_page' => 1]]),
            '*/devices*' => Http::response(['data' => $devices, 'meta' => ['page' => 1, 'last_page' => 1]]),
        ]);
    }

    private function customerOnPort(array $attributes): Customer
    {
        $customer = Customer::create(['area_id' => $this->odp->area_id, ...$attributes]);
        $this->odp->ports()->where('number', 3)->update(['status' => PortStatus::Terpakai, 'customer_id' => $customer->id]);

        return $customer;
    }

    public function test_linked_customers_take_name_phone_and_address_from_ticketing()
    {
        $customer = $this->customerOnPort([
            'customer_code' => '202501058', 'name' => 'Rika (salah ketik)', 'phone' => '0812', 'address' => 'lama',
            'package' => '20 Mbps', 'ont_sn' => 'ZTEG1234', 'lat' => -7.06, 'lng' => 109.72,
        ]);
        $this->fakeCustomers([$this->record()]);

        $run = app(TicketingSync::class)->run();

        $this->assertNull($run->error);
        $this->assertSame([1, 1, 0, 1], [$run->fetched, $run->created, $run->changed, $run->customers_updated]);

        $customer->refresh();
        $this->assertSame(['Rika Contoh', '6282220000001', 'Makam Dowo'], [$customer->name, $customer->phone, $customer->address]);
        // FiberMap's own data stays: location, package, ONT and the port (ODP-07 port 3, not Ticketing's ODP-12 port 4).
        $this->assertSame([-7.06, 109.72], [$customer->lat, $customer->lng]);
        $this->assertSame(['20 Mbps', 'ZTEG1234'], [$customer->package, $customer->ont_sn]);
        $this->assertSame(3, $customer->port->number);
        $this->assertSame('ODP-07', $customer->port->odp->code);

        $copy = TicketingCustomer::sole();
        $this->assertSame('ODP-12', $copy->network['odp']);
    }

    public function test_ticketing_location_only_fills_an_empty_one()
    {
        $customer = $this->customerOnPort(['customer_code' => '202501058', 'name' => 'Rika']);
        $this->fakeCustomers([$this->record()]);

        app(TicketingSync::class)->run();

        $this->assertSame([-7.0519816, 109.7136385], [$customer->fresh()->lat, $customer->fresh()->lng]);
    }

    public function test_codes_stay_strings()
    {
        $dotted = Customer::create(['area_id' => $this->odp->area_id, 'customer_code' => '2013.0599', 'name' => 'Lama']);
        $zero = Customer::create(['area_id' => $this->odp->area_id, 'customer_code' => '0123', 'name' => 'Lama']);
        $this->fakeCustomers([$this->record(['id' => '2013.0599', 'name' => 'Titik']), $this->record(['id' => '0123', 'name' => 'Nol'])]);

        app(TicketingSync::class)->run();

        $this->assertSame('Titik', $dotted->fresh()->name);
        $this->assertSame('Nol', $zero->fresh()->name);
        $this->assertSame(['0123', '2013.0599'], TicketingCustomer::orderBy('ticketing_id')->pluck('ticketing_id')->all());
    }

    public function test_unlinked_customers_and_malformed_records_are_left_alone()
    {
        $other = Customer::create(['area_id' => $this->odp->area_id, 'customer_code' => 'PLG-1', 'name' => 'Tetap']);
        $this->fakeCustomers([$this->record(), ['id' => '', 'name' => 'tanpa id'], ['id' => '9', 'name' => ['x']], 'bukan objek']);

        $run = app(TicketingSync::class)->run();

        $this->assertSame(1, TicketingCustomer::count());
        $this->assertSame(0, $run->customers_updated);
        $this->assertSame('Tetap', $other->fresh()->name);
    }

    public function test_changed_only_after_the_first_sync_and_the_moment_only_moves_on_success()
    {
        $page = ['data' => [$this->record()], 'meta' => ['page' => 1, 'last_page' => 1]];
        Http::fake([
            '*/customers*' => Http::sequence()->push($page)->push($page)->push(['message' => 'boom'], 500),
            '*/devices*' => Http::response(['data' => [], 'meta' => ['last_page' => 1]]),
        ]);
        $sync = app(TicketingSync::class);

        $this->travelTo('2026-12-03 01:00:00'); // 08:00 in Ticketing's zone
        $this->assertSame(TicketingSyncRun::MODE_FULL, $sync->run()->mode);
        $first = Setting::get(TicketingSync::LAST_SYNC_KEY);

        $this->travelTo('2026-12-03 01:10:00');
        $this->assertSame(TicketingSyncRun::MODE_CHANGED, $sync->run()->mode);
        // Five minutes before the previous run, in Ticketing's local time.
        Http::assertSent(fn (Request $r) => str_contains(urldecode($r->url()), 'updated_since=2026-12-03T07:55:00'));
        $second = Setting::get(TicketingSync::LAST_SYNC_KEY);
        $this->assertNotSame($first, $second);

        $this->travelTo('2026-12-03 01:20:00');
        $run = $sync->run();

        $this->assertStringContainsString('HTTP 500', $run->error);
        $this->assertSame($second, Setting::get(TicketingSync::LAST_SYNC_KEY));
    }

    public function test_customers_missing_from_ticketing_are_not_deleted()
    {
        $customer = $this->customerOnPort(['customer_code' => '202501058', 'name' => 'Rika']);
        Http::fake([
            '*/customers*' => Http::sequence()
                ->push(['data' => [$this->record()], 'meta' => ['last_page' => 1]])
                ->push(['data' => [], 'meta' => ['last_page' => 1]]),
            '*/devices*' => Http::response(['data' => [], 'meta' => ['last_page' => 1]]),
        ]);
        app(TicketingSync::class)->run(full: true);
        app(TicketingSync::class)->run(full: true);

        $this->assertModelExists($customer);
        $this->assertSame(1, TicketingCustomer::count());
    }

    private function device(string $serial, string $customerId, array $overrides = []): array
    {
        return [
            'serial_number' => $serial,
            'mac' => 'F4:2D:06:F5:75:7C',
            'item' => ['code' => 'MDM001', 'name' => 'MODEM ZTE F670L'],
            'customer' => ['id' => $customerId, 'name' => 'Pelanggan'],
            'is_installed' => true,
            'installed_at' => '2026-11-25',
            'technician' => 'Dian',
            'ticket_number' => 'PSB-20261125-0003',
            'removed_at' => null,
            'removed_reason' => null,
            'updated_at' => '2026-11-25T14:02:00+07:00',
            ...$overrides,
        ];
    }

    public function test_an_empty_ont_sn_is_filled_from_the_device_installed_in_ticketing()
    {
        $empty = $this->customerOnPort(['customer_code' => 'C-1', 'name' => 'Kosong']);
        $typed = Customer::create(['area_id' => $this->odp->area_id, 'customer_code' => 'C-2', 'name' => 'Diketik', 'ont_sn' => 'ABCD0001']);
        $unlinked = Customer::create(['area_id' => $this->odp->area_id, 'customer_code' => 'LAMA', 'name' => 'Tidak tertaut']);
        $this->fakeCustomers([], [
            $this->device('ZTEGC8A1B2C3', 'C-1'),
            $this->device('HWTC12345678', 'C-2'),
            $this->device('ZTEG00000009', 'C-9'),
        ]);

        $run = app(TicketingSync::class)->run();

        $this->assertNull($run->error);
        $this->assertSame([3, 1], [$run->devices_fetched, $run->serials_filled]);
        $this->assertSame('ZTEGC8A1B2C3', $empty->fresh()->ont_sn);
        // An SN typed in FiberMap that Ticketing does not know is never overwritten.
        $this->assertSame('ABCD0001', $typed->fresh()->ont_sn);
        $this->assertNull($unlinked->fresh()->ont_sn);
        $this->assertSame(3, TicketingDevice::count());
        $this->assertDatabaseHas('ticketing_devices', [
            'sn_key' => 'ZTEGC8A1B2C3', 'ticketing_customer_id' => 'C-1', 'item_name' => 'MODEM ZTE F670L', 'is_installed' => true,
        ]);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/devices') && str_contains($r->url(), 'status=all'));
    }

    public function test_a_swapped_modem_replaces_the_sn_of_the_removed_one()
    {
        // The old SN in its hex notation: 48575443 = HWTC.
        $customer = $this->customerOnPort(['customer_code' => 'C-1', 'name' => 'Ganti modem', 'ont_sn' => '48575443 12345678']);
        $this->fakeCustomers([], [
            $this->device('HWTC12345678', 'C-1', ['is_installed' => false, 'removed_at' => '2026-12-10T09:00:00+07:00', 'removed_reason' => 'Rusak']),
            $this->device('ZTEGNEW00001', 'C-1', ['installed_at' => '2026-12-10']),
        ]);

        $run = app(TicketingSync::class)->run();

        $this->assertSame(1, $run->serials_filled);
        $this->assertSame('ZTEGNEW00001', $customer->fresh()->ont_sn);
    }

    public function test_the_same_sn_in_another_notation_and_several_devices_are_left_alone()
    {
        $same = $this->customerOnPort(['customer_code' => 'C-1', 'name' => 'Sama', 'ont_sn' => '4857544312345678']);
        $two = Customer::create(['area_id' => $this->odp->area_id, 'customer_code' => 'C-2', 'name' => 'Dua perangkat']);
        $this->fakeCustomers([], [
            $this->device('hwtc 1234 5678', 'C-1'),
            $this->device('ZTEG00000001', 'C-2'),
            $this->device('ZTEG00000002', 'C-2'),
        ]);

        $run = app(TicketingSync::class)->run();

        $this->assertSame(0, $run->serials_filled);
        $this->assertSame('4857544312345678', $same->fresh()->ont_sn);
        $this->assertNull($two->fresh()->ont_sn);
    }

    public function test_devices_are_pulled_changed_only_and_a_failure_keeps_the_customer_sync()
    {
        $customer = $this->customerOnPort(['customer_code' => '202501058', 'name' => 'lama']);
        $customers = ['data' => [$this->record()], 'meta' => ['last_page' => 1]];
        $devices = ['data' => [$this->device('ZTEGC8A1B2C3', '202501058')], 'meta' => ['last_page' => 1]];
        Http::fake([
            '*/customers*' => Http::response($customers),
            '*/devices*' => Http::sequence()->push(['message' => 'boom'], 500)->push($devices)->push($devices),
        ]);
        $sync = app(TicketingSync::class);

        $this->travelTo('2026-12-03 01:00:00');
        $run = $sync->run();

        $this->assertStringStartsWith('SN perangkat: ', $run->error);
        $this->assertSame('Rika Contoh', $customer->fresh()->name);
        $this->assertNotNull(Setting::get(TicketingSync::LAST_SYNC_KEY));
        $this->assertNull(Setting::get(TicketingSync::LAST_DEVICE_SYNC_KEY));

        // The devices are fetched in full again next time, since the failed pull never finished.
        $this->travelTo('2026-12-03 01:10:00');
        $run = $sync->run();
        $this->assertNull($run->error);
        $this->assertSame('ZTEGC8A1B2C3', $customer->fresh()->ont_sn);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/devices') && ! str_contains($r->url(), 'updated_since'));

        $this->travelTo('2026-12-03 01:20:00');
        $sync->run();
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/devices') && str_contains(urldecode($r->url()), 'updated_since=2026-12-03T08:05:00'));
    }

    public function test_ont_serials_compare_across_notations()
    {
        $this->assertSame('HWTC12345678', OntSerial::key('48575443 12345678'));
        $this->assertSame('HWTC12345678', OntSerial::key('hwtc-1234:5678'));
        $this->assertSame('ABCD1234ABCD1234', OntSerial::key('ABCD1234ABCD1234'));
        $this->assertNull(OntSerial::key('  '));
    }

    public function test_the_command_runs_quietly_until_a_token_is_set()
    {
        config(['services.ticketing.token' => null]);

        $this->artisan('ticketing:sinkron --if-configured')->assertSuccessful();
        $this->artisan('ticketing:sinkron')->assertFailed();
        $this->assertSame(0, TicketingSyncRun::count());
    }

    public function test_ticketing_customers_with_a_location_are_added_in_the_area_of_the_nearest_odp()
    {
        $this->odp->update(['lat' => -7.05, 'lng' => 109.71]);
        $far = Odp::factory()->for(Area::factory())->create(['lat' => -6.90, 'lng' => 109.55]);
        $existing = Customer::create(['area_id' => $this->odp->area_id, 'customer_code' => '202501058', 'name' => 'Rika']);
        $this->fakeCustomers([
            $this->record(),
            $this->record(['id' => '2025.0100', 'name' => 'Dekat ODP Jauh', 'latitude' => -6.901, 'longitude' => 109.552]),
            $this->record(['id' => '0200', 'name' => 'Dekat ODP-07', 'latitude' => -7.049, 'longitude' => 109.712]),
            $this->record(['id' => '0300', 'name' => 'Tanpa Lokasi', 'latitude' => null, 'longitude' => null]),
        ]);

        $run = app(TicketingSync::class)->run();

        $this->assertSame(2, $run->customers_added);
        $near = Customer::where('customer_code', '0200')->sole();
        $this->assertSame(
            [$this->odp->area_id, 'Dekat ODP-07', '6282220000001', 'Makam Dowo', -7.049, 109.712, null, null],
            [$near->area_id, $near->name, $near->phone, $near->address, $near->lat, $near->lng, $near->ont_sn, $near->port],
        );
        $this->assertSame($far->area_id, Customer::where('customer_code', '2025.0100')->value('area_id'));
        $this->assertFalse(Customer::where('customer_code', '0300')->exists());
        $this->assertSame(1, Customer::where('customer_code', '202501058')->count());
        $this->assertSame($existing->id, Customer::where('customer_code', '202501058')->value('id'));

        // Nothing is added twice.
        $this->assertSame(0, app(TicketingSync::class)->run()->customers_added);
        $this->assertSame(3, Customer::count());
    }
}
