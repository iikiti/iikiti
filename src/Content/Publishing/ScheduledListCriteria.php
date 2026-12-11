<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

/**
 * Optional calendar/board filters for {@see ContentPublishingManager::listScheduled()}.
 * All values are already validated by the caller (controller) except the date range ordering,
 * which is enforced here so every entry point shares the same rule.
 */
final readonly class ScheduledListCriteria
{
	/** Upper bound on a calendar window so a single request cannot scan unbounded history. */
	public const MAX_RANGE_DAYS = 100;

	public function __construct(
		public ?\DateTimeImmutable $from = null,
		public ?\DateTimeImmutable $to = null,
		public ?string $contentTypeSlug = null,
		public ?string $locale = null,
		public ?int $releaseId = null,
	) {
		if (null !== $from && null !== $to) {
			if ($to < $from) {
				throw new \InvalidArgumentException('"to" must not be before "from".');
			}
			if ($to->getTimestamp() - $from->getTimestamp() > self::MAX_RANGE_DAYS * 86400) {
				throw new \InvalidArgumentException(sprintf('Date range may not exceed %d days.', self::MAX_RANGE_DAYS));
			}
		}
		if (null !== $releaseId && $releaseId < 1) {
			throw new \InvalidArgumentException('releaseId must be a positive integer.');
		}
	}

	public function isEmpty(): bool
	{
		return null === $this->from && null === $this->to && null === $this->contentTypeSlug &&
			null === $this->locale && null === $this->releaseId;
	}
}
