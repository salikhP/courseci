<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class DeploymentHealthTest extends TestCase
{
    public function test_readiness_succeeds_when_the_database_is_reachable(): void
    {
        $this->getJson('/health/ready')->assertOk()->assertExactJson(['status' => 'ready']);
    }

    public function test_database_outage_fails_readiness_without_leaking_details_or_failing_liveness(): void
    {
        config(['session.driver' => 'array']);
        DB::shouldReceive('select')->once()->with('SELECT 1')
            ->andThrow(new \RuntimeException('Private connection credentials'));

        $this->getJson('/health/ready')->assertServiceUnavailable()->assertExactJson(['status' => 'unavailable']);
        $this->get('/up')->assertOk();
    }

    public function test_only_configured_proxies_can_set_forwarded_scheme_and_address(): void
    {
        config(['trustedproxy.proxies' => '10.244.0.0/16']);
        Route::get('/deployment-proxy-test', fn (Request $request) => [
            'secure' => $request->secure(), 'ip' => $request->ip(), 'host' => $request->host(),
        ]);
        $headers = ['X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '8.8.8.8', 'X-Forwarded-Host' => 'untrusted.example'];

        $this->withServerVariables(['REMOTE_ADDR' => '10.244.1.2'])->getJson('http://localhost/deployment-proxy-test', $headers)
            ->assertOk()->assertJsonPath('secure', true)->assertJsonPath('ip', '8.8.8.8')->assertJsonPath('host', 'localhost');
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.20'])->getJson('http://localhost/deployment-proxy-test', $headers)
            ->assertOk()->assertJsonPath('secure', false)->assertJsonPath('ip', '192.0.2.20');
    }
}
