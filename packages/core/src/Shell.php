<?php

declare(strict_types=1);

namespace Switon\Core;

use function fclose;
use function fopen;
use function fread;
use function fseek;
use function ftell;
use function function_exists;
use function is_int;
use function is_resource;
use function is_string;
use function microtime;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function stream_get_meta_data;
use function stream_set_blocking;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use function usleep;

use const PHP_OS_FAMILY;

/**
 * One external process with a handle: read it once, stop it from another coroutine.
 *
 * `switon/tooling`'s `Process` reads through this pump and adds pattern matching, halt, and spill
 * on top. Started by {@see Program::shell()}; {@see Program::run()} is this class read to the end.
 *
 * Guidance: one instance per command. `output()` may run once; `cancel()` from another coroutine
 * stops it within one tick.
 */
final class Shell
{
    /** Poll interval: how long `cancel()` and the deadline wait to be noticed. */
    protected const float TICK_SECONDS = 0.01;

    protected const int READ_BYTES = 65536;

    /** @var resource|null */
    protected $process = null;

    /** @var array<int, resource> */
    protected array $pipes = [];

    /** @var list<string> Windows capture files: stdout, stderr. */
    protected array $capture = [];

    protected bool $mergeStderr = false;
    protected bool $cancelled = false;
    protected int $timeout = 0;
    protected float $deadline = 0.0;
    protected int $ceiling = 0;
    protected int $pid = 0;
    protected string $stdout = '';
    protected string $stderr = '';

    /**
     * Exit code from the first `proc_get_status()` after the process leaves `running`.
     * A later call reports `-1`, and a Swoole-hooked `proc_close()` often reports `0`.
     */
    protected ?int $statusExit = null;

    protected bool $statusSeen = false;

    private function __construct()
    {
    }

    /**
     * Start `$argv` now; nothing is read until {@see output()}.
     *
     * `$cwd` null keeps the current directory. `$timeout` 0 means no deadline. `$ceiling` 0 keeps
     * every byte; a positive value cuts each stream at that many bytes.
     *
     * @param list<string> $argv
     */
    public static function of(
        array $argv,
        ?string $cwd = null,
        int $timeout = 0,
        int $ceiling = 0,
        bool $mergeStderr = false,
    ): self {
        $shell = new self();
        $shell->timeout = $timeout > 0 ? $timeout : 0;
        $shell->ceiling = $ceiling > 0 ? $ceiling : 0;
        $shell->mergeStderr = $mergeStderr;
        $shell->open($argv, $cwd);

        return $shell;
    }

    /** False when `proc_open` did not start a process. */
    public function started(): bool
    {
        return is_resource($this->process);
    }

    /**
     * Read both streams until the process ends, the deadline hits, `cancel()` is set, or a callback stops it.
     *
     * `$onChunk` is `(string $chunk, int $channel): bool` with channel `1` stdout and `2` stderr. It sees
     * every byte. Returning `false` kills the process and sets `stopped`. `$ceiling` then does not apply:
     * the caller keeps the bytes, and `stdout` / `stderr` on the result stay empty.
     *
     * `$poll` is `(): bool`, checked once a tick after the read. `true` stops the same way as `$onChunk`.
     * A pipe at EOF does not finish the read while the process is still running, so a redirected `exec`
     * still honors the deadline and `cancel()`.
     *
     * `exit` `-1` means the program did not start. `timeout` / `cancelled` / `stopped` appear only when
     * they ended the read. With `$mergeStderr` and no `$onChunk`, stderr arrives in `stdout`.
     *
     * @param null|callable(string, int): bool $onChunk
     * @param null|callable(): bool $poll
     *
     * @return array{exit: int, stdout: string, stderr: string, timeout?: bool, cancelled?: bool, stopped?: bool}
     */
    public function output(?callable $onChunk = null, ?callable $poll = null): array
    {
        if (!is_resource($this->process)) {
            return ['exit' => -1, 'stdout' => '', 'stderr' => ''];
        }

        [$timeout, $cancelled, $stopped] = $this->pump($onChunk, $poll);

        $this->releasePipes();
        $this->reapExitCode();
        $closed = proc_close($this->process);
        $this->process = null;
        $this->removeCapture();

        $result = [
            'exit' => $this->statusExit ?? ProcessTree::exitCode($closed),
            'stdout' => $this->stdout,
            'stderr' => $this->stderr,
        ];
        if ($timeout) {
            $result['timeout'] = true;
        }
        if ($cancelled) {
            $result['cancelled'] = true;
        }
        if ($stopped) {
            $result['stopped'] = true;
        }

        return $result;
    }

