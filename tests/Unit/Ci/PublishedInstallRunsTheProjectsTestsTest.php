<?php

declare(strict_types=1);

namespace Semitexa\Ultimate\Tests\Unit\Ci;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * idea-projects-get-ci-for-their-own-host: a new project's own checks,
 * bin/semitexa test:run, run on a plain CI runner. The published install now
 * does that on every release, so a wrapper change that breaks it there fails
 * the release check. A CI job starts from a clean checkout, so the stage clones
 * the project and runs bin/semitexa install, then test:run, there. test_run() is
 * run as the script has it, with the project's bin/semitexa replaced by a stub
 * that records its commands and prints what the real one would.
 */
final class PublishedInstallRunsTheProjectsTestsTest extends TestCase
{
    private const BOTH = "[OK]    PHPUnit phase passed.\n Phase 2/2 — E2E tests (Playwright in Docker) \n[OK]    E2E phase passed.\n";

    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/test-run-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/p/bin', 0777, true);
        // What a CI checkout must not carry: both ignored, as the scaffold's .gitignore has them.
        file_put_contents($this->tmp . '/p/.gitignore', "/vendor/\n.env\n");
        mkdir($this->tmp . '/p/vendor');
        file_put_contents($this->tmp . '/p/vendor/autoload.php', "<?php\n");
        file_put_contents($this->tmp . '/p/.env', "SECRET=1\n");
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
        // Both commands ran, in the clone, in order: a CI job's checkout has no vendor/ to test with.
        self::assertSame(['install', 'test:run'], file($this->tmp . '/calls', FILE_IGNORE_NEW_LINES));
        self::assertSame([$this->tmp . '/p-checkout', $this->tmp . '/p-checkout'], file($this->tmp . '/dirs', FILE_IGNORE_NEW_LINES));
        $spec = (string) file_get_contents($this->tmp . '/p-checkout/src/modules/Hello/tests/E2E/home.spec.ts');
        self::assertStringContainsString("page.goto('/')", $spec);
        self::assertStringContainsString('toBeLessThan(400)', $spec);
    }

    #[Test]
    public function the_checkout_has_neither_vendor_nor_env(): void
    {
        $this->wrapper(self::BOTH, 0);

        [$exit, $out] = $this->testRun();

        self::assertSame(0, $exit, $out);
        self::assertDirectoryExists($this->tmp . '/p-checkout/.git');
        self::assertFileExists($this->tmp . '/p-checkout/bin/semitexa');
        self::assertFileDoesNotExist($this->tmp . '/p-checkout/vendor/autoload.php');
        self::assertFileDoesNotExist($this->tmp . '/p-checkout/.env');
    }

    /** Independent review of #192: the guard has to be able to fail, so a project that tracks .env trips it. */
    #[Test]
    public function a_checkout_that_carries_env_is_not_what_a_ci_job_gets(): void
    {
        $this->wrapper(self::BOTH, 0);
        file_put_contents($this->tmp . '/p/.gitignore', "/vendor/\n");

        [$exit, $out] = $this->testRun();

        self::assertSame(1, $exit, $out);
        self::assertStringContainsString('the checkout carries vendor/ or .env', $out);
        self::assertFileDoesNotExist($this->tmp . '/calls', 'nothing ran in that checkout');
    }

    /** Review of #192: a caller's GIT_DIR must not receive the new project's commit. */
    #[Test]
    public function a_callers_git_dir_is_left_alone(): void
    {
        $this->wrapper(self::BOTH, 0);
        $caller = $this->tmp . '/caller';
        mkdir($caller);
        exec('git -C ' . escapeshellarg($caller) . ' init -q 2>&1');

        [$exit, $out] = $this->testRun('export GIT_DIR=' . escapeshellarg($caller . '/.git') . ' GIT_WORK_TREE=' . escapeshellarg($caller));

        self::assertSame(0, $exit, $out);
        exec('git -C ' . escapeshellarg($caller) . ' rev-parse --verify -q HEAD', $head, $noCommit);
        self::assertNotSame(0, $noCommit, 'the caller\'s repository got a commit: ' . implode(' ', $head));
        self::assertFileExists($this->tmp . '/p-checkout/src/modules/Hello/tests/E2E/home.spec.ts', 'the clone is of the new project');
    }

    #[Test]
    public function a_failing_install_in_the_checkout_fails_before_the_tests(): void
    {
        $this->wrapper(self::BOTH, 0, installExit: 1);

        [$exit, $out] = $this->testRun();

        self::assertSame(1, $exit, $out);
        self::assertStringContainsString('bin/semitexa install failed in a clean checkout', $out);
        self::assertSame(['install'], file($this->tmp . '/calls', FILE_IGNORE_NEW_LINES));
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

    /** Review of ultimate#192: a stage added after it must fail this, so the stage list is read whole. */
    #[Test]
    public function the_stage_runs_last(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/tools/published-install.sh');
        // Any call, behind a guard of either form or indented in a block (review of #192).
        preg_match_all('/^[ \t]*(?:[^#\n]*(?:\|\||&&) )?stage ([a-z][\w-]*) [a-z_]+/m', $script, $m);

        self::assertGreaterThan(5, count($m[1]), 'the stage list was read');
        self::assertSame('test-run', end($m[1]), 'stages: ' . implode(', ', $m[1]));
        self::assertSame(1, preg_match_all('/^stage test-run test_run$/m', $script));
    }

    private function wrapper(string $prints, int $exit, int $installExit = 0): void
    {
        $calls = escapeshellarg($this->tmp . '/calls');
        $dirs = escapeshellarg($this->tmp . '/dirs');
        file_put_contents($this->tmp . '/p/bin/semitexa', "echo \"\$1\" >> {$calls}; pwd >> {$dirs}\n"
            . "[ \"\$1\" = install ] && exit {$installExit}\n"
            . '[ "$1" = test:run ] || exit 9' . "\ncat <<'OUT'\n" . $prints . "OUT\nexit {$exit}\n");
    }

    /** @return array{int, string} */
    private function testRun(string $before = ''): array
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/tools/published-install.sh');
        self::assertSame(1, preg_match('/^test_run\(\) \{\n.*?^\}$/ms', $script, $m), 'published-install.sh has no test_run()');

        $run = 'PROJECT=' . escapeshellarg($this->tmp . '/p') . ' WORKDIR=' . escapeshellarg($this->tmp) . " NAME=p\n"
            . 'export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1' . "\n" . $before . "\n" . $m[0] . "\ntest_run\n";
        exec('bash -c ' . escapeshellarg($run) . ' 2>&1', $output, $exit);

        return [$exit, implode("\n", $output)];
    }
}
