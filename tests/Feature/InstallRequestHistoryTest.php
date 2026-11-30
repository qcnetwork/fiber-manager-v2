<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\InstallRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InstallRequestHistoryTest extends TestCase
{
    use RefreshDatabase;

    private User $budi;

    private User $ani;

    private bool $faked = false;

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
        Http::preventStrayRequests();
        $this->budi = User::factory()->create(['role' => Role::Sales, 'area_id' => null, 'name' => 'Budi']);
        $this->ani = User::factory()->create(['role' => Role::Sales, 'area_id' => null, 'name' => 'Ani']);
    }

    private function fakeQcnet($registrations): void
    {
        Http::fake([
            '*/psb/login' => Http::response(['token' => 't', 'expires_at' => time() + 86400]),
            '*/psb/registrations' => $registrations,
        ]);
        $this->faked = true;
    }

    private function seedRows(): void
    {
        InstallRequest::factory()->count(2)->create(['user_id' => $this->budi->id]);
        InstallRequest::factory()->create(['user_id' => $this->ani->id]);
    }

    private function index(User $user, array $query = [])
    {
        $this->faked || $this->fakeQcnet(Http::response([]));

        return $this->actingAs($user)->get(route('install-requests.index', $query));
    }

    public function test_user_sees_only_own_requests()
    {
        $this->seedRows();

        $this->index($this->budi)->assertOk()->assertInertia(fn ($page) => $page
            ->has('requests.data', 2)->where('showSubmitter', false)->where('users', []));
    }

    public function test_admin_sees_all_with_submitter_filter()
    {
        $this->seedRows();
        $helpdesk = User::factory()->create(['role' => Role::Helpdesk, 'area_id' => null]);

        $this->index($helpdesk)->assertInertia(fn ($page) => $page
            ->where('requests.total', 3)->where('showSubmitter', true)->has('users'));
        $this->index($helpdesk, ['user_id' => $this->ani->id])
            ->assertInertia(fn ($page) => $page->where('requests.total', 1));
    }

    public function test_non_admin_user_id_filter_ignored()
    {
        $this->seedRows();

        $this->index($this->budi, ['user_id' => $this->ani->id])
            ->assertInertia(fn ($page) => $page->where('requests.total', 2));
    }

    public function test_search_by_name_or_phone()
    {
        InstallRequest::factory()->create(['user_id' => $this->budi->id, 'name' => 'Andi', 'phone_wa' => '081200000000']);
        InstallRequest::factory()->create(['user_id' => $this->budi->id, 'name' => 'Siti', 'phone_wa' => '085500000000']);

        $this->index($this->budi, ['q' => '0812'])
            ->assertInertia(fn ($page) => $page->where('requests.total', 1)->where('requests.data.0.name', 'Andi'));
        $this->index($this->budi, ['q' => 'siti'])
            ->assertInertia(fn ($page) => $page->where('requests.total', 1)->where('requests.data.0.name', 'Siti'));
    }

    public function test_pagination_20_per_page_with_query_string()
    {
        InstallRequest::factory()->count(25)->create(['user_id' => $this->budi->id, 'name' => 'x']);
        $maxId = InstallRequest::max('id');

        $this->index($this->budi)->assertInertia(fn ($page) => $page
            ->has('requests.data', 20)->where('requests.data.0.id', $maxId));
        $this->index($this->budi, ['page' => 2])->assertInertia(fn ($page) => $page->has('requests.data', 5));
        $this->index($this->budi, ['q' => 'x', 'page' => 2])->assertInertia(fn ($page) => $page
            ->where('requests.prev_page_url', fn ($url) => str_contains($url, 'q=x')));
    }

    public function test_status_synced_from_qcnet()
    {
        $row = InstallRequest::factory()->create(['user_id' => $this->budi->id, 'qcnet_id' => 42]);
        $this->fakeQcnet(Http::response([
            ['id' => 42, 'status' => 'Terpasang', 'status_note' => 'ok', 'status_updated_at' => '2026-11-30 10:00:00'],
        ]));

        $this->index($this->budi)->assertInertia(fn ($page) => $page
            ->where('requests.data.0.status', 'Terpasang')->where('syncError', null));

        $this->assertDatabaseHas('install_requests', ['id' => $row->id, 'status' => 'Terpasang', 'status_note' => 'ok']);
    }

    public function test_sync_failure_keeps_local_data()
    {
        InstallRequest::factory()->create(['user_id' => $this->budi->id]);
        $this->fakeQcnet(Http::response('', 503));

        $this->index($this->budi)->assertOk()->assertInertia(fn ($page) => $page
            ->has('requests.data', 1)->whereNot('syncError', null));
    }

    public function test_empty_page_does_not_call_qcnet()
    {
        $this->index($this->budi)->assertOk();

        Http::assertNothingSent();
    }
}
