<?php

declare(strict_types=1);

namespace iikiti\CMS\ConnectedAccounts;

final readonly class HeadTagDescriptor
{
	/**
	 * @param array<string,mixed>        $parameters
	 * @param array<string,list<string>> $cspRequirements
	 */
	public function __construct(
		public string $providerKey,
		public string $dedupProvider,
		public string $resourceId,
		public string $scriptUrl,
		public array $parameters = [],
		public bool $requireConsent = true,
		public string $consentCategory = 'analytics',
		public array $cspRequirements = [],
	) {
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'providerKey' => $this->providerKey,
			'dedupProvider' => $this->dedupProvider,
			'resourceId' => $this->resourceId,
			'scriptUrl' => $this->scriptUrl,
			'parameters' => $this->parameters,
			'requireConsent' => $this->requireConsent,
			'consentCategory' => $this->consentCategory,
			'cspRequirements' => $this->cspRequirements,
		];
	}
}
