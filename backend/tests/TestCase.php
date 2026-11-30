<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Safety net: no test may reach a real payment provider (or any other host).
        // Every outbound request must be explicitly faked.
        Http::preventStrayRequests();
    }
}
