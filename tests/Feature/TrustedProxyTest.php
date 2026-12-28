<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TrustedProxyTest extends TestCase
{
    private function seen(string $from): string
    {
        Route::get('/_seen', fn (Request $r) => $r->ip() . ' ' . $r->getScheme() . ' ' . $r->getHost());

        return $this->call('GET', 'http://localhost/_seen', [], [], [], [
            'REMOTE_ADDR' => $from,
            'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 41.1.2.3', // the first was typed by the visitor, the last was added by the proxy
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST' => 'evil.example',
        ])->getContent();
    }

    public function test_the_visitor_behind_cloudflare_keeps_his_own_address(): void
    {
        $this->assertSame('41.1.2.3 https localhost', $this->seen('173.245.48.9'));
        $this->assertSame('41.1.2.3 https localhost', $this->seen('2606:4700::1'));
    }

    public function test_a_direct_visitor_cannot_choose_his_address(): void
    {
        $this->assertSame('102.1.1.1 http localhost', $this->seen('102.1.1.1'));
    }
}
