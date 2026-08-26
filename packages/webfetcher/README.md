# Switon WebFetcher Package

[![WebFetcher CI](https://img.shields.io/github/actions/workflow/status/switon-php/webfetcher/ci.yml?branch=main&label=WebFetcher%20CI)](https://github.com/switon-php/webfetcher/actions/workflows/ci.yml) [![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4)](https://www.php.net/)

Browser fetch of one raw response for application code that should not choose between headless Chrome and Playwright.

## Highlights

- **One fetch contract:** inject `Switon\Core\WebFetcherInterface` and read `status`, `headers`, and `body`.
- **Chrome when present:** `switon/cdp` selects headless Chrome.
- **Playwright otherwise:** `switon/mcp-client` calls the `playwright` MCP server.
- **Browser options:** `origin`, `ready`, `timeout`, and `should_abort` travel with the call.

## Installation

```bash
composer require switon/webfetcher
```

## Quick Start

```php
use Switon\Core\Attribute\Autowired;
use Switon\Core\WebFetcherInterface;

class PageReader
{
    #[Autowired] protected WebFetcherInterface $webFetcher;

    public function html(string $url): string
    {
        return $this->webFetcher->fetch($url)['body'];
    }
}
```

Docs: https://github.com/switon-php/webfetcher/blob/main/docs/README.md

## License

MIT.
