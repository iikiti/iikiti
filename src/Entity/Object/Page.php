<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Object;

use ApiPlatform\Metadata\ApiResource;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Content\Publishing\Attribute\PublishableObject;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Repository\Object\PageRepository;

/**
 * Page entity with optional hierarchy (`page_parent_id`, `page_path`,
 * `page_position`) and localized block/title variants.
 */
#[ORM\Entity(repositoryClass: PageRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[ApiResource(graphQlOperations: [])]
#[PublishableObject(supportsUnpublish: true, publishOnCreate: false)]
class Page extends DbObject
{
	#[ORM\Column(name: 'page_parent_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $parentId = null;

	#[ORM\Column(name: 'page_path', type: Types::STRING, length: 512, nullable: true)]
	private ?string $pagePath = null;

	#[ORM\Column(name: 'page_position', type: Types::INTEGER, nullable: true)]
	private ?int $position = 0;

	public function getParentId(): ?int
	{
		return null !== $this->parentId ? (int) $this->parentId : null;
	}

	public function setParentId(?int $parentId): void
	{
		$this->parentId = $parentId;
	}

	public function getPagePath(): ?string
	{
		return $this->pagePath;
	}

	public function setPagePath(?string $pagePath): void
	{
		$this->pagePath = $pagePath;
	}

	public function getPosition(): int
	{
		return $this->position ?? 0;
	}

	public function setPosition(int $position): void
	{
		$this->position = $position;
	}

	public function getTitle(?string $locale = null): string
	{
		if (is_string($locale) && '' !== $locale) {
			$settings = $this->getProperties()->get('settings')?->getValue();
			$localizedTitles = is_array($settings['localized_titles'] ?? null) ? $settings['localized_titles'] : [];
			foreach ($this->localeLookupCandidates($locale) as $candidate) {
				if (is_string($localizedTitles[$candidate] ?? null) && '' !== trim($localizedTitles[$candidate])) {
					return trim($localizedTitles[$candidate]);
				}
			}
		}

		$raw = $this->getProperties()->get('title')?->getValue();

		return is_string($raw) ? $raw : '';
	}

	public function getSlug(): ?string
	{
		$raw = $this->getProperties()->get('slug')?->getValue();

		return is_string($raw) && '' !== trim($raw) ? trim($raw) : null;
	}

	public function getDynamicVersion(): int
	{
		$raw = $this->getProperties()->get('dynamic_version')?->getValue();

		return is_numeric($raw) ? (int) $raw : 0;
	}

	/**
	 * @return list<string>
	 */
	public function getLocalizedVariants(): array
	{
		$draft = $this->getProperties()->get('dynamic_blocks_draft_locales')?->getValue();
		$live = $this->getProperties()->get('dynamic_blocks_locales')?->getValue();
		$keys = array_unique([
			...(is_array($draft) ? array_keys($draft) : []),
			...(is_array($live) ? array_keys($live) : []),
		]);
		sort($keys);

		return array_map('strval', $keys);
	}

	/**
	 * @return array<string, list<array<string, mixed>>>|null
	 */
	public function getDynamicBlocksForLocale(?string $locale, bool $draft = false): ?array
	{
		if (is_string($locale) && '' !== $locale) {
			$localeKey = $draft ? 'dynamic_blocks_draft_locales' : 'dynamic_blocks_locales';
			$map = $this->getProperties()->get($localeKey)?->getValue();
			if (is_array($map)) {
				foreach ($this->localeLookupCandidates($locale) as $candidate) {
					if (is_array($map[$candidate] ?? null)) {
						return $map[$candidate];
					}
				}
			}
			if ($draft) {
				$liveMap = $this->getProperties()->get('dynamic_blocks_locales')?->getValue();
				if (is_array($liveMap)) {
					foreach ($this->localeLookupCandidates($locale) as $candidate) {
						if (is_array($liveMap[$candidate] ?? null)) {
							return $liveMap[$candidate];
						}
					}
				}
			} else {
				$fallbackLive = $this->getProperties()->get('dynamic_blocks')?->getValue();
				if (is_array($fallbackLive)) {
					return $fallbackLive;
				}
			}
		}

		$key = $draft ? 'dynamic_blocks_draft' : 'dynamic_blocks';
		$blocks = $this->getProperties()->get($key)?->getValue();

		return is_array($blocks) ? $blocks : null;
	}

	/**
	 * @return list<string>
	 */
	private function localeLookupCandidates(string $locale): array
	{
		$candidates = [$locale];
		$parsed = \iikiti\CMS\Value\LocaleTag::tryFromString($locale);
		if (null !== $parsed) {
			$canonical = $parsed->getTag();
			$candidates[] = $canonical;
			$lang = explode('-', $canonical)[0];
			if ('' !== $lang) {
				$candidates[] = $lang;
			}
		}

		return array_values(array_unique($candidates));
	}
}
