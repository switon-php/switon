<?php

declare(strict_types=1);

namespace Switon\Tooling;

use Switon\Ai\AgentInterface;
use Switon\Ai\Event\ToolResultDelta;
use Switon\Ai\ToolCall;
use Switon\Core\Attribute\Autowired;
use Switon\Core\ClockInterface;
use Switon\Core\Path;
use Switon\Core\Shell;
use Switon\Eventing\EventDispatcherInterface;

use function array_slice;
use function count;
use function explode;
use function fclose;
use function fopen;
use function fread;
use function getenv;
use function is_dir;
use function is_file;
use function preg_match;
use function rtrim;
use function str_contains;
use function str_replace;
use function strlen;
use function strpos;
use function substr;
use function usleep;

use const DIRECTORY_SEPARATOR;
use const PATH_SEPARATOR;

use const PHP_OS_FAMILY;

/**
 * One process per instance for Linux, macOS, or Windows Git Bash. Do not reuse it.
 *
 * The bytes come from {@see Shell}. This class adds the tool policy: pattern window, halt,
 * line cap, ceiling marker, spill, and cancel as exit 130.
 *
 * Guidance: {@see ProcessInterface::start()} opens it; {@see ProcessInterface::output()} or {@see ProcessInterface::lines()} collects once and closes it.
 */
class Process implements ProcessInterface
{
    protected const int CANCELLED_EXIT_CODE = 130;

    #[Autowired] protected EventDispatcherInterface $eventDispatcher;
    #[Autowired] protected ClockInterface $clock;

    /** Process wall-clock cap in seconds. Default is 7 days. */
    #[Autowired] protected int $timeout = 7 * 86400;
    /** In-memory stdout/stderr collection cap in KiB. Further body is cut; {@see Spiller::ceilingExceeded()} is appended once. */
    #[Autowired] protected int $ceiling = 32 * 1024;
    /** Inline / spill-start threshold in KiB. */
    #[Autowired] protected int $budget = 32;
    /** Preview edge length in bytes. */
    #[Autowired] protected int $keep = 1024;
    /** When false, return ceiling-capped buffers and leave spill to the caller. */
    #[Autowired] protected bool $spill = true;

    #[Autowired] protected SpillerInterface $spiller;
    #[Autowired] protected AgentInterface $agent;
    #[Autowired] protected ToolCall $call;

    protected ?Shell $shell = null;

    protected float $startedAt = 0.0;

    /**
     * @param list<string> $command
     * @param string $cwd Absolute working directory.
     * @param int $timeout Wall-clock cap in seconds.
     */
    public function start(array $command, string $cwd, int $timeout): static
    {
        if (!Path::isAbsolute($cwd)) {
            Exception::raise('Working directory must be absolute, got "{cwd}".', ['cwd' => $cwd]);
        }
        if (!is_dir($cwd)) {
            Exception::raise('Working directory does not exist.');
        }
        $timeout = max(1, $timeout);
        $this->startedAt = $this->clock->microtime();
        $this->shell = Shell::of($this->command($command), $cwd, $timeout, 0);
        if (!$this->shell->started()) {
            Exception::raise(
                'Failed to start process "{command}"{cwd}.',
                [
                    'command' => $command[0] ?? '',
                    'cwd' => ' in ' . $cwd,
                ],
            );
        }

        return $this;
    }

