<?php

declare(strict_types=1);

namespace Switon\WebFetcher;

use Switon\Cdp\HeadlessChromeInterface;
use Switon\Core\Attribute\Autowired;
use Switon\Core\WebFetcherInterface;

/**
 * Fetch through headless Chrome.
 *
 * Bound when `switon/cdp` is installed. The profile and the page stay in that package.
 */
class CdpWebFetcher implements WebFetcherInterface
{
    #[Autowired] protected HeadlessChromeInterface $chrome;

    public function fetch(
        string $url,
        string $method = 'GET',
        array $headers = [],
        ?string $body = null,
        array $options = [],
    ): array {
        $chrome = $this->chrome;
        if (!$chrome instanceof WebFetcherInterface) {
            Exception::raise('Headless Chrome does not implement web fetch.');
        }

        $result = $chrome->fetch($url, $method, $headers, $body, $options);
        $result['engine'] = 'cdp';

        return $result;
    }
}
