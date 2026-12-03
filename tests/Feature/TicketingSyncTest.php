<?php

namespace Tests\Feature;

use App\Enums\PortStatus;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Odp;
use App\Models\Setting;
use App\Models\TicketingCustomer;
use App\Models\TicketingSyncRun;
use App\Services\TicketingSync;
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

    private function fakeCustomers(array $records): void
    {
        Http::fake(['*/customers*' => Http::response(['data' => $records, 'meta' => ['page' => 1, 'last_page' => 1]])]);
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
        Http::fake(['*/customers*' => Http::sequence()->push($page)->push($page)->push(['message' => 'boom'], 500)]);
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
        Http::fake(['*/customers*' => Http::sequence()
            ->push(['data' => [$this->record()], 'meta' => ['last_page' => 1]])
            ->push(['data' => [], 'meta' => ['last_page' => 1]])]);
        app(TicketingSync::class)->run(full: true);
        app(TicketingSync::class)->run(full: true);

        $this->assertModelExists($customer);
        $this->assertSame(1, TicketingCustomer::count());
    }

    public function test_the_command_runs_quietly_until_a_token_is_set()
    {
        config(['services.ticketing.token' => null]);

        $this->artisan('ticketing:sinkron --if-configured')->assertSuccessful();
        $this->artisan('ticketing:sinkron')->assertFailed();
        $this->assertSame(0, TicketingSyncRun::count());
    }
}
