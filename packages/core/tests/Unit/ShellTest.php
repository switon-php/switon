<?php

declare(strict_types=1);

namespace Switon\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Switon\Core\Program;
use Switon\Core\Shell;

use function microtime;
use function realpath;
use function str_contains;
use function str_repeat;
use function strlen;
use function sys_get_temp_dir;

use const PHP_BINARY;

class ShellTest extends TestCase
{
    public function testOutputReturnsStdoutAndExitCode(): void
    {
        $result = Shell::of([PHP_BINARY, '-r', 'echo "ok"; exit(4);'])->output();

        $this->assertSame('ok', $result['stdout']);
        $this->assertSame(4, $result['exit']);
        $this->assertArrayNotHasKey('timeout', $result);
        $this->assertArrayNotHasKey('cancelled', $result);
    }

    public function testStderrStaysSeparateUnlessMerged(): void
    {
        $script = 'fwrite(STDERR, "err"); echo "out";';

        $split = Shell::of([PHP_BINARY, '-r', $script])->output();
        $merged = Shell::of([PHP_BINARY, '-r', $script], mergeStderr: true)->output();

        $this->assertSame('out', $split['stdout']);
        $this->assertSame('err', $split['stderr']);
        $this->assertStringContainsString('out', $merged['stdout']);
        $this->assertStringContainsString('err', $merged['stdout']);
        $this->assertSame('', $merged['stderr']);
    }

    public function testCwdIsHonored(): void
    {
        $dir = sys_get_temp_dir();
        $result = Shell::of([PHP_BINARY, '-r', 'echo getcwd();'], $dir)->output();

        $this->assertSame(realpath($dir), $result['stdout']);
    }

    public function testCeilingCutsEachStream(): void
    {
        $result = Shell::of([PHP_BINARY, '-r', 'echo str_repeat("x", 100);'], ceiling: 8)->output();

        $this->assertSame(8, strlen($result['stdout']));
    }

    public function testTimeoutStopsTheProcess(): void
    {
        $started = microtime(true);
        $result = Shell::of([PHP_BINARY, '-r', 'sleep(10);'], timeout: 1)->output();
        $elapsed = microtime(true) - $started;

        $this->assertTrue($result['timeout'] ?? false);
        $this->assertLessThan(4.0, $elapsed);
    }

    public function testTimeoutStopsAProcessThatClosedItsStreams(): void
    {
        $started = microtime(true);
        $result = Shell::of(
            [PHP_BINARY, '-r', 'fclose(STDOUT); fclose(STDERR); sleep(5);'],
            timeout: 1,
        )->output();
        $elapsed = microtime(true) - $started;

        $this->assertTrue($result['timeout'] ?? false);
        $this->assertLessThan(3.0, $elapsed);
    }

    public function testChunkCallbackStopsTheProcess(): void
    {
        $seen = '';
        $started = microtime(true);
        $result = Shell::of([PHP_BINARY, '-r', 'echo "hello"; sleep(30);'])->output(
            function (string $chunk, int $channel) use (&$seen): bool {
                if ($channel === 1) {
                    $seen .= $chunk;
                }

                return !str_contains($seen, 'hello');
            },
        );
        $elapsed = microtime(true) - $started;

        $this->assertTrue($result['stopped'] ?? false);
        $this->assertStringContainsString('hello', $seen);
        $this->assertLessThan(3.0, $elapsed);
    }

    public function testCancelBeforeOutputStopsTheProcess(): void
    {
        $shell = Shell::of([PHP_BINARY, '-r', 'sleep(10);']);
        $shell->cancel();

        $started = microtime(true);
        $result = $shell->output();
        $elapsed = microtime(true) - $started;

        $this->assertTrue($result['cancelled'] ?? false);
        $this->assertLessThan(4.0, $elapsed);
    }

    public function testMissingProgramReturnsMinusOne(): void
    {
        $result = Shell::of(['switon-shell-missing'])->output();

        $this->assertSame(-1, $result['exit']);
        $this->assertSame('', $result['stdout']);
    }

    public function testProgramRunForwardsCwdAndTimeout(): void
    {
        $dir = sys_get_temp_dir();
        $here = Program::run([PHP_BINARY, '-r', 'echo getcwd();'], false, $dir);
        $started = microtime(true);
        $slow = Program::run([PHP_BINARY, '-r', 'sleep(10);'], false, null, 1);
        $elapsed = microtime(true) - $started;

        $this->assertSame(realpath($dir), $here['output']);
        $this->assertLessThan(4.0, $elapsed);
        $this->assertNotSame(0, $slow['code']);
    }

    public function testStartedReportsWhetherProcOpenCreatedAProcess(): void
    {
        $shell = Shell::of([PHP_BINARY, '-r', 'echo 1;']);
        $this->assertTrue($shell->started());
        $shell->output();
        $this->assertFalse(Shell::of(['switon-shell-missing-binary'])->started());
        $this->assertFalse(Shell::of([])->started());
    }

    public function testEmptyArgvDoesNotStart(): void
    {
        $result = Shell::of([])->output();

        $this->assertSame(-1, $result['exit']);
        $this->assertSame('', $result['stdout']);
    }

    public function testPollStopsARunningProcess(): void
    {
        $ticks = 0;
        $started = microtime(true);
        $result = Shell::of([PHP_BINARY, '-r', 'sleep(30);'])->output(
            null,
            function () use (&$ticks): bool {
                return ++$ticks >= 2;
            },
        );

        $this->assertTrue($result['stopped'] ?? false);
        $this->assertGreaterThanOrEqual(2, $ticks);
        $this->assertLessThan(3.0, microtime(true) - $started);
    }

    public function testCeilingDropsBytesAfterTheCapIsFull(): void
    {
        $result = Shell::of(
            [PHP_BINARY, '-r', 'echo str_repeat("x", 100000);'],
            ceiling: 8,
        )->output();

        $this->assertSame(str_repeat('x', 8), $result['stdout']);
    }

    public function testStoppingDrainsBytesStillInThePipe(): void
    {
        $calls = 0;
        $result = Shell::of([PHP_BINARY, '-r', 'echo str_repeat("x", 200000); sleep(30);'])->output(
            function (string $chunk, int $channel) use (&$calls): bool {
                if ($channel !== 1 || $chunk === '') {
                    return true;
                }
                $calls++;

                return false;
            },
        );

        $this->assertTrue($result['stopped'] ?? false);
        $this->assertGreaterThan(1, $calls);
    }

    public function testTimeoutKeepsOutputWrittenBeforeTheDeadline(): void
    {
        $result = Shell::of(
            [PHP_BINARY, '-r', 'while (true) { echo str_repeat("y", 65536); }'],
            timeout: 1,
            ceiling: 65536,
        )->output();

        $this->assertTrue($result['timeout'] ?? false);
        $this->assertNotSame('', $result['stdout']);
    }
}
