<?php

declare(strict_types=1);

namespace Switon\WebFetcher\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Switon\Cdp\HeadlessChrome;
use Switon\Cdp\HeadlessChromeInterface;
use Switon\WebFetcher\CdpWebFetcher;
use Switon\WebFetcher\Exception;

class CdpWebFetcherTest extends TestCase
{
    public function testFetchDelegatesToChrome(): void
    {
        $chrome = $this->createMock(HeadlessChrome::class);
        $chrome->expects($this->once())
            ->method('fetch')
            ->with('https://example.com/a', 'GET', [], null, [])
            ->willReturn(['status' => 200, 'headers' => [], 'body' => 'chrome']);

        $this->assertSame(
            ['status' => 200, 'headers' => [], 'body' => 'chrome', 'engine' => 'cdp'],
            $this->fetcher($chrome)->fetch('https://example.com/a'),
        );
    }

    public function testFetchRejectsChromeThatCannotFetch(): void
    {
        $fetcher = $this->fetcher($this->createStub(HeadlessChromeInterface::class));

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Headless Chrome does not implement web fetch.');
        $fetcher->fetch('https://example.com/a');
    }

    private function fetcher(HeadlessChromeInterface $chrome): CdpWebFetcher
    {
        return new class ($chrome) extends CdpWebFetcher {
            public function __construct(HeadlessChromeInterface $chrome)
            {
                $this->chrome = $chrome;
            }
        };
    }
}
