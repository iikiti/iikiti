<?php

declare(strict_types=1);

namespace iikiti\Extension\Sync\Config;

use Doctrine\Common\Collections\ArrayCollection;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\ExternalDigitalAsset;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Transfer\Config\ApplyContext;
use iikiti\CMS\Transfer\Config\Codec\AbstractDbObjectConfigCodec;
use iikiti\CMS\Transfer\Config\ConfigItem;
use iikiti\CMS\Transfer\Config\ConfigScope;

/**
 * Opt-in metadata sync codec for Digital Assets (`isGitOpsEligible() === false`).
 * Global scope (`AbstractDigitalAsset::SITE_SPECIFIC = false`, `site_id = 0`).
 * Serializes metadata, storage_key, and SHA-256 checksum only — never raw bytes.
 */
final class DigitalAssetSyncCodec extends AbstractDbObjectConfigCodec
{
	public function getType(): string
	{
		return 'digital_asset';
	}

	public function getScope(): ConfigScope
	{
		return ConfigScope::GLOBAL;
	}

	public function isGitOpsEligible(): bool
	{
		return false;
	}

	protected function getEntityClass(): string
	{
		return AbstractDigitalAsset::class;
	}

	protected function extractDisplayKey(DbObject $object): string
	{
		assert($object instanceof AbstractDigitalAsset);
		$title = $object->getTitle();

		return '' !== trim($title) ? trim($title) : ($object->getUuid() ?? '');
	}

	protected function extractPayload(DbObject $item, array $sanitizedProperties): array
	{
		assert($item instanceof AbstractDigitalAsset);

		return [
			'assetKind' => $item instanceof ExternalDigitalAsset ? 'external' : 'uploaded',
			'checksum' => $item->getChecksum(),
			'externalUri' => $item->getExternalUri(),
			'mimeType' => $item->getMimeType(),
			'originalName' => $item->getOriginalName(),
			'properties' => $sanitizedProperties,
			'size' => $item->getSize(),
			'storageKey' => $item->getStorageKey(),
			'title' => $item->getTitle(),
			'visibility' => $item->getVisibility(),
		];
	}

	public function apply(ConfigItem $item, ApplyContext $context): void
	{
		if ($context->dryRun) {
			return;
		}
		$existing = $this->entityManager->getRepository(AbstractDigitalAsset::class)->findOneBy(['uuid' => strtolower($item->key)]);
		$payload = $item->payload;
		$title = is_string($payload['title'] ?? null) ? $payload['title'] : 'Synced asset';
		$mimeType = is_string($payload['mimeType'] ?? null) ? $payload['mimeType'] : 'application/octet-stream';
		$isExternal = 'external' === ($payload['assetKind'] ?? 'uploaded');

		if ($existing instanceof AbstractDigitalAsset) {
			$asset = $existing;
			$asset->setTitle($title)->setMimeType($mimeType);
		} else {
			$asset = $isExternal ?
				new ExternalDigitalAsset($title, $mimeType, bin2hex(random_bytes(32))) :
				new UploadedDigitalAsset($title, $mimeType, bin2hex(random_bytes(32)));
			$asset->setProperties(new ArrayCollection());
			$asset->assignUuid($item->key);
			$asset->setSiteId(0);
			$asset->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
			$asset->setCreatorId(ctype_digit($context->actorId) ? (int) $context->actorId : 1);
		}

		if (array_key_exists('originalName', $payload)) {
			$asset->setOriginalName(is_string($payload['originalName']) ? $payload['originalName'] : null);
		}
		if (array_key_exists('externalUri', $payload)) {
			$asset->setExternalUri(is_string($payload['externalUri']) ? $payload['externalUri'] : null);
		}
		if (isset($payload['visibility']) && is_string($payload['visibility']) && in_array($payload['visibility'], ['private', 'public'], true)) {
			$asset->setVisibility($payload['visibility']);
		}
		if (isset($payload['storageKey']) && is_string($payload['storageKey'])) {
			$asset->setStorageKey($payload['storageKey']);
		}
		if (isset($payload['size']) && is_int($payload['size'])) {
			$asset->setSize($payload['size']);
		}
		if (array_key_exists('checksum', $payload)) {
			$asset->setChecksum(is_string($payload['checksum']) ? $payload['checksum'] : null);
		}

		$properties = $payload['properties'] ?? [];
		if (is_array($properties)) {
			foreach ($properties as $name => $value) {
				if (!is_string($name)) {
					continue;
				}
				if (is_array($value) && 1 === count($value) && isset($value['secretRef'])) {
					continue;
				}
				$asset->setProperty($name, $value);
			}
		}

		$this->entityManager->persist($asset);
		$this->entityManager->flush();
	}
}
