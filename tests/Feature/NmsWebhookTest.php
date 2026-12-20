<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Http\Controllers\ProvoltWebhookController;
use App\Models\NmsOlt;
use App\Models\Onu;
use App\Models\OnuEvent;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class NmsWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_test';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.provolt.webhook_secret' => self::SECRET]);
        NmsOlt::create(['id' => 1, 'name' => 'olt-kdw']);
    }

    private function send(string $body, ?string $signature = null, ?int $timestamp = null): TestResponse
    {
        $timestamp ??= now()->timestamp;
        $signature ??= 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, self::SECRET);

        return $this->call('POST', '/api/v1/webhooks/provolt', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PROVOLT_EVENT' => 'onu.status_changed',
            'HTTP_X_PROVOLT_TIMESTAMP' => (string) $timestamp,
            'HTTP_X_PROVOLT_SIGNATURE' => $signature,
        ], $body);
    }

    private function delivery(string $id, array $events): string
    {
        return json_encode(['id' => $id, 'type' => 'onu.status_changed', 'created_at' => now()->toIso8601String(), 'events' => $events]);
    }

    private function event(int $from, int $to, string $detectedAt, array $overrides = []): array
    {
        return [
            'olt_id' => 1, 'olt_name' => 'olt-kdw', 'pon_type' => 'gpon', 'pon_port' => '1/2/13', 'onu_id' => 7,
            'serial_number' => 'ZTEGC0FFEE01', 'pppoe_username' => '', 'name' => 'Pelanggan A',
            'from' => ['status' => Onu::statusLabel($from), 'status_code' => $from],
            'to' => ['status' => Onu::statusLabel($to), 'status_code' => $to],
            'rx_power' => -23.4, 'detected_at' => $detectedAt, 'source' => 'watcher',
            ...$overrides,
        ];
    }

    private function onu(): Onu
    {
        return Onu::create([
            'nms_olt_id' => 1, 'pon_port' => '1/2/13', 'onu_number' => 7, 'status' => 'Online', 'status_code' => 4,
            'stable_code' => 4, 'rx_power' => -22.0, 'tx_power' => 2.1,
        ]);
    }

    public function test_the_signature_matches_provolts_documented_test_vector()
    {
        // Provolt's docs: secret whsec_test, timestamp 1733389262, body {"id":"evt_1"}.
        $this->travelTo(Carbon::createFromTimestamp(1733389262));

        $this->send('{"id":"evt_1"}', 'sha256=afb0b7e5925a93b2d22ea48c9bc20c0af6cebb5ed1299f7776b4cdce3cffefeb', 1733389262)
            ->assertOk()
            ->assertJson(['ok' => true]);
        $this->assertNotNull(Setting::get(ProvoltWebhookController::LAST_WEBHOOK_KEY));
    }

    public function test_unsigned_wrongly_signed_or_old_deliveries_are_refused()
    {
        $body = $this->delivery('evt_a', []);

        $this->send($body, 'sha256=salah')->assertUnauthorized();
        $this->send($body, '')->assertUnauthorized();
        $this->send($body, null, now()->subMinutes(6)->timestamp)->assertUnauthorized();
        // A re-encoded body no longer matches its signature.
        $signature = 'sha256='.hash_hmac('sha256', now()->timestamp.'.'.$body, self::SECRET);
        $this->send(json_encode(json_decode($body), JSON_PRETTY_PRINT), $signature)->assertUnauthorized();

        config(['services.provolt.webhook_secret' => null]);
        $this->send($body)->assertNotFound();
        $this->assertNull(Setting::get(ProvoltWebhookController::LAST_WEBHOOK_KEY));
    }

    public function test_a_status_change_is_applied_once()
    {
        $onu = $this->onu();
        $detected = now()->subSeconds(30)->startOfSecond();
        $body = $this->delivery('evt_1', [
            $this->event(4, 2, $detected->toIso8601String()),
            // An ONU the copy does not have yet waits for the next sync.
            $this->event(4, 2, $detected->toIso8601String(), ['onu_id' => 99]),
        ]);

        $this->send($body)->assertOk()->assertJson(['applied' => 1]);

        $onu->refresh();
        $this->assertSame(['LOS', 2, 2], [$onu->status, $onu->status_code, $onu->stable_code]);
        $this->assertTrue($onu->status_changed_at->equalTo($detected));
        // Provolt's rx is stale once the ONU is down; tx is left as it was.
        $this->assertSame([null, 2.1], [$onu->rx_power, $onu->tx_power]);
        $this->assertDatabaseHas('onu_events', ['onu_id' => $onu->id, 'from_code' => 4, 'to_code' => 2, 'source' => 'webhook']);

        // Provolt retries with the same id: acknowledged, not applied again.
        $this->send($body)->assertOk()->assertJson(['duplicate' => true]);
        $this->assertSame(1, OnuEvent::count());
    }

    public function test_a_late_change_older_than_the_copy_is_skipped_and_online_keeps_its_signal()
    {
        $onu = $this->onu();
        $onu->update(['status' => 'LOS', 'status_code' => 2, 'stable_code' => 2, 'status_changed_at' => now()->subMinutes(5)]);

        // Online → LOS seen 10 minutes ago arrives late: the copy already knows a newer change.
        $this->send($this->delivery('evt_old', [$this->event(4, 2, now()->subMinutes(10)->toIso8601String())]))
            ->assertJson(['applied' => 0]);

        $this->send($this->delivery('evt_back', [$this->event(2, 4, now()->toIso8601String(), ['rx_power' => -24.6])]))
            ->assertJson(['applied' => 1]);
        $onu->refresh();
        $this->assertSame([4, -24.6], [$onu->status_code, $onu->rx_power]);
        $this->assertSame(1, OnuEvent::where('source', 'webhook')->count());
    }

    public function test_the_onu_tab_shows_the_webhook_state()
    {
        $user = User::factory()->create(['role' => Role::Helpdesk]);
        $this->actingAs($user)->getJson('/monitoring/onus')->assertJsonPath('webhook', ['enabled' => true, 'last_at' => null]);

        $this->send(json_encode(['id' => 'evt_ping', 'type' => 'ping', 'events' => []]))->assertOk();

        $this->getJson('/monitoring/onus')->assertJsonPath('webhook.enabled', true)->assertJsonPath('webhook.last_at', fn ($v) => $v !== null);
    }
}
