<?php

declare(strict_types=1);

namespace Switon\Skill\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use Switon\Testing\TestCase;
use Switon\Yaml\YamlReaderInterface;

use function glob;
use function json_decode;

use const JSON_THROW_ON_ERROR;

/** Package site files for `extra.switon.sites`. */
#[CoversNothing]
class SiteFilesTest extends TestCase
{
    public function testComposerExtraListsTheSitesDirectory(): void
    {
        $composer = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $this->assertSame(
            ['@switon/skill/resources/sites'],
            $composer['extra']['switon']['sites'] ?? null,
        );
    }

    public function testSiteFilesAreSearchableCatalogs(): void
    {
        $dir = dirname(__DIR__, 2) . '/resources/sites';
        $files = glob($dir . '/*.yml');
        $this->assertSame(
            [$dir . '/clawhub.yml', $dir . '/skills-sh.yml', $dir . '/skillsmp.yml'],
            $files,
        );

        $reader = $this->container->get(YamlReaderInterface::class);
        foreach ($files as $file) {
            $meta = $reader->load($file);
            $this->assertIsArray($meta);
            $this->assertNotSame('', $meta['id'] ?? '');
            $this->assertNotSame('', $meta['description'] ?? '');
            $this->assertIsString($meta['request'] ?? null);
            $this->assertStringContainsString('{keyword}', $meta['request']);
            $this->assertSame('json', $meta['response']['kind'] ?? null);
            $this->assertNotSame('', $meta['response']['each'] ?? '');
            $this->assertArrayHasKey('title', $meta['response']['item'] ?? []);
            $this->assertArrayHasKey('url', $meta['response']['item'] ?? []);
            $this->assertArrayHasKey('snippet', $meta['response']['item'] ?? []);
        }

        $skillsmp = $reader->load($dir . '/skillsmp.yml');
        $this->assertSame(10, $skillsmp['size'] ?? null);
        $this->assertIsArray($skillsmp['response']['item']['url'] ?? null);
    }
}
