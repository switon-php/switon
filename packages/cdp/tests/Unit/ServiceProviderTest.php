<?php

declare(strict_types=1);

namespace Switon\Cdp\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Switon\Cdp\ServiceProvider;
use Switon\Core\ContainerInterface;

#[CoversClass(ServiceProvider::class)]
class ServiceProviderTest extends TestCase
{
    #[Test]
    public function registerLeavesTheWebFetchBindingToWebFetcher(): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->expects($this->never())->method('set');

        $provider = new ServiceProvider();
        $provider->register($container);
        $provider->boot();
    }
}
