<?php

declare(strict_types=1);

namespace iikiti\CMS\DigitalAsset\Publish;

use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Object\User;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Extension point enforcing pre-delivery security checks (e.g. blocking
 * quarantined or infected binaries) for public delivery, signed URL minting,
 * and version downloads.
 *
 * Callers serving derived variants MUST pass the source asset or version
 * checksum, never the derived variant's checksum.
 */
#[AutoconfigureTag('iikiti.digital_asset_delivery_guard')]
interface DigitalAssetDeliveryGuardInterface
{
	/**
	 * @throws AccessDeniedHttpException when delivery must be denied
	 */
	public function assertCanDeliver(
		AbstractDigitalAsset $asset,
		?string $checksum = null,
		?int $versionNumber = null,
		?User $actor = null,
	): void;
}
