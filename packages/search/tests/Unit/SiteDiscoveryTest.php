<?php

declare(strict_types=1);

namespace Switon\Search\Tests\Unit;

use ArrayIterator;
use PHPUnit\Framework\Attributes\CoversClass;
use Switon\ComposerExtra\ComposerExtraInterface;
use Switon\Search\SiteDiscovery;
use Switon\Search\Sites;
use Switon\Search\Tests\ToolTestCase;

use function bin2hex;
use function copy;
use function file_get_contents;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function rmdir;
use function str_replace;
use function sys_get_temp_dir;
use function unlink;

#[CoversClass(SiteDiscovery::class)]
class SiteDiscoveryTest extends ToolTestCase
{
    public function testDiscoverLoadsExtraDirectoriesAsDefaults(): void
    {
        $extra = $this->createStub(ComposerExtraInterface::class);
        $extra->method('collect')->willReturn([dirname(__DIR__) . '/Fixtures/sites']);
        $sites = $this->make(Sites::class, [
            'paths' => new ArrayIterator(['/no/such/site-dir']),
        ]);

        $this->make(SiteDiscovery::class, [
            'composerExtra' => $extra,
            'sites' => $sites,
        ])->discover();

        $this->assertTrue($sites->has('extra-stub'), 'extra.switon.sites directories load as defaults');
        $this->assertFalse($sites->has('zhihu'));
    }

    public function testDiscoverDoesNothingWhenCollectIsEmpty(): void
    {
        $extra = $this->createStub(ComposerExtraInterface::class);
        $extra->method('collect')->willReturn([]);
        $sites = $this->make(Sites::class, [
            'paths' => new ArrayIterator(['/no/such/site-dir']),
        ]);

        $this->make(SiteDiscovery::class, [
            'composerExtra' => $extra,
            'sites' => $sites,
        ])->discover();

        $this->assertSame([], $sites->all());
    }

    public function testDiscoverLoadsThisPackageSitesFromComposerExtra(): void
    {
        $sites = $this->make(Sites::class, [
            'paths' => new ArrayIterator(['/no/such/site-dir']),
        ]);
        $this->make(SiteDiscovery::class, ['sites' => $sites])->discover();

        $this->assertTrue($sites->has('github'), 'extra.switon.sites includes this package resources/sites');
        $this->assertContains(
            '@switon/search/resources/sites',
            $this->container->get(ComposerExtraInterface::class)->collect('switon.sites'),
        );
    }

    public function testLaterExtraDirectoryReplacesTheSameId(): void
    {
        $first = sys_get_temp_dir() . '/switon-sites-' . bin2hex(random_bytes(4));
        $second = sys_get_temp_dir() . '/switon-sites-' . bin2hex(random_bytes(4));
        mkdir($first, 0777, true);
        mkdir($second, 0777, true);
        copy(dirname(__DIR__) . '/Fixtures/sites/extra-stub.yml', $first . '/extra-stub.yml');
        $override = $second . '/extra-stub.yml';
        file_put_contents($override, str_replace(
            'Directory registered through extra.switon.sites.',
            'Later extra directory.',
            (string) file_get_contents(dirname(__DIR__) . '/Fixtures/sites/extra-stub.yml'),
        ));

        $extra = $this->createStub(ComposerExtraInterface::class);
        $extra->method('collect')->willReturn([$first, $second]);
        $sites = $this->make(Sites::class, [
            'paths' => new ArrayIterator(['/no/such/site-dir']),
        ]);
        try {
            $this->make(SiteDiscovery::class, [
                'composerExtra' => $extra,
                'sites' => $sites,
            ])->discover();

            $this->assertSame('Later extra directory.', $sites->get('extra-stub')->description);
        } finally {
            unlink($first . '/extra-stub.yml');
            unlink($override);
            rmdir($first);
            rmdir($second);
        }
    }

    public function testReloadOverridesDiscoveredSitesOnTheSameId(): void
    {
        $dir = sys_get_temp_dir() . '/switon-sites-' . bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        copy(dirname(__DIR__) . '/Fixtures/sites/extra-stub.yml', $dir . '/extra-stub.yml');
        $override = $dir . '/extra-stub.yml';
        file_put_contents($override, str_replace(
            'Directory registered through extra.switon.sites.',
            'Overridden by a later path.',
            (string) file_get_contents($override),
        ));

        $extra = $this->createStub(ComposerExtraInterface::class);
        $extra->method('collect')->willReturn([dirname(__DIR__) . '/Fixtures/sites']);
        $sites = $this->make(Sites::class, [
            'paths' => new ArrayIterator([$dir]),
        ]);
        try {
            $this->make(SiteDiscovery::class, [
                'composerExtra' => $extra,
                'sites' => $sites,
            ])->discover();
            $sites->reload();

            $this->assertSame('Overridden by a later path.', $sites->get('extra-stub')->description);
        } finally {
            unlink($override);
            rmdir($dir);
        }
    }
}
