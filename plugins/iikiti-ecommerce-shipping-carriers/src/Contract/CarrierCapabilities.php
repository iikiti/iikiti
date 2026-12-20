<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Contract;

final readonly class CarrierCapabilities
{
	/**
	 * @param list<string> $supportedFormats
	 */
	public function __construct(
		public bool $liveRates = true,
		public bool $labels = true,
		public bool $voidLabel = true,
		public bool $webhooks = true,
		public bool $trackingPoll = true,
		public array $supportedFormats = ['pdf', 'zpl'],
	) {
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'liveRates' => $this->liveRates,
			'labels' => $this->labels,
			'voidLabel' => $this->voidLabel,
			'webhooks' => $this->webhooks,
			'trackingPoll' => $this->trackingPoll,
			'supportedFormats' => $this->supportedFormats,
		];
	}
}
