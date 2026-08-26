<?php

declare(strict_types=1);

namespace Switon\Search;

/**
 * Loads `extra.switon.sites` onto {@see SitesInterface} as package defaults.
 *
 * @see SiteDiscovery
 */
interface SiteDiscoveryInterface
{
    /** Register `extra.switon.sites` rows onto {@see SitesInterface}. */
    public function discover(): void;
}
