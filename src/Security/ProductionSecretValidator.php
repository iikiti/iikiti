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
	private const int MIN_TRIGGER_TOKEN_LENGTH = 32;

	/** @var list<string> */
	private const array WEAK_PLACEHOLDERS = [
		'secret', 'changeme', 'change-me', 'password', 'default', 'test', 'dev',
		'12345678901234567890123456789012', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
	];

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
		#[Autowire('%env(default::string:CORS_ALLOW_ORIGIN)%')]
		private ?string $corsAllowOrigin = null,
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
			if (
				'' === $trimmed ||
				strlen($trimmed) < self::MIN_TRIGGER_TOKEN_LENGTH ||
				in_array(strtolower($trimmed), self::WEAK_PLACEHOLDERS, true) ||
				('' !== $this->appSecret && hash_equals($this->appSecret, $trimmed))
			) {
				$invalid[] = $name;
			}
		}

		if ([] !== $invalid) {
			throw new \RuntimeException(sprintf('Production security configuration error: %s must be independent high-entropy secrets (at least %d characters) distinct from APP_SECRET.', implode(', ', $invalid), self::MIN_TRIGGER_TOKEN_LENGTH));
		}

		if (null !== $this->corsAllowOrigin) {
			$cors = trim($this->corsAllowOrigin);
			if (
				'' === $cors ||
				'^.*$' === $cors ||
				'.*' === $cors ||
				!str_starts_with($cors, '^') ||
				!str_ends_with($cors, '$')
			) {
				throw new \RuntimeException('Production security configuration error: CORS_ALLOW_ORIGIN must be an anchored, non-wildcard origin regex.');
			}
		}
	}
}
