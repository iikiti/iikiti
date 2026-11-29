<?php

declare(strict_types=1);

namespace iikiti\CMS\Doctrine\Filter;

use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Filter\SQLFilter;
use iikiti\CMS\Entity\DbObject;

/**
 * Workflow-agnostic Doctrine SQL filter that restricts {@see DbObject} queries
 * to published/live rows (or rows visible as-of `published_at` in preview mode).
 *
 * Rows with `is_published IS NULL` (infrastructure DbObjects such as User, Site,
 * ApiToken, DigitalAsset) are always visible.
 */
final class PublishedObjectFilter extends SQLFilter
{
	public const FILTER_NAME = 'published_content';

	#[\Override]
	public function addFilterConstraint(ClassMetadata $targetEntity, string $targetTableAlias): string
	{
		if (DbObject::class !== $targetEntity->rootEntityName) {
			return '';
		}

		if ($this->hasParameter('published_at')) {
			$publishedAt = $this->getParameter('published_at');

			return sprintf(
				'(%1$s.is_published IS NULL OR ((%1$s.is_published = true OR (%1$s.publish_at IS NOT NULL AND %1$s.publish_at <= %2$s)) AND (%1$s.unpublish_at IS NULL OR %1$s.unpublish_at > %2$s)))',
				$targetTableAlias,
				$publishedAt,
			);
		}

		return sprintf(
			'(%1$s.is_published IS NULL OR (%1$s.is_published = true AND (%1$s.unpublish_at IS NULL OR %1$s.unpublish_at > CURRENT_TIMESTAMP)))',
			$targetTableAlias,
		);
	}
}
