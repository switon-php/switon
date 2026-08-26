<?php

declare(strict_types=1);

namespace Switon\Llm\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use Switon\Llm\Anthropic;
use Switon\Llm\Import\ClaudeImporter;
use Switon\Llm\Tests\TestCase;

#[CoversClass(ClaudeImporter::class)]
class ClaudeImporterTest extends TestCase
{
    public function testMiniMaxUrlIsRewrittenAndDistinctModelsAreKept(): void
    {
        $dir = sys_get_temp_dir() . '/switon-llm-claude-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $claude = $dir . '/settings.json';
        $local = $dir . '/settings.local.json';
        file_put_contents($claude, json_encode([
            'env' => [
                'ANTHROPIC_BASE_URL' => 'https://api.minimaxi.com/v1',
                'ANTHROPIC_AUTH_TOKEN' => 'sk-claude',
                'ANTHROPIC_MODEL' => 'MiniMax-M2.7',
                'ANTHROPIC_DEFAULT_SONNET_MODEL' => 'MiniMax-M2.7',
                'ANTHROPIC_DEFAULT_HAIKU_MODEL' => 'MiniMax-M3',
            ],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($local, json_encode([
            'env' => ['ANTHROPIC_MODEL' => 'MiniMax-M2.7-local'],
        ], JSON_THROW_ON_ERROR));

        $this->container->set(ClaudeImporter::class, [
            'class' => ClaudeImporter::class,
            'file' => $claude,
            'localFile' => $local,
        ]);
        $collected = $this->container->get(ClaudeImporter::class)->collect();
        $endpoint = $collected['endpoints'][0];

        $this->assertSame([$claude, $local], $collected['sources']);
        $this->assertSame(Anthropic::class, $endpoint['class']);
        $this->assertSame('https://api.minimaxi.com/anthropic/v1', $endpoint['baseUrl']);
        $this->assertSame('minimaxi', $endpoint['name']);
        $this->assertSame(['MiniMax-M2.7-local', 'MiniMax-M2.7', 'MiniMax-M3'], $endpoint['models']);
        $this->assertSame('sk-claude', $endpoint['apiKey']);
    }

    public function testOfficialGatewayAndModelSetting(): void
    {
        $dir = sys_get_temp_dir() . '/switon-llm-claude-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $gateway = $dir . '/gateway.json';
        $model = $dir . '/model.json';
        file_put_contents($gateway, <<<'JSON'
{
  "env": {
    "ANTHROPIC_BASE_URL": "https://llm-gateway.example.com",
    "ANTHROPIC_AUTH_TOKEN": "sk-gateway-key"
  }
}
JSON);
        file_put_contents($model, <<<'JSON'
{
  "model": "claude-sonnet-5"
}
JSON);

        $this->container->set(ClaudeImporter::class, [
            'class' => ClaudeImporter::class,
            'file' => $gateway,
            'localFile' => $dir . '/missing.json',
        ]);
        $withoutModel = $this->container->get(ClaudeImporter::class)->collect();
        $this->assertSame([], $withoutModel['endpoints']);

        $this->container->replace(ClaudeImporter::class, [
            'class' => ClaudeImporter::class,
            'file' => $model,
            'localFile' => $dir . '/missing.json',
        ]);
        $endpoint = $this->container->get(ClaudeImporter::class)->collect()['endpoints'][0];
        $this->assertSame('https://api.anthropic.com/v1', $endpoint['baseUrl']);
        $this->assertSame(['claude-sonnet-5'], $endpoint['models']);
    }
}
