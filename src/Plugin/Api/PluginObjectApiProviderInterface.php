<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Api;

use iikiti\CMS\Entity\DbObject;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Implemented by plugins that explicitly expose `DbObject` subtypes through the
 * generic `/api/admin/plugins/{slug}/objects/{type}` API.
 */
#[AutoconfigureTag('iikiti.plugin.object_api_provider')]
interface PluginObjectApiProviderInterface
{
	public function getPluginSlug(): string;

	/**
	 * Map of URL-safe type slug => concrete `DbObject` subclass FQCN.
	 *
	 * @return array<string, class-string<DbObject>>
	 */
	public function getExposedObjectTypes(): array;
}
