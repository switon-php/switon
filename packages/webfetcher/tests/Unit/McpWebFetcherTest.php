<?php

declare(strict_types=1);

namespace Switon\WebFetcher\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Switon\Core\WebFetcherInterface;
use Switon\McpClient\ClientInterface;
use Switon\McpClient\ClientsInterface;
use Switon\WebFetcher\Exception;
use Switon\WebFetcher\McpWebFetcher;

class McpWebFetcherTest extends TestCase
{
    public function testFetchReadsTheToolResult(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('callTool')
            ->with('browser_run_code_unsafe', $this->anything(), null, false)
            ->willReturn("### Result\n{\"status\":200,\"headers\":{\"content-type\":\"text/html\"},\"body\":\"ok\"}\n### Ran Playwright code\n");
        $clients = $this->createMock(ClientsInterface::class);
        $clients->expects($this->once())->method('has')->with('playwright')->willReturn(true);
        $clients->expects($this->once())->method('get')->with('playwright')->willReturn($client);

        $this->assertSame(
            ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => 'ok', 'engine' => 'playwright'],
            $this->fetcher($clients)->fetch('https://example.com/a'),
        );
    }

    public function testEmptyUrlIsRejected(): void
    {
        $fetcher = new McpWebFetcher();

        $this->expectException(Exception::class);
        $fetcher->fetch(' ');
    }

    public function testApiPathIsFetchedFromThePage(): void
    {
        $code = $this->script(
            '/api/v4/search_v3?q=1',
            'GET',
            ['Referer' => 'https://www.zhihu.com/search'],
            null,
            [WebFetcherInterface::ORIGIN => 'https://www.zhihu.com/'],
        );

        $this->assertStringContainsString('page2.evaluate', $code);
        $this->assertStringContainsString('AbortSignal.timeout(timeout)', $code);
        $this->assertStringContainsString('context.browser()', $code);
        $this->assertStringNotContainsString('request.fetch', $code);
        $this->assertStringContainsString('search_v3', $code);
    }

    public function testNonPositiveTimeoutUsesThirtySeconds(): void
    {
        $code = $this->script('https://example.com/a', 'GET', [], null, [
            WebFetcherInterface::TIMEOUT => 0,
        ]);

        $this->assertStringContainsString('"timeout":30000', $code);
        $this->assertStringContainsString('"document":true', $code);
    }

    public function testPositiveTimeoutIsKept(): void
    {
        $code = $this->script('https://example.com/a', 'POST', [], '{}', [
            WebFetcherInterface::TIMEOUT => 0.5,
        ]);

        $this->assertStringContainsString('"timeout":500', $code);
        $this->assertStringContainsString('"document":false', $code);
    }

    public function testToolErrorIncludesTheUrl(): void
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('callTool')->willReturn(['error' => 'navigation timeout']);
        $clients = $this->createStub(ClientsInterface::class);
        $clients->method('has')->willReturn(true);
        $clients->method('get')->willReturn($client);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Playwright fetch failed for "https://example.com/a": navigation timeout');
        $this->fetcher($clients)->fetch('https://example.com/a');
    }

    public function testUnreadableResultIsRejected(): void
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('callTool')->willReturn("### Result\n{\"status\":200,\"body\":1}\n");
        $clients = $this->createStub(ClientsInterface::class);
        $clients->method('has')->willReturn(true);
        $clients->method('get')->willReturn($client);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Playwright fetch failed for "https://example.com/a": unreadable result');
        $this->fetcher($clients)->fetch('https://example.com/a');
    }

    public function testMissingServerTellsHowToAddIt(): void
    {
        $clients = $this->createMock(ClientsInterface::class);
        $clients->expects($this->once())->method('has')->with('playwright')->willReturn(false);
        $clients->expects($this->never())->method('get');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage(
            'MCP server "playwright" is not in ~/.switon/mcp.yml. Add it with `mcp-client:add playwright -- npx -y @playwright/mcp@latest`, then retry the fetch.',
        );
        $this->fetcher($clients)->fetch('https://example.com/a');
    }

    /** @param array<string, mixed> $options */
    private function script(
        string $url,
        string $method = 'GET',
        array $headers = [],
        ?string $body = null,
        array $options = [],
    ): string {
        $code = null;
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('callTool')
            ->with(
                'browser_run_code_unsafe',
                $this->callback(function (array $arguments) use (&$code): bool {
                    $code = $arguments['code'] ?? null;

                    return is_string($code);
                }),
                null,
                false,
            )
            ->willReturn("### Result\n{\"status\":200,\"headers\":{},\"body\":\"ok\"}\n");
        $clients = $this->createMock(ClientsInterface::class);
        $clients->expects($this->once())->method('has')->with('playwright')->willReturn(true);
        $clients->expects($this->once())->method('get')->with('playwright')->willReturn($client);

        $this->fetcher($clients)->fetch($url, $method, $headers, $body, $options);
        $this->assertIsString($code);

        return $code;
    }

    private function fetcher(ClientsInterface $clients): McpWebFetcher
    {
        return new class ($clients) extends McpWebFetcher {
            public function __construct(ClientsInterface $clients)
            {
                $this->clients = $clients;
            }
        };
    }
}
