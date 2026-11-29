<?php

namespace Tests\Feature;

use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Tests\TestCase;

class ApplicationBootTest extends TestCase
{
    /**
     * public/index.php asks for the HTTP kernel before configuration is loaded.
     * The usual test setup loads it first, so only a fresh application shows a failure here.
     */
    public function test_http_kernel_resolves_before_configuration_is_loaded(): void
    {
        try {
            $fresh = require base_path('bootstrap/app.php');

            $this->assertFalse($fresh->hasBeenBootstrapped());
            $this->assertInstanceOf(Kernel::class, $fresh->make(Kernel::class));
        } finally {
            Container::setInstance($this->app);
        }
    }
}
