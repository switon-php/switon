<?php

declare(strict_types=1);

namespace Switon\Sync;

use Swoole\Coroutine;
use Swoole\Coroutine\Channel as CoroutineChannel;
use Throwable;

use function extension_loaded;

/**
 * One blocking call the caller may stop waiting for.
 *
 * {@see self::invoke()} returns the callback's value, or null once {@see self::$cancelled} is set.
 * The callback still finishes. Without Swoole, or outside a coroutine, it runs directly.
 */
class CancellableCall
{
    /** Seconds between abort checks. */
    public float $interval = 0.01;

    /** Whether the caller stopped waiting. */
    public bool $cancelled = false;

    /**
     * @param callable(self): mixed $work
     * @param null|callable(): bool $shouldAbort
     */
    public static function invoke(callable $work, ?callable $shouldAbort = null): mixed
    {
        $call = new self();
        if ($shouldAbort === null || !extension_loaded('swoole') || Coroutine::getCid() <= 0) {
            return $work($call);
        }

        $box = new CoroutineChannel(1);
        $cid = Coroutine::create(static function () use ($work, $call, $box): void {
            try {
                $box->push(['value' => $work($call)]);
            } catch (Throwable $e) {
                $box->push(['error' => $e]);
            }
        });
        if ($cid === false) {
            return $work($call);
        }

        while (true) {
            $item = $box->pop($call->interval);
            if (is_array($item)) {
                if (array_key_exists('error', $item)) {
                    throw $item['error'];
                }

                return $item['value'];
            }
            if ($shouldAbort()) {
                $call->cancelled = true;

                return null;
            }
        }
    }
}
