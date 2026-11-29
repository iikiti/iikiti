<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Implemented by core and plugins to register publishable content types,
 * default editorial workflows, and preview renderers.
 */
#[AutoconfigureTag('iikiti.cms.content_publishing_type')]
interface ContentPublishingTypeProviderInterface
{
	/** @return iterable<ContentPublishingTypeDefinition> */
	public function getPublishingTypes(): iterable;
}