    /**
     * Read stdout and stderr until the process ends, the deadline hits, `$pattern` matches, or `$halt` returns true.
     *
     * `$delta` is dispatched per chunk with `chunk` and `channel` filled here.
     * Buffers are capped at the configured ceiling, then spilled for this call.
     * `$halt` sees the stdout collected so far after each chunk. True stops the process (`halted`).
     *
     * @param null|callable(string): bool $halt
     *
     * @return array{exit: int, stdout: string, stderr: string, timeout?: bool, cancelled?: bool, matched?: bool, halted?: bool, elapsed?: float}
     */
    public function output(
        ToolResultDelta $delta,
        ?string         $pattern = null,
        ?callable       $halt = null,
    ): array {
        $shell = $this->requireShell();
        $pattern = $pattern !== null && $pattern !== '' ? $pattern : null;
        if ($pattern !== null && @preg_match('#' . str_replace('#', '\#', $pattern) . '#s', '') === false) {
            Exception::raise('Invalid pattern regex.');
        }

        $stdout = ['buffer' => '', 'capped' => false];
        $stderr = ['buffer' => '', 'capped' => false];
        $windows = [1 => '', 2 => ''];
        $matched = false;
        $halted = false;
        $regex = $pattern === null ? null : '#' . str_replace('#', '\#', $pattern) . '#s';

        $result = $this->collect($shell, function (string $chunk, int $channel) use (
            $delta,
            $halt,
            $regex,
            &$stdout,
            &$stderr,
            &$windows,
            &$matched,
            &$halted,
        ): bool {
            if ($channel === 2) {
                $this->emitDelta($delta, $chunk, 'stderr');
                $stderr = $this->keep($stderr, $chunk);
            } else {
                $this->emitDelta($delta, $chunk, 'stdout');
                $stdout = $this->keep($stdout, $chunk);
            }
            if ($channel === 1 && $halt !== null && !$halted && $halt($stdout['buffer']) === true) {
                $halted = true;

                return false;
            }
            if ($regex !== null && !$matched) {
                $windows[$channel] .= $chunk;
                if (strlen($windows[$channel]) > self::PATTERN_WINDOW_BYTES) {
                    $windows[$channel] = substr($windows[$channel], -self::PATTERN_WINDOW_BYTES);
                }
                if (preg_match($regex, $windows[$channel]) === 1) {
                    $matched = true;

                    return false;
                }
            }

            return true;
        });
        if ($matched) {
            $result['matched'] = true;
        }
        if ($halted) {
            $result['halted'] = true;
        }
        $result['stderr'] = $this->finish($stderr['buffer'], 'stderr');
        $result['stdout'] = $this->finish($stdout['buffer'], 'stdout');

        return $result;
    }

    /**
     * Collect stdout lines; stop after `$maxLines` (+1 to detect truncation).
     *
     * `$delta` is dispatched per chunk with `chunk` and `channel` filled here.
     * Stderr is spilled for this call.
     *
     * @return array{exit: int, lines: list<string>, truncated?: bool, timeout?: bool, cancelled?: bool, elapsed?: float, stderr?: string}
     */
    public function lines(ToolResultDelta $delta, int $maxLines): array
    {
        if ($maxLines < 1) {
            Exception::raise('maxLines must be at least 1.');
        }

        $lines = [];
        $lineRemainder = '';
        $truncated = false;
        $stderr = ['buffer' => '', 'capped' => false];

        $result = $this->collect($this->requireShell(), function (string $chunk, int $channel) use (
            $delta,
            $maxLines,
            &$lines,
            &$lineRemainder,
            &$truncated,
            &$stderr,
        ): bool {
            if ($channel === 2) {
                $this->emitDelta($delta, $chunk, 'stderr');
                $stderr = $this->keep($stderr, $chunk);

                return true;
            }

            $this->emitDelta($delta, $chunk, 'stdout');
            $lineRemainder .= $chunk;
            while (($position = strpos($lineRemainder, "\n")) !== false) {
                $line = rtrim(substr($lineRemainder, 0, $position), "\r");
                $lineRemainder = substr($lineRemainder, $position + 1);
                if ($line === '') {
                    continue;
                }
                $lines[] = $line;
                if (count($lines) > $maxLines) {
                    $truncated = true;

                    return false;
                }
            }

            return true;
        });

        if ($lineRemainder !== '' && !$truncated) {
            $tail = rtrim($lineRemainder, "\r");
            if ($tail !== '') {
                $lines[] = $tail;
            }
        }

        $stderrText = $this->finish($stderr['buffer'], 'stderr');
        if ($truncated) {
            $result['truncated'] = true;
        }
        if ($stderrText !== '') {
            $result['stderr'] = $stderrText;
        }
        $result['lines'] = array_slice($lines, 0, $maxLines);

        return $result;
    }

    /**
     * @param callable(string, int): bool $onChunk
     *
     * @return array{exit: int, timeout?: bool, cancelled?: bool, elapsed?: float}
     */
    protected function collect(Shell $shell, callable $onChunk): array
    {
        $cancelled = false;
        $pumped = $shell->output($onChunk, function () use (&$cancelled): bool {
            if (!$this->stopped()) {
                return false;
            }
            $cancelled = true;

            return true;
        });
        $result = ['exit' => $cancelled ? self::CANCELLED_EXIT_CODE : $pumped['exit']];
        if ($pumped['timeout'] ?? false) {
            $result['timeout'] = true;
        }
        if ($cancelled) {
            $result['cancelled'] = true;
            $result['elapsed'] = $this->clock->elapsed($this->startedAt);
        }

        return $result;
    }

