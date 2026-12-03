<?php

declare(strict_types=1);

namespace Semitexa\Ultimate\Tests\Unit\Ci;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * idea-projects-get-ci-for-their-own-host: a new project's own checks,
 * bin/semitexa test:run, run on a plain CI runner. The published install now
 * does that on every release, so a wrapper change that breaks it there fails
 * the release check. test_run() is run as the script has it, with the project's
 * bin/semitexa replaced by a stub that prints what the real one would.
 */
final class PublishedInstallRunsTheProjectsTestsTest extends TestCase
{
    private const BOTH = "[OK]    PHPUnit phase passed.\n Phase 2/2 — E2E tests (Playwright in Docker) \n[OK]    E2E phase passed.\n";

    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/test-run-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/bin', 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    #[Test]
    public function both_phases_passing_passes_and_the_project_got_an_e2e_spec(): void
    {
        $this->wrapper(self::BOTH, 0);

        [$exit, $out] = $this->testRun();

        self::assertSame(0, $exit, $out);
        self::assertStringContainsString('E2E phase passed', $out);
        $spec = (string) file_get_contents($this->tmp . '/src/modules/Hello/tests/E2E/home.spec.ts');
        self::assertStringContainsString("page.goto('/')", $spec);
        self::assertStringContainsString('toBeLessThan(400)', $spec);
    }

    #[Test]
    public function a_failing_test_run_fails_the_stage_with_its_status(): void
    {
        $this->wrapper("[ERROR] PHPUnit failed (exit 1). Skipping E2E phase.\n", 1);

        [$exit, $out] = $this->testRun();

        self::assertSame(1, $exit, $out);
        self::assertStringContainsString('PHPUnit failed', $out);
    }

    /** The project ships no spec: a run that finds none passes, and proves nothing about Playwright on CI. */
    #[Test]
    public function a_green_run_that_skipped_e2e_fails_the_stage(): void
    {
        $this->wrapper("[OK]    PHPUnit phase passed.\n[OK]    All tests passed (no E2E specs to run).\n", 0);

        [$exit, $out] = $this->testRun();

        self::assertSame(1, $exit, $out);
        self::assertStringContainsString('test:run passed without running the E2E spec', $out);
    }

    #[Test]
    public function a_green_run_without_its_phpunit_phase_fails_the_stage(): void
    {
        $this->wrapper("[OK]    E2E phase passed.\n", 0);

        [$exit, $out] = $this->testRun();

        self::assertSame(1, $exit, $out);
        self::assertStringContainsString('test:run passed without its PHPUnit phase', $out);
    }

    #[Test]
    public function the_stage_runs_last(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/tools/published-install.sh');

        self::assertMatchesRegularExpression('/^stage agent-docs agent_docs\nstage test-run test_run\n\n?\S/m', $script);
    }

    private function wrapper(string $prints, int $exit): void
    {
        file_put_contents($this->tmp . '/bin/semitexa', '[ "$1" = test:run ] || exit 9' . "\ncat <<'OUT'\n" . $prints . "OUT\nexit {$exit}\n");
    }

    /** @return array{int, string} */
    private function testRun(): array
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/tools/published-install.sh');
        self::assertSame(1, preg_match('/^test_run\(\) \{\n.*?^\}$/ms', $script, $m), 'published-install.sh has no test_run()');

        $run = 'PROJECT=' . escapeshellarg($this->tmp) . "\n" . $m[0] . "\ntest_run\n";
        exec('bash -c ' . escapeshellarg($run) . ' 2>&1', $output, $exit);

        return [$exit, implode("\n", $output)];
    }
}
