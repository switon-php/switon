<?php

declare(strict_types=1);

namespace Switon\WebFetcher;

use Switon\Core\ContainerInterface;
use Switon\Core\ServiceProviderInterface;
use Switon\Core\WebFetcherInterface;

use function class_exists;
use function interface_exists;

/**
 * Binds {@see WebFetcherInterface} to one fetch implementation.
 *
 * `switon/cdp` selects {@see CdpWebFetcher}. Otherwise `switon/mcp-client`
 * selects {@see McpWebFetcher}. Callers inject the core interface.
 */
class ServiceProvider implements ServiceProviderInterface
{
    public function register(ContainerInterface $container): void
    {
        if (class_exists('Switon\\Cdp\\HeadlessChrome')) {
            $container->set(WebFetcherInterface::class, CdpWebFetcher::class);

            return;
        }
        if (interface_exists('Switon\\McpClient\\ClientsInterface')) {
            $container->set(WebFetcherInterface::class, McpWebFetcher::class);
        }
    }

    public function boot(): void
    {
    }
}
