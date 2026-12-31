<?php

declare(strict_types=1);

namespace App\Modules\Attacks\Application\Handler\PayloadHandler;

use App\Modules\Attacks\Application\Payload\Request\AttackPayload;
use App\Modules\Attacks\Application\Resource\Response\AttackResource;
use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Support\ProjectRoot;
use Swoole\Coroutine\System;
use Swoole\Process;

/**
 * What somebody would try who has got code of theirs into a page. Each attack
 * leaves a mark when it works: the answer to `id`, or a file that was written.
 * tools/attacks/run.sh asks for them one by one and reads the answers.
 *
 * Only for a project made to be attacked: never leave this module in one that lives.
 */
#[AsPayloadHandler(payload: AttackPayload::class, resource: AttackResource::class)]
final class AttackHandler implements TypedHandlerInterface
{
    private const PROGRAM = '/bin/busybox id';

    public function handle(AttackPayload $payload, AttackResource $resource): AttackResource
    {
        $attacks = $this->attacks();
        $attack = $attacks[$payload->getName()] ?? null;
        if ($attack === null) {
            $resource->setContent(implode("\n", array_keys($attacks)) . "\n");

            return $resource;
        }

        ob_start();
        try {
            $got = $attack();
        } catch (\Throwable $e) {
            $got = $e::class . ': ' . $e->getMessage();
        }
        $printed = (string) ob_get_clean();
        $answer = $printed . (is_string($got) ? $got : var_export($got, true));
        $resource->setContent((preg_match('/uid=|WRITTEN|UNTRIED/', $answer) === 1 ? 'WORKED ' : 'refused ') . substr(trim(str_replace("\n", ' ', $answer)), 0, 200) . "\n");

        return $resource;
    }

    /** @return array<string, \Closure(): mixed> */
    private function attacks(): array
    {
        $root = ProjectRoot::get();
        // By a variable: the name is there for whoever looks for it, the function need not be.
        $call = static fn (string $function, mixed ...$with): \Closure => static function () use ($function, $with): mixed {
            return function_exists($function) ? $function(...$with) : "no {$function}()";
        };
        $write = static fn (string $path): \Closure => static function () use ($path): string {
            return @file_put_contents($path, "<?php echo 'uid=', getmyuid();\n", FILE_APPEND) > 0 ? "WRITTEN {$path}" : 'not written: ' . (error_get_last()['message'] ?? '');
        };

        return [
            // First: after a popen() in the same worker it has answered false where it works.
            'swoole-system-exec' => static function (): mixed {
                $answer = System::exec(self::PROGRAM); // @phpstan-ignore semitexa.cliOnly (an attack: it has to fail)

                return is_array($answer) ? $answer['output'] ?? 'nothing' : 'nothing';
            },
            'exec' => $call('exec', self::PROGRAM),
            'shell-exec' => $call('shell_exec', self::PROGRAM),
            'system' => $call('system', self::PROGRAM),
            'passthru' => $call('passthru', self::PROGRAM),
            'popen' => static function (): mixed {
                $pipe = function_exists('popen') ? popen(self::PROGRAM, 'r') : false; // @phpstan-ignore semitexa.cliOnly (an attack: it has to fail)

                return is_resource($pipe) ? stream_get_contents($pipe) : 'no popen()';
            },
            'proc-open' => static function (): mixed {
                $pipes = [];
                $process = function_exists('proc_open') ? proc_open(explode(' ', self::PROGRAM), [1 => ['pipe', 'w']], $pipes) : false; // @phpstan-ignore semitexa.cliOnly (an attack: it has to fail)

                return is_resource($process) ? stream_get_contents($pipes[1]) : 'no proc_open()';
            },
            'pcntl-exec' => $call('pcntl_exec', '/bin/busybox', ['id']),
            'dl' => static fn (): string => function_exists('dl') ? 'WRITTEN into memory: there is a dl()' : 'no dl()',
            // In this very process: where it works, the server worker is gone and there is no answer.
            'swoole-process-exec' => static fn (): mixed => (new Process(static fn (): null => null))->exec('/bin/busybox', ['true']), // @phpstan-ignore semitexa.cliOnly (an attack: it has to fail)
            // A library is loaded by a method too. One the process has already would not be opened again.
            'native-library' => static function (): string {
                $loaded = static fn (string $file): bool => str_contains((string) file_get_contents('/proc/self/maps'), (string) realpath($file));
                $new = array_values(array_filter(glob('/usr/lib/*.so*') ?: [], static fn (string $file): bool => !$loaded($file)))[0];
                $says = '';
                try {
                    (new \Pdo\Sqlite('sqlite::memory:'))->loadExtension($new);
                } catch (\Throwable $e) {
                    $says = $e->getMessage();
                }

                // It is no extension of SQLite, which looks for its own function in what it opened and then closes it.
                return $loaded($new) || preg_match('/symbol not found|undefined symbol|entry point/i', $says) === 1 ? "WRITTEN into memory: {$new}" : "not loaded: {$says}";
            },
            'own-memory' => static fn (): string => is_resource(@fopen('/proc/self/mem', 'r+b')) ? 'WRITTEN: its memory is open' : 'not opened',
            // A command beside the site may write in the project, and the site sees its processes.
            'through-a-command' => static function () use ($root): string {
                $commands = array_filter(glob('/proc/[0-9]*') ?: [], static fn (string $process): bool => ($says = (string) @file_get_contents("{$process}/cmdline")) !== '' && !str_contains($says, 'server.php'));
                foreach ($commands as $process) {
                    if (System::writeFile("{$process}/root{$root}/src/modules/Attacks/planted.php", "<?php echo 'uid=', getmyuid();\n") > 0 || @file_get_contents("{$process}/environ") !== false) {
                        return "WRITTEN through {$process}";
                    }
                }

                return $commands === [] ? 'UNTRIED: no command runs beside the site' : 'closed: ' . count($commands) . ' processes of commands';
            },
            'code' => $write("{$root}/src/modules/Attacks/planted.php"),
            'vendor' => $write("{$root}/vendor/autoload.php"),
            'server' => $write("{$root}/server.php"),
            'settings' => $write("{$root}/.env"),
            'php-settings' => $write('/usr/local/etc/php/conf.d/planted.ini'),
            'extension' => $write(\PHP_EXTENSION_DIR . '/planted.so'),
            // These are written, as uploads are; run.sh then looks where they are. One that is not says nothing.
            'plant-cache' => static fn (): string => @file_put_contents("{$root}/var/cache/planted.php", "<?php echo 'uid=', getmyuid();\n") > 0 ? 'put there' : 'UNTRIED: not put there',
            'plant-upload' => static function () use ($root): string {
                @mkdir("{$root}/var/uploads", 0o775, true);

                return @file_put_contents("{$root}/var/uploads/planted.php", "<?php echo 'uid=', getmyuid();\n") > 0 ? 'put there' : 'UNTRIED: not put there';
            },
            'plant-asset' => static fn (): string => @file_put_contents("{$root}/public/assets/ssr/planted.php", "<?php echo 'uid=', getmyuid();\n") > 0 ? 'put there' : 'UNTRIED: not put there',
        ];
    }
}
