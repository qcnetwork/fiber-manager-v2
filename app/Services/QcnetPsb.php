<?php

namespace App\Services;

use App\Exceptions\QcnetPsbException;
use Composer\CaBundle\CaBundle;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** Client for the QCNet PSB (installation request) REST API. */
class QcnetPsb
{
    private const TOKEN_KEY = 'qcnet_psb.token';

    private const LOGIN_FAILED_KEY = 'qcnet_psb.login_failed';

    private const LOGIN_FAILED_MESSAGE = 'Login ke QCNet gagal, coba lagi beberapa menit lagi.';

    public function configured(): bool
    {
        return filled(config('services.qcnet_psb.user')) && filled(config('services.qcnet_psb.pass'));
    }

    public static function packageName(string $name, string $speed, int $price): string
    {
        $mbps = (int) preg_replace('/\D/', '', $speed);

        return sprintf('%s (%d Mbps) - Rp %s/bln', $name, $mbps, number_format($price, 0, ',', '.'));
    }

    public static function customPackageName(int $mbps, int $price): string
    {
        return sprintf('Paket Custom (%d Mbps) - Rp %s/bln', $mbps, number_format($price, 0, ',', '.'));
    }

    /** @return list<array{id: int, name: string, speed: string, price: int, category: string}> */
    public function pricing(): array
    {
        if ($cached = Cache::get('qcnet_psb.pricing')) {
            return $cached;
        }

        $response = $this->send(fn () => $this->http()->get('/public/pricing'));
        $this->ensureOk($response);

        $list = collect($response->json() ?? [])->map(fn ($p) => [
            'id' => (int) $p['id'],
            'name' => (string) $p['name'],
            'speed' => (string) ($p['speed'] ?? ''),
            'price' => (int) $p['price'],
            'category' => (string) ($p['category'] ?? ''),
        ])->all();

        if ($list !== []) { // never pin an empty result for 10 minutes
            Cache::put('qcnet_psb.pricing', $list, 600);
        }

        return $list;
    }

    /** @return array<string, mixed> `data` of the response (contains `id`). */
    public function register(array $fields, UploadedFile $photo): array
    {
        $contents = $photo->get();
        $name = $photo->getClientOriginalName();

        $response = $this->authed(
            fn (string $token) => $this->http()->withToken($token)->attach('photo', $contents, $name)->post('/psb/register', $fields),
            uncertain: true,
        );

        return $response->json('data') ?? [];
    }

    /** @return list<array<string, mixed>> */
    public function registrations(): array
    {
        return $this->authed(fn (string $token) => $this->http()->withToken($token)->get('/psb/registrations'))->json() ?? [];
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim(config('services.qcnet_psb.base_url'), '/'))
            ->withOptions(['verify' => CaBundle::getSystemCaRootBundlePath()])
            ->connectTimeout(5)
            ->timeout(20)
            ->acceptJson();
    }

    /** Runs request with cached token; one re-login + retry on 401. */
    private function authed(callable $call, bool $uncertain = false): Response
    {
        if (! $this->configured()) {
            throw new QcnetPsbException('Kredensial QCNet belum diatur.');
        }

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $response = $this->send(fn () => $call($this->token()), $uncertain);
            if ($response->status() !== 401) {
                break;
            }
            Cache::forget(self::TOKEN_KEY);
        }

        $this->ensureOk($response, $uncertain);

        return $response;
    }

    private function token(): string
    {
        if ($token = Cache::get(self::TOKEN_KEY)) {
            return $token;
        }

        // QCNet locks out after 10 logins / 15 min / IP: back off after a failure.
        if (Cache::has(self::LOGIN_FAILED_KEY)) {
            throw new QcnetPsbException(self::LOGIN_FAILED_MESSAGE);
        }

        $response = $this->send(fn () => $this->http()->post('/psb/login', [
            'username' => config('services.qcnet_psb.user'),
            'password' => config('services.qcnet_psb.pass'),
        ]));

        if (! $response->successful() || ! $response->json('token')) {
            Cache::put(self::LOGIN_FAILED_KEY, true, 300);
            throw new QcnetPsbException(self::LOGIN_FAILED_MESSAGE, false, $response->status());
        }

        $ttl = (int) $response->json('expires_at') - time() - 300;
        Cache::put(self::TOKEN_KEY, $response->json('token'), $ttl > 0 ? $ttl : 3600);

        return $response->json('token');
    }

    private function send(callable $call, bool $uncertain = false): Response
    {
        try {
            return $call();
        } catch (ConnectionException) {
            throw new QcnetPsbException('Tidak bisa terhubung ke server QCNet.', $uncertain);
        }
    }

    private function ensureOk(Response $response, bool $uncertain = false): void
    {
        if ($response->successful()) {
            return;
        }

        $status = $response->status();
        $message = $response->json('error') ?? $response->json('msg');
        if (! is_string($message) || $message === '' || $status >= 500) {
            $message = "Server QCNet error (HTTP $status)";
        }

        throw new QcnetPsbException($message, $uncertain && $status >= 500, $status);
    }
}
