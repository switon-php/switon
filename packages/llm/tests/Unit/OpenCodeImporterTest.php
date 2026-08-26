<?php

declare(strict_types=1);

namespace Switon\Llm\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use Switon\Llm\Anthropic;
use Switon\Llm\Import\OpenCodeImporter;
use Switon\Llm\OpenAi;
use Switon\Llm\Tests\TestCase;

#[CoversClass(OpenCodeImporter::class)]
class OpenCodeImporterTest extends TestCase
{
    public function testAnthropicPackageMapsToModelsAndEmptyProvidersAreSkipped(): void
    {
        $dir = sys_get_temp_dir() . '/switon-llm-opencode-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $file = $dir . '/opencode.json';
        file_put_contents($file, json_encode([
            'provider' => [
                'minimax' => [
                    'npm' => '@ai-sdk/anthropic',
                    'options' => [
                        'apiKey' => 'sk-oc',
                        'baseURL' => 'https://api.minimaxi.com/anthropic/v1',
                    ],
                    'models' => [
                        'MiniMax-M2.7' => ['name' => 'MiniMax M2.7'],
                    ],
                ],
                'empty' => [
                    'npm' => '@ai-sdk/openai',
                    'options' => ['baseURL' => 'https://example.test/v1'],
                    'models' => [],
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        $this->container->set(OpenCodeImporter::class, [
            'class' => OpenCodeImporter::class,
            'file' => $file,
        ]);
        $collected = $this->container->get(OpenCodeImporter::class)->collect();

        $this->assertCount(1, $collected['endpoints']);
        $this->assertSame(Anthropic::class, $collected['endpoints'][0]['class']);
        $this->assertSame('https://api.minimaxi.com/anthropic/v1', $collected['endpoints'][0]['baseUrl']);
        $this->assertSame(['MiniMax-M2.7'], $collected['endpoints'][0]['models']);
        $this->assertSame('sk-oc', $collected['endpoints'][0]['apiKey']);
    }

    public function testOfficialProvidersSample(): void
    {
        $dir = sys_get_temp_dir() . '/switon-llm-opencode-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $file = $dir . '/opencode.jsonc';
        file_put_contents($file, <<<'JSONC'
{
  "$schema": "https://opencode.ai/config.json",
  // https://opencode.ai/docs/providers/
  "providers": {
    "acme": {
      "package": "@opencode/ai/providers/openai-compatible",
      "settings": {
        "baseURL": "https://llm.acme.example/v1",
        "apiKey": "{env:ACME_API_KEY}",
      },
      "models": {
        "qwen3-coder": {
          "name": "Qwen 3 Coder",
          "limit": { "context": 128000 },
        },
      },
    },
  },
}
JSONC);
        putenv('ACME_API_KEY=sk-acme');
        try {
            $this->container->set(OpenCodeImporter::class, [
                'class' => OpenCodeImporter::class,
                'file' => $file,
            ]);
            $collected = $this->container->get(OpenCodeImporter::class)->collect();
        } finally {
            putenv('ACME_API_KEY');
        }

        $this->assertCount(1, $collected['endpoints']);
        $this->assertSame(OpenAi::class, $collected['endpoints'][0]['class']);
        $this->assertSame('https://llm.acme.example/v1', $collected['endpoints'][0]['baseUrl']);
        $this->assertSame(['qwen3-coder'], $collected['endpoints'][0]['models']);
        $this->assertSame('sk-acme', $collected['endpoints'][0]['apiKey']);
        $this->assertSame(128000, $collected['endpoints'][0]['windows']['qwen3-coder']);
    }
}
