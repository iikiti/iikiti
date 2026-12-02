<?php

declare(strict_types=1);

namespace iikiti\CMS\DigitalAsset\Publish;

use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Exception\DigitalAssetPublishBlockedException;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Extension point for core or plugin services to enforce pre-publish checks
 * before an existing digital asset transitions to `public` visibility.
 */
#[AutoconfigureTag('iikiti.digital_asset_publish_guard')]
interface DigitalAssetPublishGuardInterface
{
	/**
	 * @throws DigitalAssetPublishBlockedException when publishing must be blocked
	 */
	public function assertCanPublish(AbstractDigitalAsset $asset, ?User $actor = null): void;
}
