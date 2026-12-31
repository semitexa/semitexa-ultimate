<?php

declare(strict_types=1);

namespace Semitexa\Ultimate\Tests\Unit\Scaffold;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * install.sh, run as it ships, with a docker that only writes down what it was
 * asked and scaffolds the few files the script looks for.
 *
 * `--essential` reaches the installer image; without it nothing changed. An
 * image that ignores the option is refused: it would leave a project of the
 * full set where a light one was asked for, and nobody would be told.
 */
final class TheOneLinerInstallsTheChosenSetTest extends TestCase
{
    private string $tmp = '';

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/one-liner-' . bin2hex(random_bytes(6));
        mkdir($this->tmp . '/bin', 0o777, true);
        mkdir($this->tmp . '/work');
        file_put_contents($this->tmp . '/bin/docker', <<<'SH'
            #!/bin/sh
            case "$1" in
                run) ;;
                --version) echo 'Docker version 29.0.0, build 0'; exit 0 ;;
                *) exit 0 ;;
            esac
            # docker run --rm -v <host dir>:/app <image> install [option]
            shift 2; dir="${2%:/app}"; shift 2
            printf '%s\n' "$*" > "$ASKED"
            mkdir -p "$dir/bin"
            echo 'exit 1' > "$dir/bin/semitexa"
            : > "$dir/docker-compose.yml"
            : > "$dir/.env.default"
            echo 'SEMITEXA_APP_ID=x' > "$dir/.env"
            case "$KNOWS$*" in yes*--essential*) echo 'SEMITEXA_SKELETON=essential' >> "$dir/.env" ;; esac
            exit 0
            SH);
        chmod($this->tmp . '/bin/docker', 0o755);
    }

    protected function tearDown(): void
    {
        if ($this->tmp !== '' && is_dir($this->tmp)) {
            exec('rm -rf ' . escapeshellarg($this->tmp));
        }
    }

    #[Test]
    public function without_the_option_the_image_is_asked_as_before(): void
    {
        [$exit, $output, $asked] = $this->install('my-site');

        self::assertSame(0, $exit, $output);
        self::assertSame('semitexa/installer install', $asked);
        self::assertStringContainsString('Installing Semitexa Ultimate', $output);
        self::assertFileExists($this->tmp . '/work/my-site/.env');
    }

    #[Test]
    public function the_option_reaches_the_image(): void
    {
        [$exit, $output, $asked] = $this->install('my-site --essential');

        self::assertSame(0, $exit, $output);
        self::assertSame('semitexa/installer install --essential', $asked);
        self::assertStringContainsString('Installing Semitexa Essential', $output);
        self::assertStringNotContainsString('Unknown option', $output);
        self::assertStringContainsString('SEMITEXA_SKELETON=essential', (string) file_get_contents($this->tmp . '/work/my-site/.env'));
    }

    #[Test]
    public function an_image_that_ignores_the_option_is_refused_and_leaves_nothing(): void
    {
        [$exit, $output, $asked] = $this->install('my-site --essential', imageKnows: false);

        self::assertSame('semitexa/installer install --essential', $asked, 'the image was run');
        self::assertSame(1, $exit, $output);
        self::assertStringContainsString('does not know --essential', $output);
        self::assertDirectoryDoesNotExist($this->tmp . '/work/my-site', 'a second try must not stop on the leftover');
    }

    /** @return array{int, string, string} the exit code, what was printed, what the installer image was asked */
    private function install(string $arguments, bool $imageKnows = true): array
    {
        $asked = $this->tmp . '/asked';
        // setsid: no terminal, so the script asks nothing, wherever the tests run.
        exec(sprintf(
            'cd %s && env -u SEMITEXA_INSTALLER_IMAGE HOME=%s ASKED=%s KNOWS=%s PATH=%s:"$PATH" setsid sh %s %s </dev/null 2>&1',
            escapeshellarg($this->tmp . '/work'),
            escapeshellarg($this->tmp),
            escapeshellarg($asked),
            $imageKnows ? 'yes' : 'no',
            escapeshellarg($this->tmp . '/bin'),
            escapeshellarg(dirname(__DIR__, 3) . '/install.sh'),
            $arguments,
        ), $output, $exit);

        return [$exit, implode("\n", $output), is_file($asked) ? trim((string) file_get_contents($asked)) : ''];
    }
}
