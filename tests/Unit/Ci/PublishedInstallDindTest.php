<?php

declare(strict_types=1);

namespace Semitexa\Ultimate\Tests\Unit\Ci;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * idea-projects-get-ci-for-their-own-host: the E2E phase on a GitLab-style
 * container runner. tools/published-install-dind.sh builds that shape:
 * - a job with no daemon of its own;
 * - a privileged docker:dind service named `docker`;
 * - one /builds volume shared by both, as GitLab's docker executor shares it.
 *
 * Here it runs with a `docker` stub on PATH that records every call, so the
 * shape is held without a daemon. The real run is the workflow's dind job.
 */
final class PublishedInstallDindTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/dind-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/bin', 0777, true);
        // Records each call on one line; the job's run exits with JOB_EXIT.
        file_put_contents($this->tmp . '/bin/docker', <<<'SH'
            #!/usr/bin/env bash
            # One line per call: the job's script argument spans lines.
            { printf '%s' "$*" | tr '\n' ' '; echo; } >> "$DOCKER_LOG"
            case "$*" in
                *published-install.sh*) exit "${JOB_EXIT:-0}" ;;
                *apparmor/profiles*) exit "${MYSQLD_PROFILE:-1}" ;;
            esac
            exit 0
            SH);
        chmod($this->tmp . '/bin/docker', 0755);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    /** @return array{int, list<string>} */
    private function runGate(int $jobExit): array
    {
        $script = dirname(__DIR__, 3) . '/tools/published-install-dind.sh';
        $log = $this->tmp . '/docker.log';
        $command = sprintf(
            'PATH=%s:"$PATH" DOCKER_LOG=%s JOB_EXIT=%d bash %s --expect-version 2026.12.03.1851 --out %s >/dev/null 2>&1',
            escapeshellarg($this->tmp . '/bin'),
            escapeshellarg($log),
            $jobExit,
            escapeshellarg($script),
            escapeshellarg($this->tmp . '/out'),
        );
        exec($command, $ignored, $exit);

        return [$exit, file($log, FILE_IGNORE_NEW_LINES) ?: []];
    }

    /** @param list<string> $calls */
    private static function call(array $calls, string $needle): string
    {
        foreach ($calls as $call) {
            if (str_contains($call, $needle)) {
                return $call;
            }
        }
        self::fail("no docker call contains {$needle}:\n" . implode("\n", $calls));
    }

    #[Test]
    public function the_job_reaches_a_privileged_dind_service_over_tcp_and_shares_its_builds(): void
    {
        [$exit, $calls] = $this->runGate(0);

        self::assertSame(0, $exit, implode("\n", $calls));
        $service = self::call($calls, 'docker:29-dind');
        self::assertStringContainsString('--privileged', $service);
        self::assertStringContainsString('--network-alias docker', $service, 'GitLab names the service docker');
        self::assertMatchesRegularExpression('#-v \S+-builds:/builds #', $service);

        $job = self::call($calls, 'published-install.sh');
        self::assertStringContainsString('DOCKER_HOST=tcp://docker:2375', $job, 'the job has no daemon of its own');
        self::assertStringContainsString('SEMITEXA_APP_HOST=docker', $job, 'a published port is on the daemon\'s host');
        self::assertStringContainsString('SWOOLE_BIND=0.0.0.0', $job, 'the app\'s port faces the job, not only the daemon\'s loopback');
        self::assertStringContainsString('EXPECT=2026.12.03.1851', $job);
        self::assertMatchesRegularExpression('#-v \S+-builds:/builds #', $job, 'the same /builds as the service');
        self::assertStringContainsString('--workdir /builds/published-install', $job, 'the project lives where the daemon sees it');
    }

    #[Test]
    public function the_gate_s_status_is_the_job_s_and_the_service_goes_with_its_images(): void
    {
        [$exit, $calls] = $this->runGate(3);

        self::assertSame(3, $exit);
        self::assertStringContainsString('rm -fv', self::call($calls, 'rm -fv'), 'the service\'s /var/lib/docker volume is removed too');
        self::call($calls, 'volume rm');
        self::call($calls, 'network rm');
    }

    #[Test]
    public function an_option_without_its_value_is_a_usage_error_not_a_loop(): void
    {
        // CodeRabbit, #193: `shift 2` past the end looped forever.
        $script = dirname(__DIR__, 3) . '/tools/published-install-dind.sh';
        foreach (['--out', '--expect-version'] as $option) {
            exec(sprintf('PATH=%s:"$PATH" DOCKER_LOG=%s timeout 10 bash %s %s 2>&1', escapeshellarg($this->tmp . '/bin'), escapeshellarg($this->tmp . '/docker.log'), escapeshellarg($script), $option), $output, $exit);
            self::assertSame(2, $exit, $option . ': ' . implode("\n", $output));
        }
        self::assertFileDoesNotExist($this->tmp . '/docker.log', 'nothing started');
    }

    #[Test]
    public function a_relative_out_is_mounted_as_the_directory_not_a_volume(): void
    {
        // CodeRabbit, #193: `-v results:/out` names a Docker volume.
        $script = dirname(__DIR__, 3) . '/tools/published-install-dind.sh';
        exec(sprintf('cd %s && PATH=%s:"$PATH" DOCKER_LOG=%s bash %s --out results >/dev/null 2>&1', escapeshellarg($this->tmp), escapeshellarg($this->tmp . '/bin'), escapeshellarg($this->tmp . '/docker.log'), escapeshellarg($script)), $ignored, $exit);

        self::assertSame(0, $exit);
        $copy = self::call(file($this->tmp . '/docker.log', FILE_IGNORE_NEW_LINES) ?: [], ':/out ');
        self::assertStringContainsString('-v ' . realpath($this->tmp . '/results') . ':/out ', $copy);
    }

    #[Test]
    public function a_host_mysqld_apparmor_profile_stops_the_run_before_the_job_and_says_how_to_lift_it(): void
    {
        // Fable, #193: the host profile confines the nested mysqld, which then
        // refuses /etc/my.cnf and never turns healthy.
        $script = dirname(__DIR__, 3) . '/tools/published-install-dind.sh';
        exec(sprintf('PATH=%s:"$PATH" DOCKER_LOG=%s MYSQLD_PROFILE=0 bash %s --out %s 2>&1', escapeshellarg($this->tmp . '/bin'), escapeshellarg($this->tmp . '/docker.log'), escapeshellarg($script), escapeshellarg($this->tmp . '/out')), $output, $exit);

        self::assertSame(3, $exit, implode("\n", $output));
        self::assertStringContainsString('apparmor_parser -R /etc/apparmor.d/usr.sbin.mysqld', implode("\n", $output));
        $calls = file($this->tmp . '/docker.log', FILE_IGNORE_NEW_LINES) ?: [];
        self::assertSame([], array_values(array_filter($calls, static fn (string $c): bool => str_contains($c, 'published-install.sh'))), 'the job never ran');
        self::call($calls, 'rm -fv');
    }

    #[Test]
    public function the_page_stage_reaches_the_app_on_the_named_host(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/tools/published-install.sh');

        self::assertStringContainsString('APP_HOST=${SEMITEXA_APP_HOST:-localhost}', $script);
        self::assertStringNotContainsString('http://localhost:', $script, 'every page request goes through APP_HOST');
    }
}
