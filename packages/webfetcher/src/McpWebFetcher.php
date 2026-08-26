<?php

declare(strict_types=1);

namespace Switon\WebFetcher;

use Switon\Core\Attribute\Autowired;
use Switon\Core\WebFetcherInterface;
use Switon\McpClient\ClientsInterface;

use function is_array;
use function is_callable;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function json_decode;
use function json_encode;
use function strpos;
use function strtoupper;
use function substr;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * Fetch through the Playwright MCP server.
 *
 * Bound when `switon/cdp` is absent and `switon/mcp-client` is installed.
 * The server id defaults to `playwright` in `~/.switon/mcp.yml`.
 */
class McpWebFetcher implements WebFetcherInterface
{
    #[Autowired] protected ClientsInterface $clients;

    /** mcp.yml key of the Playwright server. */
    #[Autowired] protected string $server = 'playwright';

    public function fetch(
        string $url,
        string $method = 'GET',
        array $headers = [],
        ?string $body = null,
        array $options = [],
    ): array {
        $url = trim($url);
        $method = trim($method);
        if ($url === '' || $method === '') {
            Exception::raise('Request method and URL must not be empty.');
        }
        if (!$this->clients->has($this->server)) {
            Exception::raise(
                'MCP server "{server}" is not in ~/.switon/mcp.yml. Add it with `mcp-client:add {server} -- npx -y @playwright/mcp@latest`, then retry the fetch.',
                ['server' => $this->server],
            );
        }

        $shouldAbort = $options[WebFetcherInterface::SHOULD_ABORT] ?? null;
        $shouldAbort = is_callable($shouldAbort) ? $shouldAbort : null;
        $result = $this->clients->get($this->server)->callTool(
            'browser_run_code_unsafe',
            ['code' => $this->code($url, $method, $headers, $body, $options)],
            $shouldAbort,
            false,
        );
        if (is_array($result) && isset($result['error'])) {
            $error = is_string($result['error']) ? $result['error'] : 'fetch failed';
            Exception::raise('Playwright fetch failed for "{url}": {error}', ['url' => $url, 'error' => $error]);
        }
        if (!is_string($result)) {
            Exception::raise('Playwright fetch failed for "{url}": {error}', ['url' => $url, 'error' => 'empty result']);
        }

        $decoded = $this->decode($result);
        $status = is_array($decoded) ? ($decoded['status'] ?? null) : null;
        $body = is_array($decoded) ? ($decoded['body'] ?? null) : null;
        if (!is_array($decoded) || !is_numeric($status) || !is_string($body)) {
            Exception::raise('Playwright fetch failed for "{url}": {error}', ['url' => $url, 'error' => 'unreadable result']);
        }

        $responseHeaders = [];
        if (is_array($decoded['headers'] ?? null)) {
            foreach ($decoded['headers'] as $name => $value) {
                if (is_string($name) && is_string($value)) {
                    $responseHeaders[$name] = $value;
                }
            }
        }

        return [
            'status' => (int) $status,
            'headers' => $responseHeaders,
            'body' => $body,
            'engine' => 'playwright',
        ];
    }

    /** @return array<string, mixed>|null */
    protected function decode(string $result): ?array
    {
        $payload = $result;
        $start = strpos($result, "### Result\n");
        if ($start !== false) {
            $start += strlen("### Result\n");
            $end = strpos($result, "\n### ", $start);
            $payload = $end === false ? substr($result, $start) : substr($result, $start, $end - $start);
        }
        $decoded = json_decode(trim($payload), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>  $options
     */
    protected function code(
        string $url,
        string $method,
        array $headers,
        ?string $body,
        array $options,
    ): string {
        $origin = is_string($options[WebFetcherInterface::ORIGIN] ?? null)
            ? trim($options[WebFetcherInterface::ORIGIN])
            : '';
        $ready = is_string($options[WebFetcherInterface::READY] ?? null)
            ? trim($options[WebFetcherInterface::READY])
            : '';
        $timeout = $options[WebFetcherInterface::TIMEOUT] ?? null;
        $timeout = (is_int($timeout) || is_float($timeout)) && $timeout > 0 ? (float) $timeout : 30.0;
        $document = $origin === '' && strtoupper($method) === 'GET' && $body === null && $headers === [];
        $request = json_encode([
            'url' => $url,
            'method' => $method,
            'headers' => $headers,
            'body' => $body,
            'origin' => $origin,
            'ready' => $ready,
            'timeout' => $timeout * 1000,
            'document' => $document,
        ], JSON_THROW_ON_ERROR);

        return <<<JS
        async (page) => {
            const request = {$request};
            const context = page.context();
            const browser = context.browser();
            const fresh = browser
                ? await browser.newContext({ storageState: await context.storageState() })
                : null;
            try {
                const page2 = await (fresh ?? context).newPage();
                try {
                    if (request.document) {
                        const response = await page2.goto(request.url, { timeout: request.timeout, waitUntil: 'domcontentloaded' });
                        if (request.ready) {
                            await page2.waitForSelector(request.ready, { timeout: request.timeout });
                        }
                        return {
                            status: response ? response.status() : 0,
                            headers: response ? response.headers() : {},
                            body: await page2.content(),
                        };
                    }
                    await page2.goto(request.origin || 'about:blank', { timeout: request.timeout, waitUntil: 'domcontentloaded' });
                    const headers = { ...(request.headers || {}) };
                    const referer = headers.Referer || headers.referer || '';
                    delete headers.Referer;
                    delete headers.referer;
                    if (referer) {
                        await page2.setExtraHTTPHeaders({ Referer: referer });
                    }
                    return await page2.evaluate(async ({ url, method, headers, body, timeout }) => {
                        const response = await fetch(url, {
                            method,
                            headers,
                            body: body == null ? undefined : body,
                            credentials: 'include',
                            signal: AbortSignal.timeout(timeout),
                        });
                        const out = {};
                        response.headers.forEach((value, name) => { out[name] = value; });
                        return { status: response.status, headers: out, body: await response.text() };
                    }, {
                        url: request.url,
                        method: request.method,
                        headers,
                        body: request.body,
                        timeout: request.timeout,
                    });
                } finally {
                    await page2.close();
                }
            } finally {
                if (fresh) {
                    await fresh.close();
                }
            }
        }
        JS;
    }
}
