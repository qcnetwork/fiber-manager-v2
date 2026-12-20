<?php

namespace App\Services;

use App\Exceptions\TicketingApiException;
use Composer\CaBundle\CaBundle;
use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * Client for the read-only Ticketing API (https://ticketing.qcnetwork.net/webdocapi).
 * The token stays on the server; it is never sent to the browser.
 */
class TicketingApi
{
    public const PER_PAGE = 500;

    /** Longest wait honoured from a 429 Retry-After, in seconds. */
    private const MAX_RETRY_AFTER = 30;

    public function configured(): bool
    {
        return filled(config('services.ticketing.token'));
    }

    /**
     * One page of customers, optionally only those changed since a moment.
     *
     * @return array{data: list<array<string, mixed>>, last_page: int}
     */
    public function customers(?string $updatedSince = null, int $page = 1): array
    {
        $query = array_filter([
            'page' => $page,
            'per_page' => self::PER_PAGE,
            'updated_since' => $updatedSince,
        ], fn ($v) => $v !== null);

        $response = $this->get('/customers', $query);
        $data = $response->json('data');
        if (! is_array($data)) {
            throw new TicketingApiException('Respons Ticketing tidak berisi data pelanggan.', $response->status());
        }

        return [
            'data' => array_values(array_filter($data, 'is_array')),
            'last_page' => max(1, (int) $response->json('meta.last_page', 1)),
        ];
    }

    /**
     * Every customer (changed since a moment), page by page.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function eachCustomer(?string $updatedSince = null): Generator
    {
        $page = 1;
        do {
            $result = $this->customers($updatedSince, $page);
            yield from $result['data'];
        } while ($page++ < $result['last_page']);
    }

    /**
     * Every SN device at customers, installed and removed (Ticketing never deletes them, it marks them removed),
     * optionally only those changed since a moment.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function eachDevice(?string $updatedSince = null): Generator
    {
        return $this->eachPage('/devices', array_filter(['status' => 'all', 'updated_since' => $updatedSince], fn ($v) => $v !== null));
    }

    /**
     * Every ticket (gangguan and PSB) still in progress.
     *
     * @return list<array<string, mixed>>
     */
    public function openTickets(): array
    {
        return iterator_to_array($this->eachPage('/tickets', ['open' => 1]), false);
    }

    /**
     * Every gamas (mass outage) not yet resolved.
     *
     * @return list<array<string, mixed>>
     */
    public function openIncidents(): array
    {
        return iterator_to_array($this->eachPage('/incidents', ['open' => 1]), false);
    }

    /**
     * Every record of a paginated list endpoint.
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function eachPage(string $path, array $query): Generator
    {
        $page = 1;
        do {
            $response = $this->get($path, [...$query, 'page' => $page, 'per_page' => self::PER_PAGE]);
            $data = $response->json('data');
            if (! is_array($data)) {
                throw new TicketingApiException('Respons Ticketing tidak berisi data.', $response->status());
            }
            yield from array_values(array_filter($data, 'is_array'));
        } while ($page++ < max(1, (int) $response->json('meta.last_page', 1)));
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.ticketing.url'), '/'))
            ->withToken((string) config('services.ticketing.token'))
            ->withOptions(['verify' => CaBundle::getSystemCaRootBundlePath()])
            ->connectTimeout(5)
            ->timeout(20)
            ->acceptJson();
    }

    /** GET with one wait-and-retry on 429 (the API allows 120 requests per minute). */
    private function get(string $path, array $query): Response
    {
        if (! $this->configured()) {
            throw new TicketingApiException('Token API Ticketing belum diatur (TICKETING_API_TOKEN).');
        }

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $response = $this->http()->get($path, $query);
            } catch (ConnectionException) {
                throw new TicketingApiException('Tidak bisa terhubung ke server Ticketing.');
            }

            if ($response->status() !== 429 || $attempt > 0) {
                break;
            }
            Sleep::for(min(self::MAX_RETRY_AFTER, max(1, (int) $response->header('Retry-After') ?: 5)))->seconds();
        }

        if ($response->successful()) {
            return $response;
        }

        $status = $response->status();
        $message = match (true) {
            $status === 401 => 'Token API Ticketing tidak valid. Minta token baru ke admin Ticketing.',
            $status === 429 => 'Terlalu banyak request ke Ticketing, coba lagi sebentar lagi.',
            $status >= 500 => "Server Ticketing error (HTTP {$status}).",
            default => is_string($response->json('message')) && $response->json('message') !== ''
                ? "Ticketing: {$response->json('message')} (HTTP {$status})"
                : "Ticketing menolak request (HTTP {$status}).",
        };

        throw new TicketingApiException($message, $status);
    }
}
