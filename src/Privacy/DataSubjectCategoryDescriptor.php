<?php

declare(strict_types=1);

namespace iikiti\CMS\Privacy;

/**
 * Declares a category of personal data owned by a {@see DataSubjectContributorInterface}
 * for RoPA data inventory and retention policy bounds validation.
 */
final readonly class DataSubjectCategoryDescriptor
{
	public function __construct(
		public string $categoryKey,
		public string $label,
		public string $description,
		public ?int $defaultRetentionDays = null,
		public int $minRetentionDays = 1,
		public int $maxRetentionDays = 3650,
		public RetentionAction $defaultAction = RetentionAction::DELETE,
		public string $legalBasis = 'legitimate_interest',
		public bool $supportsHardDelete = true,
		public bool $legalHoldDefault = false,
	) {
		if (1 !== preg_match('/^[a-z0-9][a-z0-9._-]{1,79}$/D', $this->categoryKey)) {
			throw new \InvalidArgumentException(sprintf('Invalid categoryKey "%s".', $this->categoryKey));
		}
		if ($this->minRetentionDays < 1 || $this->maxRetentionDays < $this->minRetentionDays) {
			throw new \InvalidArgumentException(sprintf('Invalid retention bounds [%d, %d] for category "%s".', $this->minRetentionDays, $this->maxRetentionDays, $this->categoryKey));
		}
		if (null !== $this->defaultRetentionDays && ($this->defaultRetentionDays < $this->minRetentionDays || $this->defaultRetentionDays > $this->maxRetentionDays)) {
			throw new \InvalidArgumentException(sprintf('defaultRetentionDays (%d) must be within [%d, %d] for category "%s".', $this->defaultRetentionDays, $this->minRetentionDays, $this->maxRetentionDays, $this->categoryKey));
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'categoryKey' => $this->categoryKey,
			'label' => $this->label,
			'description' => $this->description,
			'defaultRetentionDays' => $this->defaultRetentionDays,
			'minRetentionDays' => $this->minRetentionDays,
			'maxRetentionDays' => $this->maxRetentionDays,
			'defaultAction' => $this->defaultAction->value,
			'legalBasis' => $this->legalBasis,
			'supportsHardDelete' => $this->supportsHardDelete,
			'legalHoldDefault' => $this->legalHoldDefault,
		];
	}
}
