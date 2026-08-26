<?php

declare(strict_types=1);

namespace Switon\Llm\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use Switon\Llm\Import\PiImporter;
use Switon\Llm\OpenAi;
use Switon\Llm\Tests\TestCase;

#[CoversClass(PiImporter::class)]
class PiImporterTest extends TestCase
{
    public function testAuthKeyContextWindowAndCommandKeys(): void
    {
        $dir = sys_get_temp_dir() . '/switon-llm-pi-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $models = $dir . '/models.json';
        $auth = $dir . '/auth.json';
        file_put_contents($models, json_encode([
            'providers' => [
                'deepseek' => [
                    'baseUrl' => 'https://api.deepseek.com',
                    'api' => 'openai-completions',
                    'models' => [
                        ['id' => 'deepseek-v4-pro', 'contextWindow' => 1000000],
                    ],
                ],
                'google' => [
                    'baseUrl' => 'https://generativelanguage.googleapis.com',
                    'api' => 'google-generative-ai',
                    'models' => [
                        ['id' => 'gemini'],
                    ],
                ],
                'shell' => [
                    'baseUrl' => 'https://api.example/v1',
                    'api' => 'openai-responses',
                    'apiKey' => '!echo secret',
                    'models' => [
                        ['id' => 'relay-model'],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($auth, json_encode([
            'deepseek' => ['type' => 'api_key', 'key' => 'sk-pi'],
            'shell' => ['type' => 'api_key', 'key' => 'sk-from-auth'],
        ], JSON_THROW_ON_ERROR));

        $this->container->set(PiImporter::class, [
            'class' => PiImporter::class,
            'file' => $models,
            'authFile' => $auth,
        ]);
        $collected = $this->container->get(PiImporter::class)->collect();

        $this->assertCount(2, $collected['endpoints']);
        $this->assertSame('deepseek', $collected['endpoints'][0]['name']);
        $this->assertSame(OpenAi::class, $collected['endpoints'][0]['class']);
        $this->assertSame('sk-pi', $collected['endpoints'][0]['apiKey']);
        $this->assertSame(['deepseek-v4-pro'], $collected['endpoints'][0]['models']);
        $this->assertSame(1000000, $collected['endpoints'][0]['windows']['deepseek-v4-pro']);
        $this->assertSame('sk-from-auth', $collected['endpoints'][1]['apiKey']);
        $this->assertSame('relay-model', $collected['endpoints'][1]['models'][0]);
    }

    public function testOfficialOllamaSample(): void
    {
        $dir = sys_get_temp_dir() . '/switon-llm-pi-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $models = $dir . '/models.json';
        file_put_contents($models, <<<'JSON'
{
  "$schema": "https://pi.dev/schemas/models.schema.json",
  "providers": {
    "ollama": {
      "baseUrl": "http://localhost:11434/v1",
      "api": "openai-completions",
      "apiKey": "ollama",
      "models": [
        { "id": "qwen2.5-coder:7b" }
      ]
    }
  }
}
JSON);
        $this->container->set(PiImporter::class, [
            'class' => PiImporter::class,
            'file' => $models,
            'authFile' => $dir . '/missing-auth.json',
        ]);
        $collected = $this->container->get(PiImporter::class)->collect();

        $this->assertSame('ollama', $collected['endpoints'][0]['name']);
        $this->assertSame('http://localhost:11434/v1', $collected['endpoints'][0]['baseUrl']);
        $this->assertSame(['qwen2.5-coder:7b'], $collected['endpoints'][0]['models']);
        $this->assertSame('ollama', $collected['endpoints'][0]['apiKey']);
    }
}
