<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TrustedProxyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['gratulomat.site_mode' => 'live']);
        Route::middleware('web')->get('/_ip', fn () => request()->ip());
    }

    public function test_client_ip_behind_cloudflare_is_used(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '162.158.1.10'])
            ->get('/_ip', ['X-Forwarded-For' => '89.24.10.5'])->assertSee('89.24.10.5');
        // Cloudflare za vnitřním proxy hostingu
        $this->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])
            ->get('/_ip', ['X-Forwarded-For' => '89.24.10.6, 172.70.1.1'])->assertSee('89.24.10.6');
    }

    public function test_forwarded_header_from_untrusted_address_is_ignored(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->get('/_ip', ['X-Forwarded-For' => '1.2.3.4'])->assertSee('203.0.113.9')->assertDontSee('1.2.3.4');
    }
}
