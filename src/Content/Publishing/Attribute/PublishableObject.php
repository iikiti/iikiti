<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing\Attribute;

/**
 * Marks a {@see \iikiti\CMS\Entity\DbObject} subclass as governed by the
 * editorial publishing workflow and automatic published-state querying.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class PublishableObject
{
	public function __construct(
		public bool $enabled = true,
		public bool $supportsUnpublish = true,
		public bool $publishOnCreate = false,
		public ?string $defaultWorkflowKey = null,
		public ?string $permissionObjectType = null,
	) {
	}
}
