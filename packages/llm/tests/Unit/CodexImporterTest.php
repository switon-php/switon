<?php

declare(strict_types=1);

namespace Switon\Llm\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use Switon\Llm\Import\CodexImporter;
use Switon\Llm\OpenAi;
use Switon\Llm\Tests\TestCase;

#[CoversClass(CodexImporter::class)]
class CodexImporterTest extends TestCase
{
    public function testSameUrlCollapsesAndProvidersWithNoModelAreSkipped(): void
    {
        $dir = $this->tempDir();
        $codex = $dir . '/config.toml';
        file_put_contents($codex, <<<'TOML'
model_provider = "sub2api"
model = "glm-5.3"

[model_providers.goaichat]
base_url = "https://llm.example/v1"
experimental_bearer_token = "sk-other"

[model_providers.sub2api]
base_url = "https://open.example/api/v1"
experimental_bearer_token = "sk-active"

[model_providers.ZAI]
base_url = "https://open.example/api/v1/"
experimental_bearer_token = "sk-same"
TOML);
        $collected = $this->importer($codex)->collect();

        $this->assertSame([$codex], $collected['sources']);
        $this->assertSame(1, $collected['skipped']);
        $this->assertCount(1, $collected['endpoints']);
        $this->assertSame('sub2api', $collected['endpoints'][0]['name']);
        $this->assertSame(OpenAi::class, $collected['endpoints'][0]['class']);
        $this->assertSame('https://open.example/api/v1', $collected['endpoints'][0]['baseUrl']);
        $this->assertSame(['glm-5.3'], $collected['endpoints'][0]['models']);
        $this->assertSame('sk-active', $collected['endpoints'][0]['apiKey']);
    }

    public function testEnvKeyIsReadWhenTheBearerTokenIsAbsent(): void
    {
        $dir = $this->tempDir();
        $codex = $dir . '/config.toml';
        file_put_contents($codex, <<<'TOML'
model_provider = "ZAI"
model = "glm-5.4"

[model_providers.ZAI]
base_url = "https://open.example/api/v1"
env_key = "SWITON_LLM_IMPORT_TEST_KEY"
TOML);
        $importer = $this->importer($codex);
        putenv('SWITON_LLM_IMPORT_TEST_KEY=sk-from-env');
        try {
            $collected = $importer->collect();
        } finally {
            putenv('SWITON_LLM_IMPORT_TEST_KEY');
        }

        $this->assertSame('sk-from-env', $collected['endpoints'][0]['apiKey']);
        $this->assertSame(['glm-5.4'], $collected['endpoints'][0]['models']);
    }

    public function testOfficialChatCompletionsSample(): void
    {
        $dir = $this->tempDir();
        $codex = $dir . '/config.toml';
        file_put_contents($codex, <<<'TOML'
model = "gpt-4o"
model_provider = "openai-chat-completions"

[model_providers.openai-chat-completions]
name = "OpenAI using Chat Completions"
base_url = "https://api.openai.com/v1"
env_key = "OPENAI_API_KEY"
wire_api = "chat"
query_params = {}

[model_providers.azure]
name = "Azure"
base_url = "https://example.openai.azure.com/openai"
env_key = "AZURE_OPENAI_API_KEY"
query_params = { api-version = "2025-04-01-preview" }
wire_api = "responses"
TOML);
        putenv('OPENAI_API_KEY=sk-openai');
        try {
            $collected = $this->importer($codex)->collect();
        } finally {
            putenv('OPENAI_API_KEY');
        }

        $this->assertCount(1, $collected['endpoints']);
        $this->assertSame('openai-chat-completions', $collected['endpoints'][0]['name']);
        $this->assertSame('https://api.openai.com/v1', $collected['endpoints'][0]['baseUrl']);
        $this->assertSame(['gpt-4o'], $collected['endpoints'][0]['models']);
        $this->assertSame('sk-openai', $collected['endpoints'][0]['apiKey']);
        $this->assertSame(1, $collected['skipped']);
    }

    protected function importer(string $file): CodexImporter
    {
        $this->container->set(CodexImporter::class, [
            'class' => CodexImporter::class,
            'file' => $file,
        ]);

        return $this->container->get(CodexImporter::class);
    }

    protected function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/switon-llm-codex-' . bin2hex(random_bytes(4));
        mkdir($dir);

        return $dir;
    }
}
