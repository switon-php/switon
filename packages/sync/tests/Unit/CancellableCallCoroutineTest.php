<?php

declare(strict_types=1);

namespace Switon\Sync\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Switon\Sync\CancellableCall;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel as CoroutineChannel;

use function Swoole\Coroutine\run;

class CancellableCallCoroutineTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is required for coroutine tests');
        }
    }

    public function testCoroutineReturnsTheCallbackValue(): void
    {
        run(function (): void {
            $outer = Coroutine::getCid();
            $inner = null;
            $value = CancellableCall::invoke(static function () use (&$inner): int {
                $inner = Coroutine::getCid();

                return 7;
            });

            $this->assertSame(7, $value);
            $this->assertSame($outer, $inner);
        });
    }

    public function testCoroutineReturnsFalse(): void
    {
        run(function (): void {
            $value = CancellableCall::invoke(static fn (): bool => false, static fn (): bool => false);

            $this->assertFalse($value);
        });
    }

    public function testCoroutineRethrows(): void
    {
        run(function (): void {
            try {
                CancellableCall::invoke(static function (): void {
                    throw new RuntimeException('boom');
                }, static fn (): bool => false);
                $this->fail('expected exception');
            } catch (RuntimeException $e) {
                $this->assertSame('boom', $e->getMessage());
            }
        });
    }

    public function testCoroutineAbortReturnsNullWhileTheCallbackFinishes(): void
    {
        run(function (): void {
            $abort = false;
            Coroutine::create(static function () use (&$abort): void {
                Coroutine::sleep(0.03);
                $abort = true;
            });

            $done = new CoroutineChannel(1);
            $started = microtime(true);
            $value = CancellableCall::invoke(static function (CancellableCall $call) use ($done): string {
                Coroutine::sleep(0.4);
                $done->push($call->cancelled);

                return 'late';
            }, static function () use (&$abort): bool {
                return $abort;
            });

            $this->assertNull($value);
            $this->assertLessThan(0.5, microtime(true) - $started);
            $this->assertTrue($done->pop(1.0));
        });
    }
}
