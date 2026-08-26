<?php

declare(strict_types=1);

namespace Switon\Llm\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use Switon\Llm\Import\CatalogMerge;
use Switon\Llm\OpenAi;
use Switon\Llm\Tests\TestCase;

#[CoversClass(CatalogMerge::class)]
class CatalogMergeTest extends TestCase
{
    public function testExistingKeyIsKeptAndNewModelIsAppended(): void
    {
        $merged = $this->container->get(CatalogMerge::class)->merge([
            'providers' => [
                'bigmodel' => [
                    'class' => OpenAi::class,
                    'apiKey' => 'sk-kept',
                    'baseUrl' => 'https://open.example/api/v1',
                    'models' => [
                        'glm' => ['model' => 'glm-5.3', 'image' => false],
                    ],
                ],
            ],
            'aliases' => ['main' => 'bigmodel/glm'],
        ], [[
            'name' => 'ZAI',
            'class' => OpenAi::class,
            'baseUrl' => 'https://open.example/api/v1',
            'apiKey' => 'sk-from-env',
            'models' => ['glm-5.4'],
            'description' => 'Codex',
            'windows' => ['glm-5.4' => 131072],
        ]]);

        $provider = $merged['document']['providers']['bigmodel'];
        $this->assertSame('sk-kept', $provider['apiKey']);
        $this->assertSame('glm-5.3', $provider['models']['glm']['model']);
        $this->assertFalse($provider['models']['glm']['image']);
        $this->assertArrayNotHasKey('window', $provider['models']['glm']);
        $this->assertSame('glm-5.4', $provider['models']['glm-5.4']['model']);
        $this->assertSame(131072, $provider['models']['glm-5.4']['window']);
        $this->assertSame(['main' => 'bigmodel/glm'], $merged['document']['aliases']);
        $this->assertSame('bigmodel', $merged['rows'][0]['name']);
    }
}
