<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Compliance;

use iikiti\CMS\Entity\DbObject;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Extensible SPI allowing core and plugins to expose plain-text segments from
 * publishable content objects (Pages, Custom Content Entries, Products, Events)
 * to the Brand Voice, Style Guide & Regulatory Claim Linter.
 */
#[AutoconfigureTag('iikiti.content.text_extractor')]
interface ContentTextExtractorInterface
{
	public function supports(DbObject $object): bool;

	/**
	 * @return list<ContentTextSegment>
	 */
	public function extract(DbObject $object, ?string $locale = null, bool $draft = true): array;
}
