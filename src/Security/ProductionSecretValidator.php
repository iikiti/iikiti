<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Fails closed in production when internal worker trigger tokens are empty or
 * reuse APP_SECRET instead of independent random secrets.
 */
final readonly class ProductionSecretValidator implements EventSubscriberInterface
{
	public function __construct(
		#[Autowire('%kernel.environment%')]
		private string $environment,
		#[Autowire('%env(string:APP_SECRET)%')]
		private string $appSecret,
		#[Autowire('%env(string:SCHEDULE_TRIGGER_TOKEN)%')]
		private string $scheduleTriggerToken,
		#[Autowire('%env(string:BATCH_PROCESS_TRIGGER_TOKEN)%')]
		private string $batchProcessTriggerToken,
		#[Autowire('%env(string:ASSET_PROCESS_TRIGGER_TOKEN)%')]
		private string $assetProcessTriggerToken,
		#[Autowire('%env(string:BACKGROUND_QUEUE_TRIGGER_TOKEN)%')]
		private string $backgroundQueueTriggerToken,
	) {
	}

	/** @return array<string, array{0: string, 1: int}> */
	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			KernelEvents::REQUEST => ['validate', 512],
			ConsoleEvents::COMMAND => ['validate', 512],
		];
	}

	public function validate(): void
	{
		if ('prod' !== strtolower($this->environment)) {
			return;
		}

		$tokens = [
			'SCHEDULE_TRIGGER_TOKEN' => $this->scheduleTriggerToken,
			'BATCH_PROCESS_TRIGGER_TOKEN' => $this->batchProcessTriggerToken,
			'ASSET_PROCESS_TRIGGER_TOKEN' => $this->assetProcessTriggerToken,
			'BACKGROUND_QUEUE_TRIGGER_TOKEN' => $this->backgroundQueueTriggerToken,
		];

		$invalid = [];
		foreach ($tokens as $name => $value) {
			$trimmed = trim($value);
			if ('' === $trimmed || ('' !== $this->appSecret && hash_equals($this->appSecret, $trimmed))) {
				$invalid[] = $name;
			}
		}

		if ([] !== $invalid) {
			throw new \RuntimeException(sprintf('Production security configuration error: %s must be set to non-empty secrets independent of APP_SECRET.', implode(', ', $invalid)));
		}
	}
}
