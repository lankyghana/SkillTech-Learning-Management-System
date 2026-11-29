<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Guards the safety properties of the production workflow file. GitHub's environment settings,
 * which actually protect the secrets, cannot be checked from here.
 */
class DeploymentWorkflowTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $workflow;

    protected function setUp(): void
    {
        parent::setUp();

        $path = dirname(__DIR__, 3) . '/.github/workflows/deploy.yml';

        if (! is_file($path)) {
            $this->markTestSkipped('The repository workflows are not part of this copy.');
        }

        $this->workflow = Yaml::parseFile($path);
    }

    /** @return list<array<string, mixed>> */
    private function steps(string $job): array
    {
        return $this->workflow['jobs'][$job]['steps'];
    }

    public function test_it_runs_only_when_started_by_hand_with_read_access(): void
    {
        $this->assertSame(['workflow_dispatch'], array_keys($this->workflow['on']));
        $this->assertSame(['contents' => 'read'], $this->workflow['permissions']);

        foreach ($this->workflow['jobs'] as $job) {
            $this->assertArrayNotHasKey('permissions', $job);
            $this->assertArrayHasKey('timeout-minutes', $job);
        }
    }

    public function test_only_main_reaches_the_protected_environment(): void
    {
        $check = $this->workflow['jobs']['check-branch'];
        $this->assertArrayNotHasKey('environment', $check);
        $this->assertStringNotContainsString('secrets.', json_encode($check));
        $this->assertSame("github.ref != 'refs/heads/main'", $check['steps'][0]['if']);
        $this->assertStringContainsString('exit 1', $check['steps'][0]['run']);

        $deploy = $this->workflow['jobs']['deploy'];
        $this->assertSame('check-branch', $deploy['needs']);
        $this->assertSame('production', $deploy['environment']);
        // A job condition could override "needs" and run after a failed check.
        $this->assertArrayNotHasKey('if', $deploy);
    }

    public function test_secrets_are_used_only_by_the_deployment_job(): void
    {
        foreach ($this->workflow['jobs'] as $name => $job) {
            if ($name !== 'deploy') {
                $this->assertStringNotContainsString('secrets.', json_encode($job), $name);
            }
        }

        $this->assertArrayNotHasKey('env', $this->workflow);
        $this->assertArrayNotHasKey('env', $this->workflow['jobs']['deploy']);
    }

    public function test_the_environment_must_be_marked_as_protected_before_anything_else(): void
    {
        $first = $this->steps('deploy')[0];

        $this->assertSame('${{ vars.PRODUCTION_ENVIRONMENT_PROTECTED }}', $first['env']['PROTECTED']);
        $this->assertStringContainsString('!= "true"', $first['run']);
        $this->assertStringContainsString('exit 1', $first['run']);
    }

    public function test_actions_are_pinned_to_commits(): void
    {
        $used = [];

        foreach ($this->workflow['jobs'] as $job) {
            foreach ($job['steps'] as $step) {
                if (isset($step['uses'])) {
                    $used[] = $step['uses'];
                }
            }
        }

        $this->assertNotEmpty($used);
        foreach ($used as $action) {
            $this->assertMatchesRegularExpression('~^[\w.-]+/[\w./-]+@[0-9a-f]{40}$~', $action);
        }
    }

    public function test_a_failed_step_fails_the_run(): void
    {
        foreach ($this->workflow['jobs'] as $job) {
            $this->assertArrayNotHasKey('continue-on-error', $job);

            foreach ($job['steps'] as $step) {
                $this->assertArrayNotHasKey('continue-on-error', $step);
                $this->assertStringNotContainsString('|| true', $step['run'] ?? '');
                $this->assertStringNotContainsString('always()', (string) ($step['if'] ?? ''));
            }
        }

        $steps = $this->steps('deploy');
        $last = end($steps);
        $this->assertSame('${{ steps.vercel.outputs.preview-url }}', $last['env']['DEPLOYMENT_URL']);
        $this->assertStringContainsString('exit 1', $last['run']);
    }
}
