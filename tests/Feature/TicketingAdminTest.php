<?php

namespace Tests\Feature;

use App\Enums\PortStatus;
use App\Enums\Role;
use App\Models\Area;
use App\Models\ChangeBatch;
use App\Models\Customer;
use App\Models\Odp;
use App\Models\OdpPort;
use App\Models\TicketingCustomer;
use App\Models\TicketingDevice;
use App\Models\User;
use App\Support\OntSerial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TicketingAdminTest extends TestCase
{
    use RefreshDatabase;

    private Area $area;

    private Odp $odp;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->area = Area::factory()->create();
        $this->odp = Odp::factory()->for($this->area)->create(['code' => 'ODP-07', 'lat' => -7.05, 'lng' => 109.71]);
    }

    private function user(Role $role, bool $allAreas = false): User
    {
        return User::factory()->create(['area_id' => $allAreas ? null : $this->area->id, 'role' => $role]);
    }

    private function port(int $number): OdpPort
    {
        return $this->odp->ports()->where('number', $number)->firstOrFail();
    }

    private function customerOnPort(int $number, array $attributes): Customer
    {
        $customer = Customer::create(['area_id' => $this->area->id, ...$attributes]);
        $this->port($number)->update(['status' => PortStatus::Terpakai, 'customer_id' => $customer->id]);

        return $customer;
    }

    public function test_only_administrators_open_the_page()
    {
        $this->actingAs($this->user(Role::SuperAdmin, true))->get('/admin/ticketing')->assertOk();
        $this->actingAs($this->user(Role::Helpdesk, true))->get('/admin/ticketing')->assertOk();
        $this->actingAs($this->user(Role::AdminArea))->get('/admin/ticketing')->assertForbidden();
        $this->actingAs($this->user(Role::Teknisi))->get('/admin/ticketing')->assertForbidden();
    }

    public function test_the_api_documentation_is_for_administrators_and_never_shows_the_token()
    {
        config(['services.fibermap_api.token' => 'rahasia-sekali']);

        $this->actingAs($this->user(Role::Helpdesk, true))->get('/admin/api-docs')
            ->assertOk()
            ->assertDontSee('rahasia-sekali')
            ->assertInertia(fn (Assert $page) => $page->component('admin/ApiDocs')->where('tokenConfigured', true));
        $this->actingAs($this->user(Role::Teknisi))->get('/admin/api-docs')->assertForbidden();
    }

    public function test_the_page_lists_unlinked_customers_and_differences()
    {
        TicketingCustomer::factory()->create(['ticketing_id' => 'T-1', 'lat' => -7.0, 'lng' => 109.7, 'network' => ['odp' => 'ODP-07', 'odp_port' => 1]]);
        TicketingCustomer::factory()->create(['ticketing_id' => 'T-2', 'lat' => -7.0, 'lng' => 109.7, 'network' => ['odp' => 'ODP-99', 'odp_port' => 5]]);
        TicketingCustomer::factory()->create(['ticketing_id' => 'T-3']);
        $this->customerOnPort(1, ['customer_code' => 'T-1', 'name' => 'Sama', 'lat' => -7.0, 'lng' => 109.7]);
        $this->customerOnPort(2, ['customer_code' => 'T-2', 'name' => 'Beda', 'lat' => -7.01, 'lng' => 109.7]);
        $this->customerOnPort(3, ['customer_code' => 'LAMA-1', 'name' => 'Belum']);
        $admin = $this->user(Role::SuperAdmin, true);

        $this->actingAs($admin)->get('/admin/ticketing')->assertInertia(fn (Assert $page) => $page
            ->component('admin/Ticketing')
            ->where('summary', ['ticketing' => 3, 'customers' => 3, 'linked' => 2, 'unlinked' => 1, 'not_installed' => 1, 'devices' => 0])
            ->has('rows.data', 1)
            ->where('rows.data.0.name', 'Belum'));

        $this->get('/admin/ticketing?tab=beda-lokasi')->assertInertia(fn (Assert $page) => $page
            ->has('rows.data', 1)
            ->where('rows.data.0.name', 'Beda')
            ->where('rows.data.0.distance_m', fn ($m) => $m > 1000));

        $this->get('/admin/ticketing?tab=beda-odp')->assertInertia(fn (Assert $page) => $page
            ->has('rows.data', 1)
            ->where('rows.data.0.odp', 'ODP-07')
            ->where('rows.data.0.port', 2)
            ->where('rows.data.0.ticketing_odp', 'ODP-99'));

        $this->get('/admin/ticketing?tab=belum-dipasang')->assertInertia(fn (Assert $page) => $page
            ->has('rows.data', 1)
            ->where('rows.data.0.ticketing_id', 'T-3'));
    }

    public function test_linking_takes_the_code_and_master_fields_but_keeps_the_network()
    {
        $ticketing = TicketingCustomer::factory()->create(['ticketing_id' => '2013.0599', 'name' => 'Budi Santoso', 'phone' => '6281', 'address' => 'Doro']);
        $customer = $this->customerOnPort(4, ['customer_code' => 'LAMA', 'name' => 'budi', 'package' => '20 Mbps', 'lat' => -7.05, 'lng' => 109.71]);

        $this->actingAs($this->user(Role::SuperAdmin, true))
            ->post('/admin/ticketing/link', ['customer_id' => $customer->id, 'ticketing_id' => '2013.0599'])
            ->assertSessionHas('notice');

        $customer->refresh();
        $this->assertSame(['2013.0599', 'Budi Santoso', '6281', 'Doro'], [$customer->customer_code, $customer->name, $customer->phone, $customer->address]);
        $this->assertSame(['20 Mbps', -7.05, 4], [$customer->package, $customer->lat, $customer->port->number]);
        $this->assertNotEquals($ticketing->lat, $customer->lat);

        // Already linked, and a Ticketing id used once cannot be taken again.
        $other = $this->customerOnPort(5, ['name' => 'Lain']);
        $this->post('/admin/ticketing/link', ['customer_id' => $customer->id, 'ticketing_id' => '2013.0599'])->assertSessionHasErrors('ticketing_id');
        $this->post('/admin/ticketing/link', ['customer_id' => $other->id, 'ticketing_id' => '2013.0599'])->assertSessionHasErrors('ticketing_id');
    }

    public function test_the_sn_tab_lists_serials_the_sync_leaves_alone_and_linking_fills_an_empty_one()
    {
        TicketingCustomer::factory()->create(['ticketing_id' => 'T-1']);
        TicketingCustomer::factory()->create(['ticketing_id' => 'T-2']);
        TicketingCustomer::factory()->create(['ticketing_id' => 'T-3']);
        $device = fn (string $sn, string $customer, bool $installed = true) => TicketingDevice::create([
            'serial_number' => $sn, 'sn_key' => OntSerial::key($sn), 'ticketing_customer_id' => $customer,
            'is_installed' => $installed, 'item_name' => 'MODEM ZTE F670L',
        ]);
        $device('ZTEG00000001', 'T-1');
        $device('ZTEG00000002', 'T-2');
        $device('ZTEG00000003', 'T-3');
        $this->customerOnPort(1, ['customer_code' => 'T-1', 'name' => 'Cocok', 'ont_sn' => 'zteg 00000001']);
        $this->customerOnPort(2, ['customer_code' => 'T-2', 'name' => 'Beda', 'ont_sn' => 'ABCD0001']);
        $new = $this->customerOnPort(3, ['customer_code' => 'LAMA', 'name' => 'Baru ditautkan']);
        $admin = $this->user(Role::SuperAdmin, true);

        $this->actingAs($admin)->get('/admin/ticketing?tab=beda-sn')->assertInertia(fn (Assert $page) => $page
            ->where('summary.devices', 3)
            ->has('rows.data', 1)
            ->where('rows.data.0.name', 'Beda')
            ->where('rows.data.0.ont_sn', 'ABCD0001')
            ->where('rows.data.0.reason', 'beda')
            ->where('rows.data.0.devices.0.serial_number', 'ZTEG00000002'));

        $this->post('/admin/ticketing/link', ['customer_id' => $new->id, 'ticketing_id' => 'T-3'])->assertSessionHas('notice');
        $this->assertSame('ZTEG00000003', $new->fresh()->ont_sn);
    }

    public function test_the_port_form_search_lists_unlinked_ticketing_customers_for_field_staff_only()
    {
        TicketingCustomer::factory()->create(['ticketing_id' => 'T-1', 'name' => 'Rika Contoh']);
        TicketingCustomer::factory()->create(['ticketing_id' => 'T-2', 'name' => 'Rika Terpasang']);
        $this->customerOnPort(1, ['customer_code' => 'T-2', 'name' => 'Rika Terpasang']);

        $this->actingAs($this->user(Role::Teknisi))
            ->getJson('/ticketing-customers?q=rika')
            ->assertOk()
            ->assertJsonPath('customers.*.ticketing_id', ['T-1']);

        // "%" is a literal, not a wildcard.
        $this->getJson('/ticketing-customers?q=%25')->assertJsonPath('customers', []);

        $this->actingAs($this->user(Role::Sales))->getJson('/ticketing-customers?q=rika')->assertForbidden();
        $this->actingAs($this->user(Role::Viewer))->getJson('/ticketing-customers?q=rika')->assertForbidden();
    }

    public function test_master_fields_of_linked_customers_cannot_be_changed_in_fibermap()
    {
        TicketingCustomer::factory()->create(['ticketing_id' => 'T-1', 'name' => 'Asli', 'phone' => '6281', 'address' => 'Doro']);
        $customer = $this->customerOnPort(1, ['customer_code' => 'T-1', 'name' => 'Asli', 'phone' => '6281', 'address' => 'Doro']);

        $this->actingAs($this->user(Role::AdminArea))->patch("/customers/{$customer->id}", [
            'name' => 'Diubah', 'customer_code' => 'BARU', 'phone' => '000', 'address' => 'Lain', 'package' => '50 Mbps', 'ont_sn' => 'SN-9',
        ])->assertSessionHasNoErrors();

        $customer->refresh();
        $this->assertSame(['T-1', 'Asli', '6281', 'Doro'], [$customer->customer_code, $customer->name, $customer->phone, $customer->address]);
        $this->assertSame(['50 Mbps', 'SN-9'], [$customer->package, $customer->ont_sn]);

        $this->getJson("/customers/{$customer->id}")->assertJsonPath('customer.ticketing.network', null)->assertJsonStructure(['customer' => ['ticketing' => ['synced_at']]]);
    }

    public function test_choosing_a_ticketing_customer_on_a_port_fills_its_data_through_approval()
    {
        TicketingCustomer::factory()->create(['ticketing_id' => 'T-5', 'name' => 'Dari Ticketing', 'phone' => '6285', 'address' => 'Jl. Asli', 'lat' => -7.06, 'lng' => 109.72]);
        $teknisi = $this->user(Role::Teknisi);
        $admin = $this->user(Role::AdminArea);
        $port = $this->port(6);

        // The browser sends the chosen code; typed-over master fields are replaced by Ticketing's on the server.
        $this->actingAs($teknisi)->patch("/ports/{$port->id}", [
            'status' => 'terpakai',
            'customer' => ['customer_code' => 'T-5', 'name' => 'Diketik', 'phone' => '1', 'address' => 'x', 'package' => '10 Mbps'],
        ])->assertSessionHas('notice');
        $this->assertNull($port->fresh()->customer_id);

        $this->post('/drafts/submit', ['note' => null])->assertSessionHas('notice');
        $batch = ChangeBatch::latest('id')->firstOrFail();
        $this->actingAs($admin)->post("/approvals/{$batch->id}/approve")->assertSessionHas('notice');

        $customer = $port->fresh()->customer;
        $this->assertSame(['T-5', 'Dari Ticketing', '6285', 'Jl. Asli', '10 Mbps'], [
            $customer->customer_code, $customer->name, $customer->phone, $customer->address, $customer->package,
        ]);
        // No location typed: Ticketing's fills it.
        $this->assertSame([-7.06, 109.72], [$customer->lat, $customer->lng]);
    }
}
