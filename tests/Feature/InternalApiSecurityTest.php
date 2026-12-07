<?php

namespace Tests\Feature;

use Tests\TestCase;

class InternalApiSecurityTest extends TestCase
{
    public function test_internal_api_rejects_unauthenticated_requests(): void
    {
        config(['services.internal_api.token' => 'expected-token']);

        $this->getJson('/api/v1/nodes/leaf')->assertUnauthorized();
    }

    public function test_internal_api_fails_closed_when_token_is_not_configured(): void
    {
        config(['services.internal_api.token' => null]);

        $this->getJson('/api/v1/nodes/leaf')->assertStatus(503);
    }
}
