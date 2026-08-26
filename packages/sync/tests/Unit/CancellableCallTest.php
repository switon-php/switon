<?php

declare(strict_types=1);

namespace Switon\Sync\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Switon\Sync\CancellableCall;

class CancellableCallTest extends TestCase
{
    public function testInvokeReturnsTheCallbackValue(): void
    {
        $value = CancellableCall::invoke(static function (CancellableCall $call): string {
            return $call->cancelled ? 'cancelled' : 'ok';
        });

        $this->assertSame('ok', $value);
    }

    public function testInvokeReturnsFalse(): void
    {
        $this->assertFalse(CancellableCall::invoke(static fn (): bool => false));
    }

    public function testInvokeReturnsNullFromTheCallback(): void
    {
        $this->assertNull(CancellableCall::invoke(static fn (): null => null));
    }

    public function testInvokeRethrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('boom');

        CancellableCall::invoke(static function (): void {
            throw new RuntimeException('boom');
        });
    }

    public function testInvokeRunsDirectlyOutsideACoroutine(): void
    {
        $value = CancellableCall::invoke(static function (CancellableCall $call): string {
            return $call->cancelled ? 'cancelled' : 'ran';
        }, static fn (): bool => true);

        $this->assertSame('ran', $value);
    }
}
