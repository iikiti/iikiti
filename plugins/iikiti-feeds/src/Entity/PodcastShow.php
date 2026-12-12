<?php

declare(strict_types=1);

namespace iikiti\Extension\Feeds\Entity;

use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\Extension\Feeds\Repository\PodcastShowRepository;

/**
 * Site-scoped Podcast Show entity generating Apple Podcasts (`itunes:*`) and
 * Podcasting 2.0 (`podcast:*`) RSS 2.0 feeds under `/podcasts/{slug}.xml`.
 */
#[ORM\Entity(repositoryClass: PodcastShowRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[DbObjectDiscriminator('podcast_show')]
class PodcastShow extends DbObject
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

	public function getShowTitle(): string
	{
		return $this->strProp('show_title');
	}

	public function setShowTitle(string $title): void
	{
		$this->setProperty('show_title', $title);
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

	public function getAuthor(): string
	{
		return $this->strProp('author');
	}

	public function setAuthor(string $author): void
	{
		$this->setProperty('author', $author);
	}

	public function getOwnerName(): string
	{
		return $this->strProp('owner_name');
	}

	public function setOwnerName(string $ownerName): void
	{
		$this->setProperty('owner_name', $ownerName);
	}

	public function getOwnerEmail(): string
	{
		return $this->strProp('owner_email');
	}

	public function setOwnerEmail(string $ownerEmail): void
	{
		$this->setProperty('owner_email', $ownerEmail);
	}

	public function getLanguage(): string
	{
		$lang = $this->strProp('language');

		return '' !== $lang ? $lang : 'en-us';
	}

	public function setLanguage(string $language): void
	{
		$this->setProperty('language', $language);
	}

	public function getArtworkUrl(): string
	{
		return $this->strProp('artwork_url');
	}

	public function setArtworkUrl(string $artworkUrl): void
	{
		$this->setProperty('artwork_url', $artworkUrl);
	}

	/** @return list<string> */
	public function getCategories(): array
	{
		$raw = $this->getProperties()->get('categories')?->getValue();

		return is_array($raw) ? array_values(array_filter($raw, 'is_string')) : [];
	}

	/** @param list<string> $categories */
	public function setCategories(array $categories): void
	{
		$this->setProperty('categories', $categories);
	}

	public function isExplicit(): bool
	{
		return true === $this->getProperties()->get('explicit')?->getValue();
	}

	public function setExplicit(bool $explicit): void
	{
		$this->setProperty('explicit', $explicit);
	}

	public function getShowType(): string
	{
		$t = $this->strProp('show_type');

		return 'serial' === $t ? 'serial' : 'episodic';
	}

	public function setShowType(string $showType): void
	{
		$this->setProperty('show_type', 'serial' === $showType ? 'serial' : 'episodic');
	}

	public function isLocked(): bool
	{
		return true === $this->getProperties()->get('locked')?->getValue();
	}

	public function setLocked(bool $locked): void
	{
		$this->setProperty('locked', $locked);
	}

	public function getSourceContentType(): string
	{
		return $this->strProp('source_content_type');
	}

	public function setSourceContentType(string $sourceContentType): void
	{
		$this->setProperty('source_content_type', $sourceContentType);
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
			'title' => $this->getShowTitle(),
			'description' => $this->getDescription(),
			'author' => $this->getAuthor(),
			'ownerName' => $this->getOwnerName(),
			'ownerEmail' => $this->getOwnerEmail(),
			'language' => $this->getLanguage(),
			'artworkUrl' => $this->getArtworkUrl(),
			'categories' => $this->getCategories(),
			'explicit' => $this->isExplicit(),
			'showType' => $this->getShowType(),
			'locked' => $this->isLocked(),
			'sourceContentType' => $this->getSourceContentType(),
			'routePath' => '/podcasts/'.$this->getSlug().'.xml',
			'enabled' => $this->isEnabled(),
		];
	}

	private function strProp(string $name): string
	{
		$val = $this->getProperties()->get($name)?->getValue();

		return is_string($val) ? $val : '';
	}
}
