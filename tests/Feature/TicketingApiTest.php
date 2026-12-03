<?php

namespace Tests\Feature;

use App\Exceptions\TicketingApiException;
use App\Services\TicketingApi;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class TicketingApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.ticketing.url' => 'https://ticketing.test/api/v1', 'services.ticketing.token' => 'rahasia']);
        Http::preventStrayRequests();
        Sleep::fake();
    }

    public function test_every_page_is_fetched_with_the_token()
    {
        Http::fake([
            '*/customers?page=1*' => Http::response(['data' => [['id' => '1', 'name' => 'A']], 'meta' => ['page' => 1, 'last_page' => 2]]),
            '*/customers?page=2*' => Http::response(['data' => [['id' => '2', 'name' => 'B']], 'meta' => ['page' => 2, 'last_page' => 2]]),
        ]);

        $ids = array_column(iterator_to_array(app(TicketingApi::class)->eachCustomer('2026-12-01T08:00:00'), false), 'id');

        $this->assertSame(['1', '2'], $ids);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => $r->header('Authorization') === ['Bearer rahasia']
            && str_contains(urldecode($r->url()), 'per_page=500&updated_since=2026-12-01T08:00:00'));
    }

    public function test_a_missing_token_never_calls_the_api()
    {
        config(['services.ticketing.token' => null]);

        $this->assertFalse(app(TicketingApi::class)->configured());
        $this->expectException(TicketingApiException::class);
        app(TicketingApi::class)->customers();
    }

    public function test_an_invalid_token_says_so()
    {
        Http::fake(['*' => Http::response(['message' => 'Unauthenticated.'], 401)]);

        try {
            app(TicketingApi::class)->customers();
            $this->fail('Expected an exception');
        } catch (TicketingApiException $e) {
            $this->assertSame(401, $e->status);
            $this->assertStringContainsString('Token API Ticketing tidak valid', $e->getMessage());
        }
    }

    public function test_too_many_requests_waits_and_retries_once()
    {
        Http::fake(['*' => Http::sequence()
            ->push(['message' => 'Too Many Attempts.'], 429, ['Retry-After' => '3'])
            ->push(['data' => [], 'meta' => ['last_page' => 1]])]);

        $this->assertSame([], app(TicketingApi::class)->customers()['data']);
        Http::assertSentCount(2);
        Sleep::assertSlept(fn ($duration) => (int) $duration->totalSeconds === 3);
    }

    public function test_a_response_without_data_is_an_error()
    {
        Http::fake(['*' => Http::response('<html>login</html>', 200)]);

        $this->expectException(TicketingApiException::class);
        app(TicketingApi::class)->customers();
    }
}