    /**
     * Ask the running process to stop, killing it and its descendants.
     *
     * Safe from another coroutine; `output()` returns within one tick with `cancelled`. No-op once
     * the read has finished.
     */
    public function cancel(): void
    {
        $this->cancelled = true;
    }

    /**
     * @param list<string> $argv
     */
    protected function open(array $argv, ?string $cwd): void
    {
        if ($argv === [] || !function_exists('proc_open')) {
            return;
        }

        $this->deadline = $this->timeout > 0 ? microtime(true) + $this->timeout : 0.0;
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        if (PHP_OS_FAMILY === 'Windows') {
            // Git Bash does not deliver pipe reads reliably. Capture to files and tail them.
            $stdout = tempnam(sys_get_temp_dir(), 'switon-shell-out-');
            $stderr = tempnam(sys_get_temp_dir(), 'switon-shell-err-');
            if (!is_string($stdout) || !is_string($stderr)) {
                if (is_string($stdout)) {
                    @unlink($stdout);
                }
                if (is_string($stderr)) {
                    @unlink($stderr);
                }

                return;
            }
            $this->capture = [$stdout, $stderr];
            $descriptors = [0 => ['pipe', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']];
        }

        $pipes = [];
        $process = @proc_open(
            $argv,
            $descriptors,
            $pipes,
            $cwd !== null && $cwd !== '' ? $cwd : null,
            null,
            ['bypass_shell' => true],
        );
        if (!is_resource($process)) {
            $this->removeCapture();

            return;
        }

        $this->process = $process;
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        $status = proc_get_status($process);
        $this->pid = is_int($status['pid'] ?? null) ? $status['pid'] : 0;

        if ($this->capture !== []) {
            $reads = [];
            foreach ($this->capture as $index => $file) {
                $handle = fopen($file, 'rb');
                if ($handle === false) {
                    foreach ($reads as $opened) {
                        fclose($opened);
                    }
                    $this->failOpen();

                    return;
                }
                stream_set_blocking($handle, false);
                $reads[$index + 1] = $handle;
            }
            $this->pipes = $reads;

            return;
        }

        unset($pipes[0]);
        foreach ([1, 2] as $channel) {
            if (isset($pipes[$channel]) && is_resource($pipes[$channel])) {
                stream_set_blocking($pipes[$channel], false);
            }
        }
        $this->pipes = $pipes;
    }

    /**
     * @param null|callable(string, int): bool $onChunk
     * @param null|callable(): bool $poll
     *
     * @return array{0: bool, 1: bool, 2: bool} timeout, cancelled, stopped
     */
    protected function pump(?callable $onChunk, ?callable $poll): array
    {
        while (true) {
            if ($this->readAvailable($onChunk)) {
                $this->terminate();
                $this->drain($onChunk);

                return [false, false, true];
            }
            if ($this->cancelled || ($poll !== null && $poll() === true)) {
                $cancelled = $this->cancelled;
                $this->terminate();
                $this->drain($onChunk);

                return [false, $cancelled, !$cancelled];
            }

            $status = proc_get_status($this->process);
            $this->rememberExit($status);
            if (($status['running'] ?? true) === false) {
                $this->drain($onChunk);

                return [false, false, false];
            }
            if ($this->deadline > 0 && microtime(true) >= $this->deadline) {
                $this->terminate();
                $this->drain($onChunk);

                return [true, false, false];
            }
            $this->wait(self::TICK_SECONDS);
        }
    }

    /**
     * @param null|callable(string, int): bool $onChunk
     */
    protected function readAvailable(?callable $onChunk): bool
    {
        $stop = false;
        foreach ([1, 2] as $channel) {
            $this->readChannel($channel, $onChunk, $stop);
        }

        return $stop;
    }

    /**
     * @param null|callable(string, int): bool $onChunk
     */
    protected function readChannel(int $channel, ?callable $onChunk, bool &$stop): void
    {
        $stream = $this->pipes[$channel] ?? null;
        if (!is_resource($stream)) {
            return;
        }
        if ($this->seekable($stream)) {
            $this->clearFileEof($stream);
        }
        while (true) {
            $chunk = fread($stream, self::READ_BYTES);
            if (!is_string($chunk) || $chunk === '') {
                if ($this->seekable($stream)) {
                    $this->clearFileEof($stream);
                }

                return;
            }
            if (!$this->deliver($channel, $chunk, $onChunk)) {
                $stop = true;

                return;
            }
        }
    }

    /**
     * @param null|callable(string, int): bool $onChunk
     */
    protected function drain(?callable $onChunk): void
    {
        foreach ([1, 2] as $channel) {
            $stream = $this->pipes[$channel] ?? null;
            if (!is_resource($stream)) {
                continue;
            }
            if ($this->seekable($stream)) {
                $this->clearFileEof($stream);
            }
            while (true) {
                $chunk = fread($stream, self::READ_BYTES);
                if (!is_string($chunk) || $chunk === '') {
                    break;
                }
                if ($onChunk === null) {
                    $this->append($channel, $chunk);
                } else {
                    $onChunk($chunk, $channel);
                }
            }
        }
    }

    /**
     * @param null|callable(string, int): bool $onChunk
     */
    protected function deliver(int $channel, string $chunk, ?callable $onChunk): bool
    {
        if ($onChunk === null) {
            $this->append($channel, $chunk);

            return true;
        }

        return $onChunk($chunk, $channel) !== false;
    }

    /** @param array<string, mixed> $status */
    protected function rememberExit(array $status): void
    {
        if ($this->statusSeen || ($status['running'] ?? true) === true) {
            return;
        }
        $this->statusSeen = true;
        $code = $status['exitcode'] ?? -1;
        if (is_int($code) && $code >= 0) {
            $this->statusExit = $code;
        }
    }

    /**
     * Block in `proc_close()` only after the exit code has been observed.
     *
     * The first `proc_get_status()` once `running` is false carries `exitcode`. Waiting here keeps
     * that call on this side of `proc_close()`.
     */
    protected function reapExitCode(): void
    {
        if (!is_resource($this->process)) {
            return;
        }
        $deadline = microtime(true) + 1.0;
        while (true) {
            $status = proc_get_status($this->process);
            if (($status['running'] ?? true) === false) {
                $this->rememberExit($status);

                return;
            }
            if (microtime(true) >= $deadline) {
                $this->terminate();
                $this->wait(0.05);
                $status = proc_get_status($this->process);
                $this->rememberExit($status);

                return;
            }
            $this->wait(0.02);
        }
    }

    protected function append(int $channel, string $chunk): void
    {
        $target = $channel === 2 && !$this->mergeStderr ? 'stderr' : 'stdout';
        if ($this->ceiling > 0) {
            $kept = strlen($this->{$target});
            if ($kept >= $this->ceiling) {
                return;
            }
            if ($kept + strlen($chunk) > $this->ceiling) {
                $chunk = substr($chunk, 0, $this->ceiling - $kept);
            }
        }
        $this->{$target} .= $chunk;
    }

    /** @param resource $stream */
    protected function seekable($stream): bool
    {
        $meta = stream_get_meta_data($stream);

        return ($meta['seekable'] ?? false) === true;
    }

    /**
     * A capture file stays at EOF after a short read. Rewind the flag so the next poll sees later bytes.
     *
     * @param resource $stream
     */
    protected function clearFileEof($stream): void
    {
        if (!$this->seekable($stream)) {
            return;
        }
        $pos = ftell($stream);
        if (is_int($pos)) {
            fseek($stream, $pos, SEEK_SET);
        }
    }

    protected function failOpen(): void
    {
        $this->terminate();
        if (is_resource($this->process)) {
            proc_close($this->process);
        }
        $this->process = null;
        $this->releasePipes();
        $this->removeCapture();
    }

    protected function removeCapture(): void
    {
        foreach ($this->capture as $file) {
            @unlink($file);
        }
        $this->capture = [];
    }

    protected function releasePipes(): void
    {
        foreach ([1, 2] as $channel) {
            $stream = $this->pipes[$channel] ?? null;
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        $this->pipes = [];
    }

    /**
     * Kill the process and its descendants; `output()` reaps the handle with `proc_close()`.
     *
     * No grace poll: {@see ProcessTree::alive()} asks `pcntl_waitpid`, which does not own a child
     * started inside a coroutine, so the tree gets SIGTERM and SIGKILL in one pass instead.
     */
    protected function terminate(): void
    {
        ProcessTree::terminate($this->pid, 0.0);
    }

    /** Pause. `usleep` yields when Swoole's sleep hook is on. */
    protected function wait(float $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }

        usleep((int) ($seconds * 1_000_000));
    }
}
