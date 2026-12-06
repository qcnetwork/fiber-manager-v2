<?php

namespace Tests\Feature;

use App\Enums\PortStatus;
use App\Enums\Role;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Odp;
use App\Models\User;
use App\Services\LiveTickets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class LiveTicketsTest extends TestCase
{
    use RefreshDatabase;

    private Area $area;

    private Area $otherArea;

    private Odp $odp;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.ticketing.url' => 'https://ticketing.test/api/v1', 'services.ticketing.token' => 'rahasia']);
        Http::preventStrayRequests();
        Sleep::fake();
        Cache::flush();

        $this->area = Area::factory()->create();
        $this->otherArea = Area::factory()->create();
        $this->odp = Odp::factory()->for($this->area)->create(['code' => 'ODP-07', 'lat' => -7.05, 'lng' => 109.71]);
    }

    private function ticket(array $overrides = []): array
    {
        return [
            'number' => 'TCK-20261205-0001',
            'kind' => 'GANGGUAN',
            'status' => 'PERBAIKAN',
            'status_label' => 'Perbaikan (Teknisi)',
            'is_open' => true,
            'priority' => 'TINGGI',
            'category' => 'LOS Merah',
            'complaint' => 'Internet mati',
            'customer' => ['id' => 'T-1', 'name' => 'Rika', 'phone' => '6281', 'address' => 'Doro', 'latitude' => -7.0, 'longitude' => 109.7],
            'installation' => null,
            'incident' => null,
            'helpdesk' => 'Andi',
            'technicians' => ['Budi'],
            'created_at' => '2026-12-05T08:00:00+07:00',
            'updated_at' => '2026-12-05T09:00:00+07:00',
            ...$overrides,
        ];
    }

    private function fakeApi(array $tickets, array $incidents = []): void
    {
        Http::fake([
            '*/tickets*' => Http::response(['data' => $tickets, 'meta' => ['last_page' => 1]]),
            '*/incidents*' => Http::response(['data' => $incidents, 'meta' => ['last_page' => 1]]),
        ]);
    }

    private function user(Role $role, bool $allAreas = false): User
    {
        return User::factory()->create(['area_id' => $allAreas ? null : $this->area->id, 'role' => $role]);
    }

    private function customerOnPort(int $number, array $attributes): Customer
    {
        $customer = Customer::create(['area_id' => $this->area->id, ...$attributes]);
        $this->odp->ports()->where('number', $number)->update(['status' => PortStatus::Terpakai, 'customer_id' => $customer->id]);

        return $customer;
    }

    public function test_the_api_is_asked_at_most_once_a_minute()
    {
        $this->fakeApi([$this->ticket()]);
        $this->actingAs($this->user(Role::Helpdesk, true));

        $this->getJson('/map/tickets')->assertOk()->assertJsonCount(1, 'tickets');
        $this->getJson('/map/tickets')->assertOk();
        Http::assertSentCount(2); // tickets + incidents, once

        $this->travel(61)->seconds();
        $this->getJson('/map/tickets')->assertOk();
        Http::assertSentCount(4);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/tickets?open=1'));
    }

    public function test_statuses_map_to_who_handles_the_ticket()
    {
        $this->assertSame('cs', LiveTickets::stage('PROSES_CS'));
        $this->assertSame('noc', LiveTickets::stage('HELPDESK_CEK'));
        $this->assertSame('teknisi', LiveTickets::stage('PSB_PEMASANGAN'));
        $this->assertSame('pending', LiveTickets::stage('PENDING'));
        $this->assertSame('lain', LiveTickets::stage('STATUS_BARU'));

        $this->fakeApi([
            $this->ticket(['status' => 'ANTRIAN_TEKNISI']),
            $this->ticket(['number' => 'X-2', 'status' => 'STATUS_BARU', 'customer' => 'rusak']),
            ['number' => '', 'status' => 'PROSES_CS'],
        ]);

        $this->actingAs($this->user(Role::Helpdesk, true))->getJson('/map/tickets')
            ->assertJsonCount(2, 'tickets')
            ->assertJsonPath('tickets.0.stage', 'teknisi')
            ->assertJsonPath('tickets.0.queued', true)
            ->assertJsonPath('tickets.1.stage', 'lain')
            ->assertJsonPath('tickets.1.lat', null);
    }

    public function test_a_crew_is_on_site_once_it_started_the_repair()
    {
        $this->fakeApi([
            $this->ticket(['number' => 'ON', 'status' => 'PERBAIKAN', 'repair_started_at' => '2026-12-05T15:35:13+07:00']),
            $this->ticket(['number' => 'ASSIGNED', 'status' => 'PERBAIKAN', 'repair_started_at' => null]),
            // Repair reported done: the crew has left.
            $this->ticket(['number' => 'DONE', 'status' => 'MENUNGGU_KONFIRMASI', 'repair_started_at' => '2026-12-05T15:00:00+07:00']),
            $this->ticket(['number' => 'PSB', 'kind' => 'PSB', 'status' => 'PSB_PEMASANGAN', 'repair_started_at' => '2026-12-05T16:00:00+07:00']),
        ], [['number' => 'GMS-1', 'title' => 'FO putus', 'status' => 'PERBAIKAN', 'repair_started_at' => '2026-12-05T10:00:00+07:00']]);

        $response = $this->actingAs($this->user(Role::Helpdesk, true))->getJson('/map/tickets');

        $this->assertSame(
            ['ON' => true, 'ASSIGNED' => false, 'DONE' => false, 'PSB' => true],
            collect($response->json('tickets'))->pluck('on_site', 'number')->all(),
        );
        $response->assertJsonPath('tickets.0.on_site_since', '2026-12-05T15:35:13+07:00')
            ->assertJsonPath('tickets.2.on_site_since', null)
            ->assertJsonPath('incidents.0.on_site', true);
    }

    public function test_a_linked_ticket_uses_the_fibermap_point_odp_and_port()
    {
        $customer = $this->customerOnPort(3, ['customer_code' => 'T-1', 'name' => 'Rika', 'lat' => -7.06, 'lng' => 109.72]);
        $this->fakeApi([$this->ticket()]);

        $this->actingAs($this->user(Role::Helpdesk, true))->getJson('/map/tickets')
            ->assertJsonPath('tickets.0.customer_id', $customer->id)
            ->assertJsonPath('tickets.0.lat', -7.06)
            ->assertJsonPath('tickets.0.lng', 109.72)
            ->assertJsonPath('tickets.0.odp', 'ODP-07')
            ->assertJsonPath('tickets.0.port', 3);
    }

    public function test_a_gamas_sits_in_the_middle_of_its_tickets()
    {
        $this->fakeApi([
            $this->ticket(['number' => 'A', 'incident' => 'GMS-1', 'customer' => ['id' => 'x', 'name' => 'A', 'latitude' => -7.0, 'longitude' => 109.0]]),
            $this->ticket(['number' => 'B', 'incident' => 'GMS-1', 'customer' => ['id' => 'y', 'name' => 'B', 'latitude' => -7.2, 'longitude' => 109.2]]),
        ], [['number' => 'GMS-1', 'title' => 'FO putus', 'status' => 'PERBAIKAN', 'ticket_count' => 2]]);

        $this->actingAs($this->user(Role::Helpdesk, true))->getJson('/map/tickets')
            ->assertJsonPath('incidents.0.tickets', ['A', 'B'])
            ->assertJsonPath('incidents.0.lat', -7.1)
            ->assertJsonPath('incidents.0.lng', 109.1);
    }

    public function test_area_users_see_their_area_and_tickets_of_unknown_area()
    {
        $this->customerOnPort(1, ['customer_code' => 'MINE', 'name' => 'Di area saya']);
        $theirs = Odp::factory()->for($this->otherArea)->create(['code' => 'ODP-LAIN']);
        $other = Customer::create(['area_id' => $this->otherArea->id, 'customer_code' => 'THEIRS', 'name' => 'Area lain']);
        $theirs->ports()->where('number', 1)->update(['status' => PortStatus::Terpakai, 'customer_id' => $other->id]);

        $this->fakeApi([
            $this->ticket(['number' => 'MINE', 'customer' => ['id' => 'MINE', 'name' => 'a']]),
            $this->ticket(['number' => 'THEIRS', 'customer' => ['id' => 'THEIRS', 'name' => 'b']]),
            $this->ticket(['number' => 'PSB-ODP', 'kind' => 'PSB', 'customer' => ['id' => 'NEW', 'name' => 'c'], 'installation' => ['odp' => 'ODP-LAIN']]),
            $this->ticket(['number' => 'UNKNOWN', 'customer' => ['id' => 'NOBODY', 'name' => 'd']]),
        ]);

        $numbers = fn ($response) => collect($response->json('tickets'))->pluck('number')->sort()->values()->all();

        $this->assertSame(['MINE', 'UNKNOWN'], $numbers($this->actingAs($this->user(Role::Teknisi))->getJson('/map/tickets')));
        $this->assertSame(['MINE', 'PSB-ODP', 'THEIRS', 'UNKNOWN'], $numbers($this->actingAs($this->user(Role::Helpdesk, true))->getJson('/map/tickets')));
    }

    public function test_an_odp_with_several_open_gangguan_tickets_is_flagged()
    {
        $this->customerOnPort(1, ['customer_code' => 'C1', 'name' => 'a']);
        $this->customerOnPort(2, ['customer_code' => 'C2', 'name' => 'b']);
        $this->fakeApi([
            $this->ticket(['number' => '1', 'customer' => ['id' => 'C1', 'name' => 'a']]),
            $this->ticket(['number' => '2', 'customer' => ['id' => 'C2', 'name' => 'b']]),
        ]);

        $this->actingAs($this->user(Role::Helpdesk, true))->getJson('/map/tickets')
            ->assertJsonPath('odp_alerts', [['odp_id' => $this->odp->id, 'code' => 'ODP-07', 'count' => 2]]);
    }

    public function test_when_ticketing_fails_the_last_data_is_served_as_stale()
    {
        Http::fake([
            '*/tickets*' => Http::sequence()->push(['data' => [$this->ticket()], 'meta' => ['last_page' => 1]])->push(['message' => 'boom'], 500),
            '*/incidents*' => Http::response(['data' => [], 'meta' => ['last_page' => 1]]),
        ]);
        $this->actingAs($this->user(Role::Helpdesk, true));

        $this->getJson('/map/tickets')->assertJsonPath('stale', false);
        $this->travel(61)->seconds();

        $this->getJson('/map/tickets')
            ->assertJsonPath('stale', true)
            ->assertJsonPath('error', 'Server Ticketing error (HTTP 500).')
            ->assertJsonCount(1, 'tickets');
    }

    public function test_nothing_is_asked_without_a_token_and_sales_cannot_look()
    {
        config(['services.ticketing.token' => null]);

        $this->actingAs($this->user(Role::Viewer))->getJson('/map/tickets')
            ->assertOk()
            ->assertJsonPath('configured', false)
            ->assertJsonPath('tickets', []);
        Http::assertNothingSent();

        $this->actingAs($this->user(Role::Sales))->getJson('/map/tickets')->assertForbidden();
    }

    public function test_the_monitoring_page_is_for_staff_only()
    {
        $this->actingAs($this->user(Role::Teknisi))->get('/monitoring')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Monitoring'));
        Http::assertNothingSent(); // the page loads the tickets itself

        $this->actingAs($this->user(Role::Sales))->get('/monitoring')->assertRedirect('/coverage');
    }
}
