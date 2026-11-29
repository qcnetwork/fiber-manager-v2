<?php

namespace Tests\Feature;

use App\Exceptions\QcnetPsbException;
use App\Services\QcnetPsb;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class QcnetPsbTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.qcnet_psb.base_url' => 'https://qcnet.test/api',
            'services.qcnet_psb.user' => 'u',
            'services.qcnet_psb.pass' => 'p',
        ]);
        Cache::flush();
        Http::preventStrayRequests();
    }

    private function login(string $token = 't1')
    {
        return Http::response(['token' => $token, 'username' => 'u', 'role' => 'x', 'expires_at' => time() + 86400]);
    }

    public function test_package_name_formats()
    {
        $this->assertSame('Home Basic (20 Mbps) - Rp 166.500/bln', QcnetPsb::packageName('Home Basic', '20 Mbps', 166500));
        $this->assertSame('Paket Custom (50 Mbps) - Rp 300.000/bln', QcnetPsb::customPackageName(50, 300000));
    }

    public function test_token_is_cached_between_calls()
    {
        Http::fake(['*/psb/login' => $this->login(), '*/psb/registrations' => Http::response([])]);

        $svc = new QcnetPsb;
        $svc->registrations();
        $svc->registrations();

        Http::assertSentCount(3);
        $auth = [];
        Http::assertSent(function (Request $r) use (&$auth) {
            if (str_ends_with($r->url(), '/psb/registrations')) {
                $auth[] = $r->header('Authorization')[0] ?? null;
            }

            return true;
        });
        $this->assertSame(['Bearer t1', 'Bearer t1'], $auth);
    }

    public function test_401_triggers_one_relogin_then_retry()
    {
        $tokens = ['t1', 't2'];
        Http::fake([
            '*/psb/login' => function () use (&$tokens) {
                return $this->login(array_shift($tokens));
            },
            '*/psb/registrations' => Http::sequence()->push('Invalid or expired token', 401)->push([], 200),
        ]);

        $this->assertSame([], (new QcnetPsb)->registrations());

        $auth = [];
        Http::assertSent(function (Request $r) use (&$auth) {
            if (str_ends_with($r->url(), '/psb/registrations')) {
                $auth[] = $r->header('Authorization')[0] ?? null;
            }

            return true;
        });
        $this->assertSame(['Bearer t1', 'Bearer t2'], $auth);
    }

    public function test_second_401_throws()
    {
        Http::fake(['*/psb/login' => $this->login(), '*/psb/registrations' => Http::response('nope', 401)]);

        try {
            (new QcnetPsb)->registrations();
            $this->fail('no exception');
        } catch (QcnetPsbException $e) {
            $this->assertFalse($e->uncertain);
        }
        Http::assertSentCount(4); // login, 401, re-login, 401
    }

    public function test_register_5xx_is_uncertain()
    {
        Http::fake(['*/psb/login' => $this->login(), '*/psb/register' => Http::response(['error' => 'Gagal menyimpan'], 500)]);

        try {
            (new QcnetPsb)->register(['keterangan_teknisi' => 'a'], UploadedFile::fake()->image('a.jpg'));
            $this->fail('no exception');
        } catch (QcnetPsbException $e) {
            $this->assertTrue($e->uncertain);
        }
        Http::assertSentCount(2); // login + one register
    }

    public function test_register_400_message_is_passed_through()
    {
        Http::fake(['*/psb/login' => $this->login(), '*/psb/register' => Http::response(['msg' => 'Ukuran foto maksimal 10MB'], 400)]);

        try {
            (new QcnetPsb)->register(['keterangan_teknisi' => 'a'], UploadedFile::fake()->image('a.jpg'));
            $this->fail('no exception');
        } catch (QcnetPsbException $e) {
            $this->assertSame('Ukuran foto maksimal 10MB', $e->getMessage());
            $this->assertFalse($e->uncertain);
        }
    }

    public function test_register_connection_error_is_uncertain()
    {
        $calls = 0;
        Http::fake([
            '*/psb/login' => $this->login(),
            '*/psb/register' => function () use (&$calls) {
                $calls++;
                throw new ConnectionException('timeout');
            },
        ]);

        try {
            (new QcnetPsb)->register(['keterangan_teknisi' => 'a'], UploadedFile::fake()->image('a.jpg'));
            $this->fail('no exception');
        } catch (QcnetPsbException $e) {
            $this->assertTrue($e->uncertain);
        }
        $this->assertSame(1, $calls);
    }

    public function test_register_sends_multipart_with_photo()
    {
        Http::fake(['*/psb/login' => $this->login(), '*/psb/register' => Http::response(['message' => 'ok', 'data' => ['id' => 7]])]);

        $data = (new QcnetPsb)->register(['keterangan_teknisi' => 'Budi'], UploadedFile::fake()->image('a.jpg'));

        $this->assertSame(7, $data['id']);
        Http::assertSent(function (Request $r) {
            if (! str_ends_with($r->url(), '/psb/register')) {
                return false;
            }
            $names = array_column($r->data(), 'name');

            return $r->isMultipart() && in_array('keterangan_teknisi', $names) && in_array('photo', $names);
        });
    }

    public function test_pricing_is_cached()
    {
        Http::fake(['*/public/pricing' => Http::response([['id' => 1, 'name' => 'A', 'price' => 100, 'speed' => '10 Mbps', 'category' => 'home', 'x' => 1]])]);

        $svc = new QcnetPsb;
        $this->assertSame([['id' => 1, 'name' => 'A', 'speed' => '10 Mbps', 'price' => 100, 'category' => 'home']], $svc->pricing());
        $svc->pricing();
        Http::assertSentCount(1);
    }

    public function test_failed_login_is_remembered()
    {
        Http::fake(['*/psb/login' => Http::response('nope', 401)]);
        $svc = new QcnetPsb;

        foreach ([1, 2] as $_) {
            try {
                $svc->registrations();
                $this->fail('no exception');
            } catch (QcnetPsbException $e) {
                $this->assertFalse($e->uncertain);
                $this->assertSame('Login ke QCNet gagal, coba lagi beberapa menit lagi.', $e->getMessage());
            }
        }
        Http::assertSentCount(1);
    }

    public function test_token_without_expiry_is_still_cached()
    {
        Http::fake(['*/psb/login' => Http::response(['token' => 't1']), '*/psb/registrations' => Http::response([])]);

        $svc = new QcnetPsb;
        $svc->registrations();
        $svc->registrations();

        Http::assertSentCount(3);
    }

    public function test_empty_pricing_is_not_cached()
    {
        Http::fake(['*/public/pricing' => Http::sequence()->push([], 200)->push([['id' => 1, 'name' => 'A', 'price' => 100]], 200)]);

        $svc = new QcnetPsb;
        $this->assertSame([], $svc->pricing());
        $this->assertSame(1, $svc->pricing()[0]['id']);
    }

    public function test_not_configured()
    {
        config(['services.qcnet_psb.user' => '', 'services.qcnet_psb.pass' => '']);
        $svc = new QcnetPsb;

        $this->assertFalse($svc->configured());
        $this->expectException(QcnetPsbException::class);
        try {
            $svc->registrations();
        } finally {
            Http::assertNothingSent();
        }
    }
}
