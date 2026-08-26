<?php

declare(strict_types=1);

namespace Switon\Cdp;

use Switon\Core\ContainerInterface;
use Switon\Core\ServiceProviderInterface;

/**
 * Chrome services resolve by same-namespace convention.
 *
 * {@see HeadlessChromeInterface} → {@see HeadlessChrome},
 * {@see HeadedChromeInterface} → {@see HeadedChrome}.
 * {@see \Switon\Core\WebFetcherInterface} is bound by `switon/webfetcher`.
 */
class ServiceProvider implements ServiceProviderInterface
{
    public function register(ContainerInterface $container): void
    {
    }

    public function boot(): void
    {
    }
}
