<?php

declare(strict_types=1);

namespace iikiti\CMS\DigitalAsset\Publish;

use iikiti\CMS\Entity\AbstractDigitalAsset;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Extension point allowing security plugins (e.g. malware scanning) to force
 * newly uploaded/replaced digital assets into `private` quarantine prior to
 * initial INSERT, record quarantine metadata post-flush inside the same
 * transaction, and block duplicate reuse of infected/quarantined assets.
 */
#[AutoconfigureTag('iikiti.digital_asset_upload_quarantine_policy')]
interface DigitalAssetUploadQuarantinePolicyInterface
{
	/**
	 * Called pre-flush. Returns true if the asset's visibility must be forced
	 * to `private` before persisting.
	 */
	public function prepareUpload(AbstractDigitalAsset $asset, string $requestedVisibility): bool;

	/**
	 * Called post-flush inside the same DB transaction once `$asset->getId()`
	 * is assigned.
	 */
	public function recordUploadQuarantine(AbstractDigitalAsset $asset, string $requestedVisibility): void;

	/**
	 * Called for DUPLICATE_POLICY_REUSE matches. Return false if the matched
	 * asset must not be reused (e.g. infected or actively quarantined).
	 */
	public function canReuseDuplicate(AbstractDigitalAsset $match): bool;

	/**
	 * Returns true when an existing binary checksum already has a verified
	 * clean verdict (used by rollback to decide whether re-quarantine is needed).
	 */
	public function isChecksumVerifiedClean(AbstractDigitalAsset $asset, string $checksum): bool;
}
