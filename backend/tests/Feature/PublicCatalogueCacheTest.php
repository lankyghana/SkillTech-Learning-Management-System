<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class PublicCatalogueCacheTest extends TestCase
{
    use CreatesPlatformData, RefreshDatabase;

    public function test_a_visitor_may_keep_the_catalogue_for_a_few_seconds(): void
    {
        $response = $this->asGuest()->getJson('/api/courses');

        $response->assertOk();
        $this->assertStringContainsString('public', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=20', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('Authorization', $response->headers->get('Vary'));
    }

    public function test_a_signed_in_caller_is_never_given_a_shareable_answer(): void
    {
        $response = $this->withBearer($this->makeUser('admin'))->getJson('/api/courses');

        $response->assertOk();
        $this->assertStringNotContainsString('public', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('Authorization', $response->headers->get('Vary'));
    }
}
