<?php

declare(strict_types=1);

namespace Semitexa\Ultimate\Tests\Unit\Scaffold;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// verify:accept-test-change AgentsManualStaysShortTest moved to semitexa-installer (installer#143, AgentsManualPointsToOneCheckTest + the budget in AgentDocsShipWithTheInstallerTest): the docs it read are no longer here

/**
 * Step 7e of one source for bin/semitexa: semitexa/installer ships the agent
 * docs, writing each into a new project only where it has none. A copy here
 * would land in the archive the installer unpacks first and be kept, stale,
 * since scaffold:sync-docs no longer writes it (semitexa-dev#345).
 */
final class AgentDocsLeftForTheInstallerTest extends TestCase
{
    #[Test]
    public function ultimate_carries_no_agent_doc_but_keeps_its_readme_and_notes(): void
    {
        $root = \dirname(__DIR__, 3);
        $present = [];
        foreach (['AGENTS.md', 'AGENTS_DOCTRINE.md', 'AI_CONTEXT.md', 'AI_ENTRY.md', 'AI_REFERENCE.md', 'CLAUDE.md'] as $doc) {
            if (file_exists($root . '/' . $doc)) {
                $present[] = $doc;
            }
        }

        self::assertSame([], $present, 'the installer ships these; a copy here shadows it in a new project');
        self::assertFileExists($root . '/README.md');
        self::assertFileExists($root . '/AI_NOTES.md', 'the project\'s own notes: never shipped by the installer');
    }
}
