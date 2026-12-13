<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Service;

use iikiti\Extension\Experiments\Entity\ExperimentDailyRollup;

final readonly class ExperimentConsentState
{
	public function __construct(
		public bool $consented,
		public ?string $visitorId,
		public string $ephemeralSeed,
	) {
	}

	public function getConsentStateLabel(): string
	{
		return $this->consented ? ExperimentDailyRollup::CONSENT_CONSENTED : ExperimentDailyRollup::CONSENT_COOKIELESS;
	}

	public function getSubjectKey(?int $authenticatedUserId = null): string
	{
		if ($this->consented && null !== $authenticatedUserId && $authenticatedUserId > 0) {
			return 'u:'.$authenticatedUserId;
		}
		if ($this->consented && null !== $this->visitorId && '' !== $this->visitorId) {
			return 'v:'.$this->visitorId;
		}

		return 'e:'.$this->ephemeralSeed;
	}
}
