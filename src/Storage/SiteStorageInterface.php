<?php

declare(strict_types=1);

namespace iikiti\CMS\Storage;

/**
 * Site-scoped storage contract recommended for plugins so file access stays
 * isolated within the active site's configured storage driver/mount.
 */
interface SiteStorageInterface extends AssetStorageInterface
{
}
