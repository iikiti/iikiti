<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Contract;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\User;
use iikiti\Extension\Translation\Dto\ApplyTranslationResult;
use iikiti\Extension\Translation\Dto\TranslatableUnit;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * SPI for content types that participate in coverage/drift tracking,
 * side-by-side translation editing, XLIFF/JSON exchange, and AI drafts.
 */
#[AutoconfigureTag('iikiti.translation.target_provider')]
interface TranslatableTargetProviderInterface
{
	public function getObjectType(): string;

	public function loadObject(int $siteId, int $objectId): ?DbObject;

	/**
	 * @return list<int>
	 */
	public function listSiteObjectIds(int $siteId, int $limit = 100, int $offset = 0): array;

	/**
	 * @return list<TranslatableUnit>
	 */
	public function extractUnits(DbObject $object, string $sourceLocale, string $targetLocale, bool $preferDraft = false): array;

	/**
	 * @param array<string, string> $translatedUnits unitId => translated text
	 */
	public function applyTranslations(
		DbObject $object,
		string $targetLocale,
		array $translatedUnits,
		User $actor,
		bool $publish = false,
		?string $ifMatchVersion = null,
	): ApplyTranslationResult;
}
