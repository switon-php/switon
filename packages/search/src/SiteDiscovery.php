<?php

declare(strict_types=1);

namespace Switon\Search;

use Switon\ComposerExtra\ComposerExtraInterface;
use Switon\Core\Attribute\Autowired;
use Switon\Core\FilesystemInterface;

/**
 * Loads `extra.switon.sites` into {@see SitesInterface} via {@see SitesInterface::set()}.
 *
 * Guidance: an id already registered stays if a later {@see SitesInterface::reload()} does not
 * replace it. Boot runs this before reload so package directories are defaults.
 *
 * @see SiteDiscoveryInterface
 */
class SiteDiscovery implements SiteDiscoveryInterface
{
    #[Autowired] protected ComposerExtraInterface $composerExtra;
    #[Autowired] protected FilesystemInterface $filesystem;
    #[Autowired] protected SitesInterface $sites;

    public function discover(): void
    {
        foreach ($this->composerExtra->collect('switon.sites') as $path) {
            foreach ($this->filesystem->glob($path . '/*.yml') as $file) {
                $this->sites->set($this->sites->load($file));
            }
        }
    }
}
