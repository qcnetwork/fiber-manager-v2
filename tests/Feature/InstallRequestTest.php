<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\InstallRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InstallRequestTest extends TestCase
{
    use RefreshDatabase;

    private const PACKAGE = 'Home 1 (25 Mbps) - Rp 150.000/bln';

    private User $sales;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.qcnet_psb.base_url' => 'https://qcnet.test/api',
            'services.qcnet_psb.user' => 'u',
            'services.qcnet_psb.pass' => 'p',
            'inertia.testing.ensure_pages_exist' => false,
            'inertia.ssr.enabled' => false,
        ]);
        Cache::flush();
        Http::preventStrayRequests();
        $this->sales = User::factory()->create(['role' => Role::Sales, 'area_id' => null, 'name' => 'Budi']);
    }

    private function fakeQcnet(array $extra = []): void
    {
        Http::fake($extra + [
            '*/psb/login' => Http::response(['token' => 't', 'expires_at' => time() + 86400]),
            '*/public/pricing' => Http::response([['id' => 1, 'name' => 'Home 1', 'price' => 150000, 'speed' => '25 Mbps', 'category' => 'Home']]),
            '*/psb/register' => Http::response(['data' => ['id' => 42]]),
            '*/psb/registrations' => Http::response([]),
        ]);
    }

    private function payload(array $over = []): array
    {
        return $over + [
            'name' => 'Siti Aminah',
            'phone_wa' => '081234567890',
            'address' => 'Jl. Mawar 1',
            'package' => '1',
            'lat' => -6.2,
            'lng' => 106.8,
            'photo' => UploadedFile::fake()->image('rumah.jpg'),
        ];
    }

    private function submit(array $over = [])
    {
        return $this->actingAs($this->sales)->post(route('install-requests.store'), $this->payload($over));
    }

    private function registerRequests(): array
    {
        return Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/psb/register'))->values()->all();
    }

    private function sentField(string $field): ?string
    {
        $req = $this->registerRequests()[0][0];
        foreach ($req->data() as $part) {
            if ($part['name'] === $field) {
                return $part['contents'];
            }
        }

        return null;
    }

    public function test_sales_can_open_form_with_packages()
    {
        $this->fakeQcnet();

        $this->actingAs($this->sales)->get(route('install-requests.create'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('InstallRequestForm')
                ->where('packages.0.label', self::PACKAGE)
                ->where('configured', true)
                ->where('submitterName', 'Budi'));
    }

    public function test_form_reads_coordinates_from_query()
    {
        $this->fakeQcnet();

        $this->actingAs($this->sales)->get(route('install-requests.create', ['lat' => '-6.2', 'lng' => '106.8']))
            ->assertInertia(fn ($page) => $page->where('initial', ['lat' => -6.2, 'lng' => 106.8]));
        $this->actingAs($this->sales)->get(route('install-requests.create', ['lat' => 'abc', 'lng' => '1']))
            ->assertInertia(fn ($page) => $page->where('initial', ['lat' => null, 'lng' => null]));
    }

    public function test_form_shows_not_configured()
    {
        config(['services.qcnet_psb.user' => '', 'services.qcnet_psb.pass' => '']);
        $this->fakeQcnet();

        $this->actingAs($this->sales)->get(route('install-requests.create'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('configured', false));
    }

    public function test_form_survives_pricing_outage()
    {
        $this->fakeQcnet(['*/public/pricing' => Http::response('', 503)]);

        $this->actingAs($this->sales)->get(route('install-requests.create'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('packages', [])->whereNot('pricingError', null));
    }

    public function test_store_sends_and_saves()
    {
        $this->fakeQcnet();

        $this->submit(['note' => 'rumah pojok'])->assertRedirect(route('install-requests.index'));

        $this->assertDatabaseHas('install_requests', [
            'qcnet_id' => 42, 'user_id' => $this->sales->id, 'submitted_by_name' => 'Budi', 'package_name' => self::PACKAGE,
        ]);
        $this->assertSame('Budi — rumah pojok', $this->sentField('keterangan_teknisi'));
        $this->assertSame(self::PACKAGE, $this->sentField('package_name'));
    }

    public function test_keterangan_is_name_only_without_note()
    {
        $this->fakeQcnet();

        $this->submit(['note' => ''])->assertRedirect(route('install-requests.index'));

        $this->assertSame('Budi', $this->sentField('keterangan_teknisi'));
    }

    public function test_custom_package()
    {
        $this->fakeQcnet();

        $this->submit(['package' => 'custom', 'custom_mbps' => 50, 'custom_price' => 300000])->assertRedirect(route('install-requests.index'));

        $this->assertSame('Paket Custom (50 Mbps) - Rp 300.000/bln', $this->sentField('package_name'));
    }

    public function test_unknown_package_rejected()
    {
        $this->fakeQcnet();

        $this->submit(['package' => '99'])->assertSessionHasErrors('package');

        $this->assertCount(0, $this->registerRequests());
    }

    public function test_validation_errors()
    {
        $this->fakeQcnet();

        $this->actingAs($this->sales)->post(route('install-requests.store'), [
            'phone_wa' => '081234567890', 'address' => 'x', 'package' => '1', 'lng' => 106.8,
        ])->assertSessionHasErrors(['photo', 'name', 'lat']);

        $this->assertCount(0, $this->registerRequests());
    }

    public function test_uncertain_failure_links_existing_record()
    {
        $this->fakeQcnet([
            '*/psb/register' => Http::response('', 500),
            '*/psb/registrations' => Http::response([['id' => 77, 'name' => 'siti aminah ', 'phone_wa' => '0812-3456-7890']]),
        ]);

        $this->submit()->assertRedirect(route('install-requests.index'));

        $this->assertDatabaseHas('install_requests', ['qcnet_id' => 77, 'user_id' => $this->sales->id]);
    }

    public function test_uncertain_failure_without_match_shows_warning()
    {
        $this->fakeQcnet(['*/psb/register' => Http::response('', 500)]);

        $this->submit()->assertSessionHasErrors(['submit' => 'Status pengiriman tidak pasti. Cek ke helpdesk sebelum mengirim ulang supaya tidak dobel.']);

        $this->assertDatabaseCount('install_requests', 0);
    }

    public function test_uncertain_match_skips_ids_already_saved()
    {
        InstallRequest::factory()->create(['qcnet_id' => 77]);
        $this->fakeQcnet([
            '*/psb/register' => Http::response('', 500),
            '*/psb/registrations' => Http::response([['id' => 77, 'name' => 'Siti Aminah', 'phone_wa' => '081234567890']]),
        ]);

        $this->submit()->assertSessionHasErrors('submit');

        $this->assertDatabaseCount('install_requests', 1);
    }

    public function test_missing_id_in_response_is_uncertain()
    {
        $this->fakeQcnet(['*/psb/register' => Http::response(['data' => []])]);

        $this->submit()->assertSessionHasErrors('submit');

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/psb/registrations'));
        $this->assertDatabaseCount('install_requests', 0);
    }

    public function test_uncertain_match_ignores_rows_without_id()
    {
        $this->fakeQcnet([
            '*/psb/register' => Http::response('', 500),
            '*/psb/registrations' => Http::response([['name' => 'Siti Aminah', 'phone_wa' => '081234567890']]),
        ]);

        $this->submit()->assertSessionHasErrors('submit');

        $this->assertDatabaseCount('install_requests', 0);
    }

    public function test_phone_without_digits_rejected()
    {
        $this->fakeQcnet();

        $this->submit(['phone_wa' => '--------'])->assertSessionHasErrors('phone_wa');

        $this->assertCount(0, $this->registerRequests());
    }

    public function test_client_error_shown_without_lookup()
    {
        $this->fakeQcnet(['*/psb/register' => Http::response(['error' => 'Foto harus berformat jpg'], 400)]);

        $this->submit()->assertSessionHasErrors(['submit' => 'Foto harus berformat jpg']);

        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/psb/registrations'));
    }

    public function test_stale_custom_fields_ignored_for_regular_package()
    {
        $this->fakeQcnet();

        $this->submit(['custom_mbps' => 0, 'custom_price' => ''])->assertRedirect(route('install-requests.index'));

        $this->assertCount(1, $this->registerRequests());
        $this->assertDatabaseHas('install_requests', ['qcnet_id' => 42, 'package_name' => self::PACKAGE]);
    }

    public function test_local_insert_failure_after_register_shows_warning()
    {
        $this->fakeQcnet();
        InstallRequest::create([
            'user_id' => $this->sales->id, 'submitted_by_name' => 'Budi', 'qcnet_id' => 42, 'name' => 'x',
            'phone_wa' => '1', 'address' => 'x', 'package_name' => 'x', 'lat' => 0, 'lng' => 0,
        ]);

        $this->submit()->assertSessionHasErrors(['submit' => 'Request #42 sudah terkirim ke QCNet tetapi gagal disimpan di FiberMap. Jangan kirim ulang, hubungi admin.']);

        $this->assertCount(1, $this->registerRequests());
        $this->assertDatabaseCount('install_requests', 1);
    }

    public function test_definite_failure_releases_lock_for_retry()
    {
        $this->fakeQcnet(['*/psb/register' => Http::response(['error' => 'Foto harus berformat jpg'], 400)]);

        $this->submit()->assertSessionHasErrors('submit');
        $this->submit()->assertSessionHasErrors(['submit' => 'Foto harus berformat jpg']);

        $this->assertCount(2, $this->registerRequests());
    }

    public function test_double_submit_blocked()
    {
        $this->fakeQcnet();

        $this->submit()->assertRedirect(route('install-requests.index'));
        $this->submit()->assertSessionHasErrors('submit');

        $this->assertCount(1, $this->registerRequests());
    }
}
