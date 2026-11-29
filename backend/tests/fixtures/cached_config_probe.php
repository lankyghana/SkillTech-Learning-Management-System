<?php

// Run by CachedConfigurationTest in a separate process that has a cached configuration and none of
// the application's own environment variables. Prints what the application can read. Every value
// it prints is a dummy supplied by that test.

use App\Http\Controllers\Api\PaymentController;
use App\Models\User;
use App\Support\Payments\GatewaySettings;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

require __DIR__ . '/../../vendor/autoload.php';

$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->configurationIsCached() || config('cache.default') !== 'array') {
    fwrite(STDERR, 'The test configuration cache is not in use.');
    exit(2);
}

// No settings saved by an administrator. Seeding the settings cache means no database is touched.
Cache::forever('settings.all', []);

$returnAddress = new ReflectionMethod(PaymentController::class, 'resolveFrontendBaseUrl');
$listed = ['email' => 'owner@example.test'];

echo json_encode([
    'direct_environment_read' => env('PAYSTACK_SECRET_KEY'),
    'gateway' => GatewaySettings::activeGateway(),
    'public_key' => GatewaySettings::paystackPublicKey(),
    'secret_key' => GatewaySettings::paystackSecretKey(),
    'return_address' => $returnAddress->invoke(new PaymentController(), Request::create('/api/payments/initiate', 'POST')),
    'listed_admin_is_protected' => (new User($listed + ['role' => 'admin']))->isProtectedAdmin(),
    'listed_student_is_admin' => (new User($listed + ['role' => 'student']))->isAdmin(),
    'bootstrap' => config('admin.bootstrap'),
]);
