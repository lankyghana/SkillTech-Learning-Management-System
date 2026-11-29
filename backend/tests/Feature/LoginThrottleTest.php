<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class LoginThrottleTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private const EMAIL = 'learner@example.com';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->user = $this->makeUser('student', ['email' => self::EMAIL]);
    }

    private function attempt(string $password = 'wrong-password1', string $email = self::EMAIL, string $address = '203.0.113.10')
    {
        return $this->asGuest()->withServerVariables(['REMOTE_ADDR' => $address])->postJson('/api/login', [
            'email' => $email, 'password' => $password, 'login_as' => 'student',
        ]);
    }

    public function test_repeated_wrong_passwords_are_refused_even_with_the_right_one(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->attempt()->assertUnauthorized();
        }

        $response = $this->attempt('password1')
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_ATTEMPTS')
            ->assertJsonMissingPath('token');

        $this->assertSame(900, $response->json('retry_after'));
        $response->assertHeader('Retry-After', '900');
        $this->assertStringContainsString('15 minutes', $response->json('message'));
        $this->assertSame(0, $this->user->tokens()->count());
    }

    public function test_sign_in_works_again_after_the_waiting_period(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->attempt();
        }

        $this->travel(14)->minutes();
        $this->attempt('password1')->assertStatus(429)->assertJsonPath('retry_after', 60);

        $this->travel(61)->seconds();
        $this->attempt('password1')->assertOk()->assertJsonStructure(['token']);
    }

    public function test_the_answer_does_not_reveal_whether_an_account_exists(): void
    {
        $answers = [];

        foreach ([self::EMAIL => '203.0.113.20', 'nobody@example.com' => '203.0.113.21'] as $email => $address) {
            for ($i = 0; $i < 6; $i++) {
                $response = $this->attempt('wrong-password1', $email, $address);
                $answers[$email][] = [$response->status(), $response->json()];
            }
        }

        $this->assertSame($answers[self::EMAIL], $answers['nobody@example.com']);
        $this->assertSame([401, 401, 401, 401, 401, 429], array_column($answers[self::EMAIL], 0));
    }

    public function test_other_spellings_of_an_address_share_its_limit(): void
    {
        $spellings = [
            'LEARNER@EXAMPLE.COM',
            'Learner@Example.Com',
            '  learner@example.com  ',
            'léarner@example.com',
            'learner@EXAMPLE.com',
        ];

        foreach ($spellings as $email) {
            $this->assertContains($this->attempt('wrong-password1', $email)->status(), [401, 422], $email);
        }

        $this->attempt('password1')->assertStatus(429);
    }

    public function test_an_account_is_limited_across_many_origins(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->attempt('wrong-password1', self::EMAIL, '198.51.100.' . intdiv($i, 4))->assertUnauthorized();
        }

        $this->attempt('password1', self::EMAIL, '198.51.100.99')->assertStatus(429);

        $this->travel(15 * 60 + 1)->seconds();
        $this->attempt('password1', self::EMAIL, '198.51.100.99')->assertOk();
    }

    public function test_one_origin_cannot_try_many_accounts(): void
    {
        for ($i = 0; $i < 50; $i++) {
            $this->attempt('wrong-password1', "person{$i}@example.com")->assertUnauthorized();
        }

        $this->attempt('password1')->assertStatus(429);
        // Only that origin is held back.
        $this->attempt('password1', self::EMAIL, '203.0.113.77')->assertOk();
    }

    public function test_someone_elses_mistakes_from_another_origin_do_not_block_the_owner(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $this->attempt('wrong-password1', self::EMAIL, '192.0.2.200');
        }

        $this->attempt('password1', self::EMAIL, '203.0.113.30')->assertOk();
    }

    public function test_an_origin_already_refused_stops_counting_against_the_account(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->attempt('wrong-password1', self::EMAIL, '192.0.2.201');
        }

        $this->attempt('password1', self::EMAIL, '203.0.113.31')->assertOk();
    }

    public function test_a_successful_sign_in_forgives_earlier_mistakes(): void
    {
        for ($round = 0; $round < 3; $round++) {
            for ($i = 0; $i < 4; $i++) {
                $this->attempt()->assertUnauthorized();
            }
            $this->attempt('password1')->assertOk();
        }
    }

    public function test_successful_sign_ins_are_not_counted(): void
    {
        config(['security.login.per_address' => 3, 'security.login.per_account' => 3]);

        for ($i = 0; $i < 6; $i++) {
            $this->attempt('password1')->assertOk();
        }
    }

    public function test_an_attempt_that_cannot_be_counted_is_refused(): void
    {
        // The wait for the counter is measured on the clock, which must therefore move.
        $this->travelBack();
        // Another request holds the counter for this address and does not let go.
        $this->assertTrue(Cache::lock('login:address:203.0.113.10:lock', 60)->get());

        $this->attempt('password1')
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_ATTEMPTS')
            ->assertJsonPath('retry_after', 5)
            ->assertJsonMissingPath('token');

        $this->assertSame(0, $this->user->tokens()->count());
    }

    public function test_input_that_is_not_text_is_rejected(): void
    {
        $this->asGuest()->postJson('/api/login', [
            'email' => [self::EMAIL], 'password' => ['password1'], 'login_as' => 'student',
        ])->assertStatus(422);
    }
}
