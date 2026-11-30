<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DevelopmentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class ProductionSeedingTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private const STRONG = 'k7#Rv2!qLm9zTx';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'admin.protected_emails' => null,
            'admin.bootstrap' => ['email' => null, 'name' => null, 'password' => null],
            'seeding.test_user_password' => null,
        ]);
    }

    private function inProduction(): void
    {
        $this->app['env'] = 'production';
    }

    private function configureAdmin(string $password, string $email = 'first@example.com'): void
    {
        config(['admin.bootstrap' => ['email' => $email, 'name' => 'First', 'password' => $password]]);
    }

    private function seedDatabase(): void
    {
        $this->artisan('db:seed', ['--force' => true])->assertExitCode(0)->run();
    }

    public function test_production_seeding_without_configuration_creates_no_account(): void
    {
        $this->inProduction();

        $this->seedDatabase();
        $this->seedDatabase();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_production_seeding_creates_only_the_configured_administrator(): void
    {
        $this->inProduction();
        $this->configureAdmin(self::STRONG);

        $this->seedDatabase();
        $this->seedDatabase();

        $this->assertDatabaseCount('users', 1);
        $admin = User::sole();
        $this->assertSame(['first@example.com', 'admin'], [$admin->email, $admin->role]);
        $this->assertTrue(Hash::check(self::STRONG, $admin->password));
    }

    public function test_production_seeding_refuses_predictable_administrator_passwords(): void
    {
        $this->inProduction();
        $refused = [
            'password', 'ChangeMe123!', 'MyPassword-2026', 'short-1A', 'aaaaaaaaaaaaaaaa',
            'first@example.com',
        ];

        foreach ($refused as $password) {
            $this->configureAdmin($password);

            try {
                $this->seedDatabase();
                $this->fail("Accepted: {$password}");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('No administrator was created', $e->getMessage());
                $this->assertStringNotContainsString('ChangeMe123!', $e->getMessage());
            }
        }

        $this->assertDatabaseCount('users', 0);
    }

    public function test_any_other_environment_name_is_treated_like_production(): void
    {
        $this->app['env'] = 'staging';
        $this->configureAdmin('password');

        $this->expectException(RuntimeException::class);

        try {
            $this->seedDatabase();
        } finally {
            $this->assertDatabaseCount('users', 0);
        }
    }

    public function test_the_development_seeder_does_nothing_in_production_even_when_called_directly(): void
    {
        $this->inProduction();
        config(['seeding.test_user_password' => self::STRONG]);

        $this->artisan('db:seed', ['--class' => DevelopmentSeeder::class, '--force' => true])->assertExitCode(0)->run();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_production_seeding_leaves_existing_accounts_untouched(): void
    {
        $this->inProduction();
        $test = $this->makeUser('student', ['email' => 'test@example.com'])->fresh();
        $registered = $this->makeUser('student', ['email' => 'first@example.com'])->fresh();
        $this->configureAdmin(self::STRONG);

        $this->seedDatabase();

        $this->assertDatabaseCount('users', 2);
        $this->assertSame($test->getAttributes(), $test->fresh()->getAttributes());
        $this->assertSame($registered->getAttributes(), $registered->fresh()->getAttributes());
    }

    public function test_the_bootstrap_command_refuses_predictable_passwords_in_production(): void
    {
        $this->inProduction();

        foreach (['password', 'ChangeMe123!', 'short-1A'] as $password) {
            $this->artisan('app:bootstrap-admin', ['--email' => 'first@example.com', '--password' => $password])
                ->assertExitCode(1)->run();
        }
        $this->assertDatabaseCount('users', 0);

        $this->artisan('app:bootstrap-admin', ['--email' => 'first@example.com', '--password' => self::STRONG])
            ->assertExitCode(0)->run();
        $this->assertDatabaseHas('users', ['email' => 'first@example.com', 'role' => 'admin']);
    }

    public function test_local_seeding_creates_a_test_student_without_a_default_password(): void
    {
        $this->app['env'] = 'local';

        $this->artisan('db:seed')
            ->expectsOutputToContain('Test student test@example.com created with the password:')
            ->assertExitCode(0)
            ->run();

        $user = User::sole();
        $this->assertSame(['test@example.com', 'student'], [$user->email, $user->role]);
        $this->assertFalse(Hash::check('password', $user->password));
    }

    public function test_local_seeding_uses_the_configured_password_and_can_be_repeated(): void
    {
        config(['seeding.test_user_password' => 'my-local-password']);

        $this->seedDatabase();
        $first = User::sole();
        config(['seeding.test_user_password' => 'something-else']);
        $this->seedDatabase();

        $this->assertDatabaseCount('users', 1);
        $this->assertTrue(Hash::check('my-local-password', $first->fresh()->password));
    }

    public function test_the_example_environment_file_offers_no_ready_made_password(): void
    {
        $example = file_get_contents(base_path('.env.example'));

        $this->assertDoesNotMatchRegularExpression('/^[#\s]*(DEFAULT_ADMIN|SEED_TEST_USER)_PASSWORD=[ \t]*\S/m', $example);
    }
}
