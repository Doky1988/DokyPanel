<?php

namespace Tests;

use App\Services\AgentClient;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\FakeAgent;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(AgentClient::class, new FakeAgent);

        $authLog = storage_path('framework/testing/auth.log');
        @unlink($authLog);
        config(['dokypanel.auth_log' => $authLog]);
    }
}
