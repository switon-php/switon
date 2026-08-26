<?php

declare(strict_types=1);

namespace Switon\WebFetcher\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Switon\Core\ContainerInterface;
use Switon\Core\WebFetcherInterface;
use Switon\WebFetcher\CdpWebFetcher;
use Switon\WebFetcher\ServiceProvider;

class ServiceProviderTest extends TestCase
{
    public function testRegisterBindsChromeWhenCdpIsInstalled(): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->expects($this->once())
            ->method('set')
            ->with(WebFetcherInterface::class, CdpWebFetcher::class);

        $provider = new ServiceProvider();
        $provider->register($container);
        $provider->boot();
    }
}