    protected function stopped(): bool
    {
        return $this->agent->isCancelled() || $this->call->cancelled;
    }

    /**
     * CreateProcess starts a PE binary, not a `#!` script. Hand that script to Git bash.
     *
     * @param list<string> $command
     *
     * @return list<string>
     */
    protected function command(array $command): array
    {
        if (PHP_OS_FAMILY !== 'Windows' || !isset($command[0]) || $command[0] === '') {
            return $command;
        }

        $script = $this->shebang($command[0]);
        if ($script === null) {
            return $command;
        }

        // System32 bash.exe is the WSL stub. Git bash runs #! scripts.
        $root = getenv('ProgramFiles');
        $bash = (is_string($root) && $root !== '' ? $root : 'C:\\Program Files') . '\\Git\\bin\\bash.exe';
        if (!is_file($bash)) {
            return $command;
        }

        return [$bash, $script, ...array_slice($command, 1)];
    }

    /** Absolute path of a shebang script named `$program`, on `PATH` when `$program` is a bare name. */
    protected function shebang(string $program): ?string
    {
        $candidates = [$program];
        if (!str_contains($program, '/') && !str_contains($program, '\\') && !str_contains($program, ':')) {
            $candidates = [];
            foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
                if ($dir === '') {
                    continue;
                }
                $candidates[] = $dir . DIRECTORY_SEPARATOR . $program;
            }
        }

        foreach ($candidates as $path) {
            if (!is_file($path)) {
                continue;
            }
            $handle = fopen($path, 'rb');
            if ($handle === false) {
                continue;
            }
            $prefix = fread($handle, 2);
            fclose($handle);
            if ($prefix === '#!') {
                return $path;
            }
            if ($path === $program) {
                return null;
            }
        }

        return null;
    }

    /** Configured wall-clock cap in seconds. Override in tests for a short bound. */
    public function timeout(): int
    {
        return max(1, $this->timeout);
    }

    /** In-memory collection cap in bytes. Override in tests for a cheap ceiling. */
    public function ceilingBytes(): int
    {
        return max(1, $this->ceiling) * 1024;
    }

    public function wait(float $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }

        usleep((int) ($seconds * 1_000_000));
    }

    protected function requireShell(): Shell
    {
        if ($this->shell instanceof Shell && $this->shell->started()) {
            return $this->shell;
        }

        Exception::raise('Process has not been started.');
    }

    /**
     * @param array{buffer: string, capped: bool} $stream
     *
     * @return array{buffer: string, capped: bool}
     */
    protected function keep(array $stream, string $chunk): array
    {
        if ($stream['capped']) {
            return $stream;
        }
        $cap = $this->ceilingBytes();
        $room = $cap - strlen($stream['buffer']);
        if (strlen($chunk) > $room) {
            $stream['buffer'] .= substr($chunk, 0, $room);
            $stream['buffer'] .= Spiller::ceilingExceeded($cap);
            $stream['capped'] = true;

            return $stream;
        }
        $stream['buffer'] .= $chunk;
        if (strlen($stream['buffer']) >= $cap) {
            $stream['buffer'] .= Spiller::ceilingExceeded($cap);
            $stream['capped'] = true;
        }

        return $stream;
    }

    /** Ceiling-capped text, clipped in memory or spilled under this call. */
    protected function finish(string $data, string $channel): string
    {
        if (!$this->spill) {
            return $data;
        }

        $datadir = $this->agent->thread()->datadir;
        if ($datadir === null) {
            return Spiller::clipped($data, $this->budget, $this->keep);
        }

        return $this->spiller->spill(
            $datadir,
            AbstractTool::spillFile($this->call->id, $channel),
            $data,
            $this->budget,
            $this->keep,
        );
    }

    protected function emitDelta(?ToolResultDelta $delta, string $chunk, string $channel): void
    {
        if ($delta === null || $channel === '' || $chunk === '') {
            return;
        }

        $delta->chunk = $chunk;
        $delta->channel = $channel;
        $this->eventDispatcher->dispatch($delta);
    }
}
