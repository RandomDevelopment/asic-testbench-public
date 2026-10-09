<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TrustedProxyTest extends TestCase
{
    public function test_trusted_ingress_preserves_client_ip_without_trusting_host_headers(): void
    {
        Route::get('/testing/client-ip', fn (Request $request) => response()->json(['ip' => $request->ip(), 'secure' => $request->isSecure(), 'host' => $request->getHost()]));
        config(['trustedproxy.proxies' => ['192.0.2.10']]);
        $headers = ['X-Forwarded-For' => '198.51.100.50', 'X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'spoof.example.invalid'];
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
            ->get('http://bench.example.invalid/testing/client-ip', $headers)
            ->assertJson(['ip' => '198.51.100.50', 'secure' => true, 'host' => 'bench.example.invalid']);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.11'])
            ->get('http://bench.example.invalid/testing/client-ip', $headers)
            ->assertJson(['ip' => '192.0.2.11', 'secure' => false, 'host' => 'bench.example.invalid']);
    }

    public function test_default_proxy_trust_cannot_be_enabled_by_a_forged_host(): void
    {
        Route::get('/testing/client-ip', fn (Request $request) => response()->json(['ip' => $request->ip()]));
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.11'])
            ->get('http://spoof.on-vapor.com/testing/client-ip', ['X-Forwarded-For' => '198.51.100.50'])
            ->assertJson(['ip' => '192.0.2.11']);
    }
}
