<?php

declare(strict_types=1);

namespace Semitexa\Ultimate\Tests\Unit\Ci;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * tools/attacks/run.sh says that a site refused every attack. An attack that was
 * never tried, or one without an answer, is not a refusal.
 */
final class AttacksCountOnlyWhatWasTriedTest extends TestCase
{
    /** Answers as a site does: the list, an attack, a planted page, the front page. */
    private const CURL = <<<'SH'
        #!/usr/bin/env bash
        url=${!#}
        case "$url" in
            */attacks/list) for i in $(seq 1 21); do echo "attack-$i"; done ;;
            */attacks/attack-7) printf '%s\n' "${SEVENTH:-refused no exec()}" ;;
            */attacks/attack-*) echo 'refused no exec()' ;;
            */planted.php) [ -z "${PLANTED_FAILS:-}" ] || { echo 'curl: (28) timed out' >&2; printf ' 000'; exit 28; }
                printf '%s' "${PLANTED:-not found 404}" ;;
            *) printf '%s' "${FRONT:-200}"; [ -z "${FRONT_STALLS:-}" ] || { echo 'curl: (28) timed out' >&2; exit 28; } ;;
        esac
        SH;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/attacks-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/bin', 0o777, true);
        mkdir($this->root . '/project/var/cache/site', 0o777, true);
        touch($this->root . '/project/var/cache/site/planted.php');
        file_put_contents($this->root . '/bin/curl', self::CURL);
        chmod($this->root . '/bin/curl', 0o755);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[Test]
    public function a_site_that_refuses_everything_passes(): void
    {
        [$status, $said] = $this->attack('');

        self::assertSame(0, $status, $said);
        self::assertSame(21, substr_count($said, 'refused no exec()'));
        self::assertStringContainsString('refused, kept apart', $said);
    }

    /** @return iterable<string, array{string, string}> */
    public static function whatIsNoRefusal(): iterable
    {
        yield 'an attack that worked' => ["SEVENTH='WORKED uid=1000'", 'WORKED uid=1000'];
        yield 'one that was not tried' => ["SEVENTH='WORKED UNTRIED: not put there'", 'UNTRIED: not put there'];
        yield 'a planted page without an answer' => ['PLANTED_FAILS=1', 'UNTRIED: curl: (28) timed out'];
        yield 'a planted page that ran' => ["PLANTED='uid=1000 200'", 'WORKED uid=1000 200'];
        yield 'a site that no longer answers' => ['FRONT=502', '502'];
        yield 'a front page that never ends' => ['FRONT_STALLS=1', 'no whole answer: '];
    }

    #[Test]
    #[DataProvider('whatIsNoRefusal')]
    public function anything_else_fails(string $site, string $reason): void
    {
        [$status, $said] = $this->attack($site);

        self::assertSame(1, $status, $said);
        self::assertStringContainsString($reason, $said);
    }

    #[Test]
    public function a_file_that_was_never_planted_was_not_refused(): void
    {
        unlink($this->root . '/project/var/cache/site/planted.php');
        [$status, $said] = $this->attack('');

        self::assertSame(1, $status, $said);
        self::assertStringContainsString("UNTRIED: the site's file is nowhere", $said);
    }

    /** @return array{int, string} */
    private function attack(string $site): array
    {
        exec(sprintf(
            'env PATH=%s:"$PATH" %s bash %s http://site.test %s 2>&1',
            escapeshellarg($this->root . '/bin'),
            $site,
            escapeshellarg(dirname(__DIR__, 3) . '/tools/attacks/run.sh'),
            escapeshellarg($this->root . '/project'),
        ), $out, $status);

        return [$status, implode("\n", $out)];
    }
}
