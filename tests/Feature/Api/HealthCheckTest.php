<?php

namespace Tests\Feature\Api;

use Tests\TestCase;

final class HealthCheckTest extends TestCase
{
    public function test_health_endpoint_returns_application_status(): void
    {
        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('application', 'POS-DMASIV')
            ->assertJsonPath('status', 'ok');
    }
}
