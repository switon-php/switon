# WebFetcher Package {#webfetcher-package}

`switon/webfetcher` fetches one raw browser response through `Switon\Core\WebFetcherInterface`. Choose it when the call needs a rendered page, site cookies, or a browser `fetch`, and the caller should not depend on Chrome or Playwright. Plain HTTP stays on `Switon\HttpClient\HttpClientInterface`.

**Key features:**

- **One response:** `status`, `headers`, and `body`. Browser engines also set `engine` to `cdp` or `playwright`.
- **Chrome first:** `switon/cdp` selects headless Chrome.
- **Playwright otherwise:** `switon/mcp-client` calls `browser_run_code_unsafe` on the MCP server `playwright`.
- **Call options:** `origin` carries a site's cookies, `ready` waits for a rendered selector, `timeout` and `should_abort` bound the call.

## Installation {#installation}

**Requirements:** PHP 8.3+, and either `switon/cdp` or `switon/mcp-client`.

```bash
composer require switon/webfetcher
```

With Chrome installed, the provider binds `Switon\WebFetcher\CdpWebFetcher`. Without it, and with `switon/mcp-client`, the provider binds `Switon\WebFetcher\McpWebFetcher`. The Playwright server is the `playwright` entry in `~/.switon/mcp.yml`.

## Quick Start {#quick-start}

Inject `Switon\Core\WebFetcherInterface` and read the body.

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

A bare `GET` with no headers, body, or `origin` reads the document. Pass `origin` when `$url` is an API on that site. See [Call shape](#call-shape).

## Core Concepts {#core-concepts}

### Driver {#driver}

The provider picks one implementation at registration.

- `switon/cdp` is installed: headless Chrome.
- It is not, and `switon/mcp-client` is installed: Playwright through the MCP server id `playwright`.
- Neither is installed: `Switon\Core\WebFetcherInterface` stays unbound.

Chrome is preferred when both packages are installed. The Playwright server id defaults to `playwright` on `Switon\WebFetcher\McpWebFetcher`.

### Call shape {#call-shape}

`fetch($url, $method, $headers, $body, $options)` returns one response. `$headers` go with the request. A `Referer` applies to this call only. `$body` is the payload for `POST`, `PUT`, and `PATCH`.

A bare `GET` with no headers, body, or `origin` opens the URL as a document. Any other call opens `origin` when it is set, otherwise `about:blank`, then issues the request from that page. `ready` waits for a CSS selector before a document is captured. It does not apply to the in-page request.

`timeout` is a number of seconds. On the Playwright path, a missing or non-positive value is 30 seconds, and that budget covers navigation, the ready selector, and the in-page request. `should_abort` is polled while the call runs; `true` abandons it.

### Playwright login {#playwright-login}

A Playwright fetch copies the server's current login into a new browser context. A persistent context has no separate browser, so the fetch uses a new page in the current context instead. Either way the call does not navigate the server's existing page.

If the server id is missing from `~/.switon/mcp.yml`, the error tells you to add it:

```bash
bash bin/console mcp-client:add playwright -- npx -y @playwright/mcp@latest
```

## Keep in Mind {#keep-in-mind}

- Install `switon/cdp` or `switon/mcp-client`. The interface is not bound when both are absent.
- A same-site API needs `origin`. A bare `GET` of that URL is a document read.
- Curl, proxy, and user agent belong to `Switon\HttpClient\HttpClientInterface`, not this package.

## Next {#next}

- **To debug driver choice and failed fetches:** [FAQ](faq.md#webfetcher-faq)
- **To understand the trade-offs:** [Design Rationale](design.md#design-rationale)
