<?php

declare(strict_types=1);

namespace Semitexa\Ultimate\Tests\Unit\Ci;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The site runs in an image of its own (HTTP_IMAGE=http), which has no bash and
 * no curl. So the gate asks a server that runs in another container: told where
 * that prints, it crawls it, reads what it printed, and leaves it running.
 */
final class StackSmokeAsksAServerThatRunsTest extends TestCase
{
    private string $root;

    /** @var resource|null */
    private $server = null;

    private int $port = 0;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/stack-smoke-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/tools', 0o777, true);
        mkdir($this->root . '/vendor/bin', 0o777, true);
        mkdir($this->root . '/site');
        copy(dirname(__DIR__, 3) . '/tools/stack-smoke.sh', $this->root . '/tools/stack-smoke.sh');
        file_put_contents($this->root . '/vendor/bin/semitexa', '<?php echo json_encode([["path" => "/"], ["path" => "/broken"]]);');
        // Would be started if the gate took this server for its own to start.
        file_put_contents($this->root . '/server.php', '<?php touch(__DIR__ . "/started-another");');
        file_put_contents($this->root . '/site/index.php', '<?php if ($_SERVER["REQUEST_URI"] === "/broken" && is_file(__DIR__ . "/break")) { http_response_code(500); } echo "a page";');
        $free = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($free);
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($free, false), ':'), 1);
        fclose($free);
        $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $this->port, $this->root . '/site/index.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($server);
        $this->server = $server;
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[Test]
    public function it_crawls_the_server_and_leaves_it_running(): void
    {
        file_put_contents($this->root . '/site.out', "[INFO] Server started\n");
        [$status, $said] = $this->smoke();

        self::assertSame(0, $status, $said);
        self::assertStringContainsString('first GET / 200; 6 requests, 0 skipped, 0 tolerated, 0 bad log lines', $said);
        self::assertFileDoesNotExist($this->root . '/started-another');
        self::assertSame('a page', file_get_contents("http://127.0.0.1:{$this->port}/"), 'it is not the gate\'s to stop');
    }

    #[Test]
    public function what_the_server_printed_counts(): void
    {
        file_put_contents($this->root . '/site.out', "PHP Fatal error:  Uncaught Error: Class \"Imagick\" not found\n");
        [$status, $said] = $this->smoke();

        self::assertSame(1, $status, $said);
        self::assertStringContainsString('0 tolerated, 1 bad log lines', $said);
    }

    #[Test]
    public function a_page_that_answers_500_fails_it(): void
    {
        file_put_contents($this->root . '/site.out', '');
        touch($this->root . '/site/break');
        [$status, $said] = $this->smoke();

        self::assertSame(1, $status, $said);
        self::assertMatchesRegularExpression('#^\s+/broken\s+GET\s+500\s+FAIL$#m', $said);
    }

    /** Else a mistyped name would be a server that never complains. */
    #[Test]
    public function without_the_file_nothing_is_said_to_pass(): void
    {
        [$status, $said] = $this->smoke();

        self::assertSame(1, $status, $said);
        self::assertStringContainsString('site.out is not there', $said);
    }

    #[Test]
    public function a_file_it_may_not_read_is_no_silent_server(): void
    {
        file_put_contents($this->root . '/site.out', "PHP Fatal error:  Uncaught Error\n");
        chmod($this->root . '/site.out', 0);
        [$status, $said] = $this->smoke();

        self::assertSame(1, $status, $said);
        // Root reads it all the same, and finds the error.
        self::assertMatchesRegularExpression('/site\.out is not there or not readable|1 bad log lines/', $said);
    }

    /** @return array{int, string} */
    private function smoke(): array
    {
        exec(sprintf(
            'cd %s && env SEMITEXA_SMOKE_STAGES=server SEMITEXA_SMOKE_WORKDIR=work SEMITEXA_SMOKE_SERVER_OUT=site.out SWOOLE_PORT=%d PHP=%s bash tools/stack-smoke.sh 2>&1',
            escapeshellarg($this->root),
            $this->port,
            escapeshellarg(PHP_BINARY),
        ), $out, $status);

        return [$status, implode("\n", $out)];
    }
}
