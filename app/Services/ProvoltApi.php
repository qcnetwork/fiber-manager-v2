<?php

namespace App\Services;

use App\Exceptions\ProvoltApiException;
use Composer\CaBundle\CaBundle;
use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * Client for the Provolt NMS external API (read-only, plus refreshing one ONU from its OLT).
 * The key goes in the X-API-Key header only (Provolt rejects it in the query string) and never reaches the browser.
 */
class ProvoltApi
{
    /** Largest page Provolt allows for GET /onus. */
    public const LIMIT = 500;

    /** Longest wait honoured from a 429 Retry-After, in seconds. */
    private const MAX_RETRY_AFTER = 30;

    public function configured(): bool
    {
        return filled(config('services.provolt.key'));
    }

    /**
     * Provolt's OLTs: id, name, model, online, onu_count, watcher.
     *
     * @return list<array<string, mixed>>
     */
    public function olts(): array
    {
        return $this->list($this->send('get', '/olts'));
    }

    /**
     * Every ONU of one OLT, page by page.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function eachOnu(int $oltId): Generator
    {
        $page = 1;
        do {
            $response = $this->send('get', '/onus', ['olt_id' => $oltId, 'page' => $page, 'limit' => self::LIMIT]);
            $rows = $this->list($response);
            yield from $rows;
            $total = (int) $response->json('total', 0);
        } while ($rows !== [] && $page++ * self::LIMIT < $total);
    }

    /**
     * Reads one ONU straight from its OLT. `stale: true` means the OLT did not answer and the data is Provolt's cache.
     *
     * @return array<string, mixed>
     */
    public function refresh(int $oltId, string $ponPort, int $onuNumber): array
    {
        $path = sprintf('/olts/%d/onus/%s/%d/refresh', $oltId, str_replace('/', '-', $ponPort), $onuNumber);
        $data = $this->send('post', $path)->json();
        if (! is_array($data) || ! isset($data['status_code'])) {
            throw new ProvoltApiException('Respons NMS tidak berisi data ONU.');
        }

        return $data;
    }

    /** @return list<array<string, mixed>> */
    private function list(Response $response): array
    {
        $data = $response->json('data');
        if (! is_array($data)) {
            throw new ProvoltApiException('Respons NMS tidak berisi data.', $response->status());
        }

        return array_values(array_filter($data, 'is_array'));
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.provolt.url'), '/'))
            ->withHeaders(['X-API-Key' => (string) config('services.provolt.key')])
            ->withOptions(['verify' => CaBundle::getSystemCaRootBundlePath()])
            ->connectTimeout(5)
            ->timeout(25)
            ->acceptJson();
    }

    /** One request, with one wait-and-retry on 429 (120 requests a minute, 20 refreshes). */
    private function send(string $method, string $path, array $query = []): Response
    {
        if (! $this->configured()) {
            throw new ProvoltApiException('API key NMS belum diatur (PROVOLT_API_KEY).');
        }

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $response = $method === 'post' ? $this->http()->post($path) : $this->http()->get($path, $query);
            } catch (ConnectionException) {
                throw new ProvoltApiException('Tidak bisa terhubung ke server NMS.');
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
        $code = $response->json('error.code');
        $message = match (true) {
            $code === 'revoked_api_key' => 'API key NMS sudah dicabut. Minta key baru ke admin Provolt.',
            $status === 401 => 'API key NMS tidak valid. Periksa PROVOLT_API_KEY.',
            $status === 404 => 'ONU atau OLT tidak ditemukan di NMS.',
            $status === 429 => 'Terlalu banyak request ke NMS, coba lagi sebentar lagi.',
            $status >= 500 => "Server NMS error (HTTP {$status}).",
            is_string($response->json('error.message')) => "NMS: {$response->json('error.message')} (HTTP {$status})",
            default => "NMS menolak request (HTTP {$status}).",
        };

        throw new ProvoltApiException($message, $status);
    }
}
