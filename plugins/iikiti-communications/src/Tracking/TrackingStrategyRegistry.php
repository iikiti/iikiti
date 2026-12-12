<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Tracking;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class TrackingStrategyRegistry
{
	/** @var array<string, ClickTrackingStrategyInterface> */
	private array $clickStrategies = [];

	/** @var array<string, OpenTrackingStrategyInterface> */
	private array $openStrategies = [];

	/**
	 * @param iterable<ClickTrackingStrategyInterface> $clickStrategies
	 * @param iterable<OpenTrackingStrategyInterface>  $openStrategies
	 */
	public function __construct(
		#[AutowireIterator('iikiti.communications.click_tracking_strategy')]
		iterable $clickStrategies = [],
		#[AutowireIterator('iikiti.communications.open_tracking_strategy')]
		iterable $openStrategies = [],
	) {
		foreach ($clickStrategies as $s) {
			$this->clickStrategies[$s->getKey()] = $s;
		}
		foreach ($openStrategies as $s) {
			$this->openStrategies[$s->getKey()] = $s;
		}
	}

	public function getClickStrategy(string $key): ClickTrackingStrategyInterface
	{
		return $this->clickStrategies[$key] ?? new NoneTrackingStrategy();
	}

	public function getOpenStrategy(string $key): OpenTrackingStrategyInterface
	{
		return $this->openStrategies[$key] ?? new NoneTrackingStrategy();
	}
}
