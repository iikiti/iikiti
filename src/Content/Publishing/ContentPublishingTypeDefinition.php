<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use iikiti\CMS\Entity\DbObject;

/**
 * Describes a publishable content type (core DbObject, plugin DbObject, or `site_home`).
 */
final readonly class ContentPublishingTypeDefinition
{
	/**
	 * @param class-string<DbObject>|null $entityClass
	 * @param list<string>                $recommendedAllowedWorkflowKeys
	 */
	public function __construct(
		public string $objectType,
		public ?string $entityClass,
		public string $label,
		public string $permissionObjectType,
		public bool $supportsUnpublish = true,
		public bool $publishOnCreate = false,
		public bool $supportsPreview = true,
		public ?string $defaultWorkflowKey = null,
		public array $recommendedAllowedWorkflowKeys = [],
		public ?string $previewRendererKey = null,
		public bool $enabled = true,
	) {
	}
}
