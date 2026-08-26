# WebFetcher FAQ {#webfetcher-faq}

Short answers for driver choice, Playwright setup, and failed fetches.

> **Prerequisites:** [WebFetcher Package](README.md)

## Getting Started {#getting-started}

### Which driver will my app use? {#which-driver}

`switon/cdp` selects headless Chrome. Without it, `switon/mcp-client` selects Playwright. Chrome wins when both are installed. See [Driver](README.md#driver).

### How do I fetch one page? {#fetch-one-page}

Inject `Switon\Core\WebFetcherInterface` and call `fetch()`. A bare `GET` returns the document body. See [Quick Start](README.md#quick-start).

### When do I pass `origin` or `ready`? {#origin-and-ready}

Pass `origin` when the URL is an API that should carry that site's cookies. Pass `ready` when a document must render before capture. `ready` does not apply to the in-page request. See [Call shape](README.md#call-shape).

## Playwright {#playwright}

### How do I add the Playwright server? {#add-playwright}

The default server id is `playwright` in `~/.switon/mcp.yml`. From an installed app:

```bash
bash bin/console mcp-client:add playwright -- npx -y @playwright/mcp@latest
```

Retry the fetch after the entry is registered.

### What if the error names a different server id? {#custom-server-id}

`Switon\WebFetcher\McpWebFetcher` reads its `server` property. The error's `mcp-client:add` command uses that id and still launches `@playwright/mcp`.

### Does a persistent browser profile work? {#persistent-profile}

Yes. A persistent context has no separate browser, so the fetch opens a new page in the current context, reads the response, and closes that page. See [Playwright login](README.md#playwright-login).

## Behavior {#behavior}

### Why did a bare GET not send my headers? {#bare-get}

A bare `GET` is a document navigation only when headers, body, and `origin` are all empty. Any header, including `Referer`, switches the call to the in-page request.

### What does `timeout` mean? {#timeout}

Seconds for that call. On the Playwright path, a missing or non-positive value is 30 seconds. Chrome uses its own configured budget for a non-positive value.

### Where do proxy and user agent go? {#proxy-and-user-agent}

They stay on `Switon\HttpClient\HttpClientInterface`. This package does not send curl options. Inject that client when the call should not use a browser.
