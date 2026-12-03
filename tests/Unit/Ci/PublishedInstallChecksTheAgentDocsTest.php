<?php

declare(strict_types=1);

namespace Semitexa\Ultimate\Tests\Unit\Ci;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Step 7e of one source for bin/semitexa: a new project gets the six agent docs
 * from semitexa/installer, not from ultimate's archive. Release 2026.12.03.0000
 * was checked by hand for it (Fable's condition); the published install now
 * checks it on every release. agent_docs() is run as the script has it.
 */
final class PublishedInstallChecksTheAgentDocsTest extends TestCase
{
    private const DOCS = ['AGENTS.md', 'AGENTS_DOCTRINE.md', 'AI_CONTEXT.md', 'AI_ENTRY.md', 'AI_REFERENCE.md', 'CLAUDE.md'];

    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/agent-docs-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/vendor/semitexa/installer/scaffold', 0777, true);
        foreach (self::DOCS as $doc) {
            file_put_contents($this->tmp . '/vendor/semitexa/installer/scaffold/' . $doc, "# {$doc}\n");
            copy($this->tmp . '/vendor/semitexa/installer/scaffold/' . $doc, $this->tmp . '/' . $doc);
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    #[Test]
    public function the_installers_six_docs_pass(): void
    {
        [$exit, $out] = $this->agentDocs();

        self::assertSame(0, $exit, $out);
        self::assertStringContainsString("the six agent docs are the installer's", $out);
    }

    #[Test]
    public function a_missing_doc_fails_and_is_named(): void
    {
        unlink($this->tmp . '/AI_CONTEXT.md');

        [$exit, $out] = $this->agentDocs();

        self::assertSame(1, $exit, $out);
        self::assertStringContainsString('AI_CONTEXT.md: missing or empty in the new project', $out);
    }

    /** The failure 7e guards against: a stale copy from somewhere else kept instead of the installer's. */
    #[Test]
    public function a_copy_that_is_not_the_installers_fails(): void
    {
        file_put_contents($this->tmp . '/CLAUDE.md', "> Scaffold doc (`semitexa/ultimate`).\n");

        [$exit, $out] = $this->agentDocs();

        self::assertSame(1, $exit, $out);
        self::assertStringContainsString('CLAUDE.md: differs from the copy semitexa/installer ships', $out);
    }

    #[Test]
    public function no_installer_copy_to_compare_with_is_a_failure_not_a_pass(): void
    {
        unlink($this->tmp . '/vendor/semitexa/installer/scaffold/AGENTS.md');

        [$exit, $out] = $this->agentDocs();

        self::assertSame(1, $exit, $out);
        self::assertStringContainsString('ships no AGENTS.md to compare with', $out);
    }

    #[Test]
    public function the_stage_runs_after_the_pins(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/tools/published-install.sh');

        self::assertMatchesRegularExpression('/^\[ -z "\$EXPECT_VERSION" \] \|\| stage pins pins\nstage agent-docs agent_docs$/m', $script);
    }

    /** @return array{int, string} */
    private function agentDocs(): array
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/tools/published-install.sh');
        self::assertSame(1, preg_match('/^agent_docs\(\) \{\n.*?^\}$/ms', $script, $m), 'published-install.sh has no agent_docs()');

        $run = 'PROJECT=' . escapeshellarg($this->tmp) . "\n" . $m[0] . "\nagent_docs\n";
        exec('bash -c ' . escapeshellarg($run) . ' 2>&1', $output, $exit);

        return [$exit, implode("\n", $output)];
    }
}
