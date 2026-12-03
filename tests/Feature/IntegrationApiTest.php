<?php

namespace Tests\Feature;

use App\Enums\PortStatus;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Odc;
use App\Models\Odp;
use App\Models\Olt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IntegrationApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'token-uji-ticketing';

    private Odp $odp;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.fibermap_api.token' => self::TOKEN, 'odp.routing.url' => null]);
        Http::preventStrayRequests();

        $area = Area::factory()->create(['code' => 'DRO', 'name' => 'POP Doro']);
        $olt = Olt::create(['area_id' => $area->id, 'code' => 'OLT-DRO-1', 'name' => 'OLT Doro', 'pon_ports' => 8]);
        $pon = $olt->ports()->create(['slot' => 1, 'port' => 3]);
        $odc = Odc::factory()->for($area)->create(['code' => 'MS-01', 'splitter_ratio' => '1:8', 'olt_port_id' => $pon->id]);
        $this->odp = Odp::factory()->for($area)->create([
            'code' => 'DRO-ODP-05', 'odc_id' => $odc->id, 'odc_port' => 3, 'capacity' => 8, 'splitter_ratio' => '1:8', 'lat' => -7.012, 'lng' => 109.654,
        ]);
        $this->customer = Customer::create([
            'area_id' => $area->id, 'customer_code' => '2013.0599', 'name' => 'Budi', 'phone' => '0812',
            'lat' => -7.0123456, 'lng' => 109.654321, 'ont_sn' => 'ZTEGC1234567', 'package' => '20 Mbps',
        ]);
        $this->odp->ports()->where('number', 4)->update(['status' => PortStatus::Terpakai, 'customer_id' => $this->customer->id]);
    }

    private function api(): static
    {
        return $this->withToken(self::TOKEN);
    }

    public function test_the_api_needs_the_token()
    {
        $this->getJson('/api/v1/customers/2013.0599/network')->assertUnauthorized();
        $this->withToken('salah')->getJson('/api/v1/customers/2013.0599/network')->assertUnauthorized();

        // No token configured: closed, even for an empty Bearer.
        config(['services.fibermap_api.token' => null]);
        $this->withToken('')->getJson('/api/v1/customers/2013.0599/network')->assertUnauthorized();
    }

    public function test_a_customers_network_path_without_personal_data()
    {
        $json = $this->api()->getJson('/api/v1/customers/2013.0599/network')->assertOk()->json();

        $this->assertSame('2013.0599', $json['customer_code']);
        $this->assertSame(['code' => 'DRO', 'name' => 'POP Doro'], $json['pop']);
        $this->assertSame(['code' => 'OLT-DRO-1', 'pon' => '1/3'], $json['olt']);
        $this->assertSame(['code' => 'MS-01', 'splitter_ratio' => '1:8', 'port' => 3], $json['odc']);
        $this->assertSame(['DRO-ODP-05', 4, 1, 8], [$json['odp']['code'], $json['odp']['port'], $json['odp']['used_ports'], $json['odp']['capacity']]);
        $this->assertSame('ZTEGC1234567', $json['ont_sn']);
        $this->assertNull($json['drop_cable']);
        // Ticketing owns these.
        $this->assertArrayNotHasKey('name', $json);
        $this->assertArrayNotHasKey('phone', $json);
    }

    public function test_unknown_or_unconnected_customers_are_not_found()
    {
        $this->api()->getJson('/api/v1/customers/TIDAK-ADA/network')->assertNotFound();

        Customer::create(['area_id' => $this->odp->area_id, 'customer_code' => '0123', 'name' => 'Tanpa port']);
        $this->api()->getJson('/api/v1/customers/0123/network')->assertNotFound();
    }

    public function test_the_customers_of_an_odp()
    {
        $json = $this->api()->getJson('/api/v1/odps/DRO-ODP-05/customers')->assertOk()->json();

        $this->assertCount(8, $json['customers']);
        $this->assertSame(['port' => 4, 'customer_code' => '2013.0599', 'port_status' => 'terpakai'], $json['customers'][3]);
        $this->assertSame(['port' => 1, 'customer_code' => null, 'port_status' => 'kosong'], $json['customers'][0]);

        $this->api()->getJson('/api/v1/odps/ODP-LAIN/customers')->assertNotFound();
    }

    public function test_coverage_check()
    {
        $json = $this->api()->getJson('/api/v1/coverage?lat=-7.0125&lng=109.6545')->assertOk()->json();

        $this->assertSame('tercover', $json['status']);
        $this->assertSame('lurus', $json['distance_mode']);
        $this->assertSame('DRO-ODP-05', $json['nearest']['code']);
        $this->assertSame(7, $json['nearest']['free_ports']);

        $this->api()->getJson('/api/v1/coverage?lat=abc&lng=1')->assertUnprocessable();
    }
}
