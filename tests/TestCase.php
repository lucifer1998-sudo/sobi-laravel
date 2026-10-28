<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The Hospitable account is the client's live one. A test that forgets
        // to fake an HTTP call fails instead of reaching it.
        Http::preventStrayRequests();
    }
}
