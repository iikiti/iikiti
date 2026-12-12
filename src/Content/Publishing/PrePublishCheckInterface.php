<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Allows core and plugins to run server-side pre-publish checks before content
 * transitions into published, approved, or scheduled states.
 */
#[AutoconfigureTag('iikiti.content.pre_publish_check')]
interface PrePublishCheckInterface
{
	/**
	 * @param array<string, mixed> $context
	 *
	 * @return list<PrePublishCheckViolation>
	 */
	public function check(
		DbObject $object,
		?Site $site,
		?User $actor,
		string $transition,
		array $context = [],
	): array;
}
