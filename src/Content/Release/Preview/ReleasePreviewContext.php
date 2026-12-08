<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Release\Preview;

use iikiti\CMS\Entity\Content\ContentReleasePreviewLink;
use iikiti\CMS\Entity\Object\ContentRelease;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Holds the active site-wide Release Preview state for the current request.
 */
final class ReleasePreviewContext implements ResetInterface
{
	private ?ContentRelease $release = null;
	private ?ContentReleasePreviewLink $link = null;
	private ?ReleasePreviewOverlayBag $overlay = null;
	private ?string $rawCookieValue = null;
	private int $itemCount = 0;

	public function activate(
		ContentRelease $release,
		ContentReleasePreviewLink $link,
		ReleasePreviewOverlayBag $overlay,
		string $rawCookieValue,
		int $itemCount,
	): void {
		$this->release = $release;
		$this->link = $link;
		$this->overlay = $overlay;
		$this->rawCookieValue = $rawCookieValue;
		$this->itemCount = $itemCount;
	}

	public function isActive(): bool
	{
		return null !== $this->release && null !== $this->overlay;
	}

	public function getRelease(): ?ContentRelease
	{
		return $this->release;
	}

	public function getLink(): ?ContentReleasePreviewLink
	{
		return $this->link;
	}

	public function getOverlay(): ?ReleasePreviewOverlayBag
	{
		return $this->overlay;
	}

	public function getRawCookieValue(): ?string
	{
		return $this->rawCookieValue;
	}

	public function getItemCount(): int
	{
		return $this->itemCount;
	}

	#[\Override]
	public function reset(): void
	{
		$this->release = null;
		$this->link = null;
		$this->overlay = null;
		$this->rawCookieValue = null;
		$this->itemCount = 0;
	}
}
