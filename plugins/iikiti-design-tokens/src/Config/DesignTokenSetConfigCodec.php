<?php

declare(strict_types=1);

namespace iikiti\Extension\DesignTokens\Config;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Transfer\Config\ApplyContext;
use iikiti\CMS\Transfer\Config\Codec\AbstractDbObjectConfigCodec;
use iikiti\CMS\Transfer\Config\ConfigScope;
use iikiti\Extension\DesignTokens\Entity\DesignTokenSet;
use iikiti\Extension\DesignTokens\Service\DtcgConverter;

/**
 * Config codec for `DesignTokenSet`, serializing token payloads in W3C DTCG JSON
 * format via `DtcgConverter`.
 */
final class DesignTokenSetConfigCodec extends AbstractDbObjectConfigCodec
{
	public function __construct(
		EntityManagerInterface $entityManager,
		private readonly DtcgConverter $dtcgConverter = new DtcgConverter(),
	) {
		parent::__construct($entityManager);
	}

	public function getType(): string
	{
		return 'design_token_set';
	}

	public function getScope(): ConfigScope
	{
		return ConfigScope::GLOBAL;
	}

	protected function getEntityClass(): string
	{
		return DesignTokenSet::class;
	}

	protected function extractDisplayKey(DbObject $object): string
	{
		$name = $object->getProperties()->get('name')?->getValue();

		return is_string($name) && '' !== trim($name) ? trim($name) : ($object->getUuid() ?? '');
	}

	protected function extractPayload(DbObject $item, array $sanitizedProperties): array
	{
		$settings = $sanitizedProperties['settings'] ?? [];
		$dtcg = is_array($settings) ? $this->dtcgConverter->export($settings) : [];
		unset($sanitizedProperties['settings']);

		return [
			'dtcg' => $dtcg,
			'properties' => $sanitizedProperties,
		];
	}

	protected function hydrateObject(DbObject $object, array $payload, ApplyContext $context): void
	{
		if (isset($payload['dtcg']) && is_array($payload['dtcg'])) {
			$imported = $this->dtcgConverter->import($payload['dtcg']);
			$object->setProperty('settings', $imported);
		}
	}
}
