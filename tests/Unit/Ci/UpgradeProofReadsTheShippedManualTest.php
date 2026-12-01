<?php

declare(strict_types=1);

namespace Semitexa\Ultimate\Tests\Unit\Ci;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The upgrade proof (tools/upgrade-from-previous.sh, run by published-install
 * on every release tag) asks whether an edited CLAUDE.md got the new release's
 * manual beside it as .new. It compared with semitexa/update's copy, which
 * step 7c of one source for bin/semitexa removes: the first release with 7c
 * would have failed the proof (Fable's review of update#132). The copy update
 * hands a project is the installer's from 7b, update's own before.
 *
 * edit_kept() is run as the script has it, with the app container's php
 * replaced by the local one in a throwaway project.
 */
final class UpgradeProofReadsTheShippedManualTest extends TestCase
{
    private const BEFORE = "# CLAUDE.md as installed\n";
    private const NEWER = "# CLAUDE.md of the new release\n";

    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/upgrade-proof-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/p', 0777, true);
        file_put_contents($this->tmp . '/CLAUDE.md.before', self::BEFORE);
        file_put_contents($this->tmp . '/p/CLAUDE.md', self::BEFORE . "upgrade-marker\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    #[Test]
    public function the_installers_newer_manual_without_a_new_file_fails_the_proof_even_when_updates_old_copy_matches(): void
    {
        // Between 7b and 7c both ship it, and the installer's is the one a project gets.
        $this->ship('installer/scaffold', self::NEWER);
        $this->ship('update/resources/scaffold', self::BEFORE);

        [$exit, $out] = $this->editKept();

        self::assertSame(1, $exit, $out);
        self::assertStringContainsString('no CLAUDE.md.new was written', $out);
    }

    #[Test]
    public function after_7c_the_installers_copy_alone_is_read(): void
    {
        $this->ship('installer/scaffold', self::NEWER);
        file_put_contents($this->tmp . '/p/CLAUDE.md.new', self::NEWER);

        [$exit, $out] = $this->editKept();

        self::assertSame(0, $exit, $out);
        self::assertStringContainsString('the edit survived; .new: written', $out);
    }

    #[Test]
    public function a_release_before_7b_is_read_from_update_as_before(): void
    {
        $this->ship('update/resources/scaffold', self::BEFORE);

        [$exit, $out] = $this->editKept();

        self::assertSame(0, $exit, $out);
        self::assertStringContainsString('the edit survived; .new: not needed', $out);
    }

    #[Test]
    public function no_shipped_manual_anywhere_is_a_check_that_could_not_run(): void
    {
        [$exit, $out] = $this->editKept();

        self::assertSame(1, $exit, $out);
        self::assertStringContainsString('the .new check cannot run', $out);
    }

    private function ship(string $dir, string $content): void
    {
        mkdir($this->tmp . '/p/vendor/semitexa/' . $dir, 0777, true);
        file_put_contents($this->tmp . '/p/vendor/semitexa/' . $dir . '/CLAUDE.md', $content);
    }

    /** @return array{int, string} */
    private function editKept(): array
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/tools/upgrade-from-previous.sh');
        self::assertSame(1, preg_match('/^edit_kept\(\) \{\n.*?^\}$/ms', $script, $m), 'upgrade-from-previous.sh has no edit_kept()');

        $run = 'PROJECT=' . escapeshellarg($this->tmp . '/p') . ' WORKDIR=' . escapeshellarg($this->tmp)
            . " MARKER=upgrade-marker TO=next\n"
            . 'app_php() { php "$@"; }' . "\n"
            . $m[0] . "\nedit_kept\n";
        exec('bash -c ' . escapeshellarg($run) . ' 2>&1', $output, $exit);

        return [$exit, implode("\n", $output)];
    }
}
