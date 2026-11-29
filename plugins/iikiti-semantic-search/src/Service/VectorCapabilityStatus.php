<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Service;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class VectorCapabilityStatus
{
	public function __construct(
		public bool $available,
		public bool $installed,
		public ?string $availableVersion,
		public ?string $installedVersion,
		public bool $schemaReady,
		public bool $halfvecSupported,
		public bool $iterativeScanSupported,
		public string $message,
	) {
	}

	/**
	 * @return array<string,mixed>
	 */
	public function toArray(): array
	{
		return [
			'available' => $this->available,
			'installed' => $this->installed,
			'availableVersion' => $this->availableVersion,
			'installedVersion' => $this->installedVersion,
			'schemaReady' => $this->schemaReady,
			'halfvecSupported' => $this->halfvecSupported,
			'iterativeScanSupported' => $this->iterativeScanSupported,
			'message' => $this->message,
		];
	}
}
