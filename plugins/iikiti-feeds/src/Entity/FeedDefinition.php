<?php

declare(strict_types=1);

namespace iikiti\Extension\Feeds\Entity;

use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\Extension\Feeds\Repository\FeedDefinitionRepository;

/**
 * Site-scoped RSS 2.0 / Atom 1.0 feed definition served under fixed prefix
 * `/feeds/{slug}.xml` (or default `/feed.xml` / `/atom.xml`).
 */
#[ORM\Entity(repositoryClass: FeedDefinitionRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[DbObjectDiscriminator('feed_definition')]
class FeedDefinition extends DbObject
{
	public const bool SITE_SPECIFIC = true;

	public function getSlug(): string
	{
		return $this->strProp('slug');
	}

	public function setSlug(string $slug): void
	{
		$this->setProperty('slug', $slug);
	}

	public function getFeedTitle(): string
	{
		return $this->strProp('feed_title');
	}

	public function setFeedTitle(string $title): void
	{
		$this->setProperty('feed_title', $title);
		$this->setProperty('title', $title);
	}

	public function getDescription(): string
	{
		return $this->strProp('description');
	}

	public function setDescription(string $description): void
	{
		$this->setProperty('description', $description);
	}

	public function getFormat(): string
	{
		$fmt = $this->strProp('format');

		return 'atom' === $fmt ? 'atom' : 'rss2';
	}

	public function setFormat(string $format): void
	{
		$this->setProperty('format', 'atom' === $format ? 'atom' : 'rss2');
	}

	/** @return list<string> */
	public function getSourceTypes(): array
	{
		$raw = $this->getProperties()->get('source_types')?->getValue();

		return is_array($raw) ? array_values(array_filter($raw, 'is_string')) : ['page'];
	}

	/** @param list<string> $types */
	public function setSourceTypes(array $types): void
	{
		$this->setProperty('source_types', $types);
	}

	public function getMaxItems(): int
	{
		$val = $this->getProperties()->get('max_items')?->getValue();

		return is_numeric($val) ? max(1, min(200, (int) $val)) : 25;
	}

	public function setMaxItems(int $maxItems): void
	{
		$this->setProperty('max_items', max(1, min(200, $maxItems)));
	}

	public function getLanguage(): string
	{
		$lang = $this->strProp('language');

		return '' !== $lang ? $lang : 'en';
	}

	public function setLanguage(string $language): void
	{
		$this->setProperty('language', $language);
	}

	public function isAutodiscover(): bool
	{
		return false !== $this->getProperties()->get('autodiscover')?->getValue();
	}

	public function setAutodiscover(bool $autodiscover): void
	{
		$this->setProperty('autodiscover', $autodiscover);
	}

	public function isEnabled(): bool
	{
		return false !== $this->getProperties()->get('enabled')?->getValue();
	}

	public function setEnabled(bool $enabled): void
	{
		$this->setProperty('enabled', $enabled);
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->getId(),
			'slug' => $this->getSlug(),
			'title' => $this->getFeedTitle(),
			'description' => $this->getDescription(),
			'format' => $this->getFormat(),
			'routePath' => '/feeds/'.$this->getSlug().'.xml',
			'sourceTypes' => $this->getSourceTypes(),
			'maxItems' => $this->getMaxItems(),
			'language' => $this->getLanguage(),
			'autodiscover' => $this->isAutodiscover(),
			'enabled' => $this->isEnabled(),
		];
	}

	private function strProp(string $name): string
	{
		$val = $this->getProperties()->get($name)?->getValue();

		return is_string($val) ? $val : '';
	}
}
