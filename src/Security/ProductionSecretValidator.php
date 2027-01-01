<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use iikiti\CMS\ControlPlane\Storage\SiteRuntimeStorageGuard;
use iikiti\CMS\Runtime\RuntimeModeContext;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Fails closed in production when internal worker trigger tokens are empty or
 * reuse APP_SECRET instead of independent random secrets, or when Control Plane
 * / Site Runtime required configuration is missing.
 */
final readonly class ProductionSecretValidator implements EventSubscriberInterface
{
	private const int MIN_TRIGGER_TOKEN_LENGTH = 32;
	private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

	/** @var list<string> */
	private const array WEAK_PLACEHOLDERS = [
		'secret', 'changeme', 'change-me', 'password', 'default', 'test', 'dev',
		'12345678901234567890123456789012', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
	];

	/**
	 * @param array<string, mixed> $controlPlaneSigningKeyring
	 * @param array<string, mixed> $secretsKeyring
	 */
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
		private ?RuntimeModeContext $runtimeMode = null,
		#[Autowire('%control_plane_signing_keyring%')]
		private array $controlPlaneSigningKeyring = [],
		#[Autowire('%control_plane_signing_active_key_id%')]
		private string $controlPlaneSigningActiveKeyId = '',
		#[Autowire('%secrets_keyring%')]
		private array $secretsKeyring = [],
		#[Autowire('%secrets_active_key_id%')]
		private string $secretsActiveKeyId = '',
		private ?SiteRuntimeStorageGuard $storageGuard = null,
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

		$this->validateRuntimeMode();
	}

	private function validateRuntimeMode(): void
	{
		if (null === $this->runtimeMode) {
			return;
		}

		if ($this->runtimeMode->isControlPlane()) {
			$activeKeyId = trim($this->controlPlaneSigningActiveKeyId);
			$activeKey = '' !== $activeKeyId ? ($this->controlPlaneSigningKeyring[$activeKeyId] ?? null) : null;
			$decodedKey = is_string($activeKey) ? base64_decode(trim($activeKey), true) : false;
			if (
				[] === $this->controlPlaneSigningKeyring ||
				false === $decodedKey ||
				SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen($decodedKey)
			) {
				throw new \RuntimeException('Production security configuration error: CONTROL_PLANE_SIGNING_KEYRING must contain a valid base64-encoded 64-byte Ed25519 secret key for CONTROL_PLANE_SIGNING_ACTIVE_KEY_ID when APPLICATION_ROLE=control_plane.');
			}
			sodium_memzero($decodedKey);
			if ([] === $this->runtimeMode->getAllowedRuntimeHosts()) {
				throw new \RuntimeException('Production security configuration error: CONTROL_PLANE_ALLOWED_RUNTIME_HOSTS must be configured when APPLICATION_ROLE=control_plane.');
			}
		}

		if ($this->runtimeMode->isSiteRuntime()) {
			$boundSiteUuid = $this->runtimeMode->getBoundSiteUuid();
			if (null === $boundSiteUuid || 1 !== preg_match(self::UUID_PATTERN, $boundSiteUuid)) {
				throw new \RuntimeException('Production security configuration error: CONTROL_PLANE_SITE_UUID must be a valid UUID when APPLICATION_ROLE=site_runtime.');
			}
			$secretsActiveId = trim($this->secretsActiveKeyId);
			if ([] === $this->secretsKeyring || '' === $secretsActiveId || !isset($this->secretsKeyring[$secretsActiveId])) {
				throw new \RuntimeException('Production security configuration error: SECRETS_KEYRING and SECRETS_ACTIVE_KEY_ID must be configured when APPLICATION_ROLE=site_runtime.');
			}
			if (null !== $this->storageGuard) {
				$storageCheck = $this->storageGuard->check();
				foreach ($storageCheck['warnings'] as $warning) {
					if (str_contains($warning, 'public/')) {
						throw new \RuntimeException('Production security configuration error: '.$warning);
					}
				}
			}
		}
	}
}
