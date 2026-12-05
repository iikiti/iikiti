<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Service;

final readonly class LegalFrameworkRule
{
	public function __construct(
		public string $id,
		public string $label,
		public string $consentModel,
		public bool $gpcMandatory,
		public bool $requireEqualProminence,
		public bool $requireDoNotSellLink,
		public int $defaultRetentionDays,
		public ?int $gppSectionId = null,
		public bool $enableTcfApi = false,
		public bool $enableUspApi = false,
	) {
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'label' => $this->label,
			'consentModel' => $this->consentModel,
			'gpcMandatory' => $this->gpcMandatory,
			'requireEqualProminence' => $this->requireEqualProminence,
			'requireDoNotSellLink' => $this->requireDoNotSellLink,
			'defaultRetentionDays' => $this->defaultRetentionDays,
			'gppSectionId' => $this->gppSectionId,
			'enableTcfApi' => $this->enableTcfApi,
			'enableUspApi' => $this->enableUspApi,
		];
	}
}
