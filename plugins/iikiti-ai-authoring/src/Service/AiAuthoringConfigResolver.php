<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Registry\ApplicationRegistry;
use iikiti\CMS\Repository\Object\ApplicationRepository;
use iikiti\CMS\Secrets\SecretsApi;

/**
 * Resolves and persists {@see AiAuthoringConfig} on the active Application
 * with encrypted API key storage via {@see SecretsApi}.
 */
final readonly class AiAuthoringConfigResolver
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private ?ApplicationRegistry $applicationRegistry = null,
		private ?ApplicationRepository $applicationRepository = null,
		private ?SecretsApi $secretsApi = null,
	) {
	}

	public function resolve(): AiAuthoringConfig
	{
		return $this->resolveForApplication($this->resolveApplication());
	}

	public function resolveForApplication(?Application $application): AiAuthoringConfig
	{
		$stored = [];
		if ($application instanceof Application) {
			$raw = $application->getProperties()->get(AiAuthoringConfig::CONFIG_PROPERTY)?->getValue();
			if (is_array($raw)) {
				$stored = $raw;
			}
		}

		$provider = is_string($stored['provider'] ?? null) && '' !== trim($stored['provider']) ?
			strtolower(trim($stored['provider'])) :
			AiAuthoringConfig::PROVIDER_OPENAI;
		if (!in_array($provider, AiAuthoringConfig::ALLOWED_PROVIDERS, true)) {
			$provider = AiAuthoringConfig::PROVIDER_OPENAI;
		}

		$apiKey = '';
		$apiKeySource = 'none';
		if ($application instanceof Application && null !== $this->secretsApi) {
			$secretValue = $this->secretsApi->get($application, AiAuthoringConfig::API_KEY_SECRET_PROPERTY);
			if (is_string($secretValue) && '' !== trim($secretValue)) {
				$apiKey = trim($secretValue);
				$apiKeySource = 'secret';
			}
		}

		if ('' === $apiKey && isset(AiAuthoringConfig::ENV_API_KEYS[$provider])) {
			$envName = AiAuthoringConfig::ENV_API_KEYS[$provider];
			$envVal = $_ENV[$envName] ?? $_SERVER[$envName] ?? getenv($envName);
			if (is_string($envVal) && '' !== trim($envVal)) {
				$apiKey = trim($envVal);
				$apiKeySource = 'env';
			}
		}

		return new AiAuthoringConfig(
			enabled: (bool) ($stored['enabled'] ?? false),
			provider: $provider,
			endpoint: is_string($stored['endpoint'] ?? null) ? $stored['endpoint'] : '',
			model: is_string($stored['model'] ?? null) ? $stored['model'] : '',
			apiKey: $apiKey,
			apiKeySource: $apiKeySource,
			timeoutSeconds: is_numeric($stored['timeoutSeconds'] ?? null) ? (int) $stored['timeoutSeconds'] : 45,
			maxBlocksPerGeneration: is_numeric($stored['maxBlocksPerGeneration'] ?? null) ? (int) $stored['maxBlocksPerGeneration'] : 60,
			maxTreeDepth: is_numeric($stored['maxTreeDepth'] ?? null) ? (int) $stored['maxTreeDepth'] : 8,
			maxRepairAttempts: is_numeric($stored['maxRepairAttempts'] ?? null) ? (int) $stored['maxRepairAttempts'] : 1,
			rateLimitPerMinute: is_numeric($stored['rateLimitPerMinute'] ?? null) ? (int) $stored['rateLimitPerMinute'] : 10,
			includeSyncedComponents: array_key_exists('includeSyncedComponents', $stored) ? (bool) $stored['includeSyncedComponents'] : true,
			customInstructions: is_string($stored['customInstructions'] ?? null) ? $stored['customInstructions'] : '',
		);
	}

	/**
	 * @param array<string,mixed> $payload
	 */
	public function save(array $payload): AiAuthoringConfig
	{
		$application = $this->resolveApplication();
		if (!$application instanceof Application) {
			throw new \RuntimeException('No active Application found to store AI authoring configuration.');
		}

		$current = $this->resolveForApplication($application);

		$enabled = array_key_exists('enabled', $payload) ? (bool) $payload['enabled'] : $current->enabled;
		$provider = is_string($payload['provider'] ?? null) ? $payload['provider'] : $current->provider;
		$endpoint = array_key_exists('endpoint', $payload) && is_string($payload['endpoint']) ? $payload['endpoint'] : $current->endpoint;
		$model = array_key_exists('model', $payload) && is_string($payload['model']) ? $payload['model'] : $current->model;
		$timeoutSeconds = is_numeric($payload['timeoutSeconds'] ?? null) ? (int) $payload['timeoutSeconds'] : $current->timeoutSeconds;
		$maxBlocks = is_numeric($payload['maxBlocksPerGeneration'] ?? null) ? (int) $payload['maxBlocksPerGeneration'] : $current->maxBlocksPerGeneration;
		$maxDepth = is_numeric($payload['maxTreeDepth'] ?? null) ? (int) $payload['maxTreeDepth'] : $current->maxTreeDepth;
		$maxRepair = is_numeric($payload['maxRepairAttempts'] ?? null) ? (int) $payload['maxRepairAttempts'] : $current->maxRepairAttempts;
		$rateLimit = is_numeric($payload['rateLimitPerMinute'] ?? null) ? (int) $payload['rateLimitPerMinute'] : $current->rateLimitPerMinute;
		$includeSynced = array_key_exists('includeSyncedComponents', $payload) ? (bool) $payload['includeSyncedComponents'] : $current->includeSyncedComponents;
		$customInstructions = array_key_exists('customInstructions', $payload) && is_string($payload['customInstructions']) ?
			$payload['customInstructions'] :
			$current->customInstructions;

		$clearApiKey = (bool) ($payload['clearApiKey'] ?? false);
		$incomingKey = is_string($payload['apiKey'] ?? null) ? trim($payload['apiKey']) : '';

		// Prevent API key exfiltration when changing provider or endpoint origin without re-entering or clearing the key.
		$candidatePreview = new AiAuthoringConfig(
			enabled: $enabled,
			provider: $provider,
			endpoint: $endpoint,
			model: $model,
			apiKey: '',
			apiKeySource: 'none',
			timeoutSeconds: $timeoutSeconds,
			maxBlocksPerGeneration: $maxBlocks,
			maxTreeDepth: $maxDepth,
			maxRepairAttempts: $maxRepair,
			rateLimitPerMinute: $rateLimit,
			includeSyncedComponents: $includeSynced,
			customInstructions: $customInstructions,
		);
		$providerChanged = $candidatePreview->provider !== $current->provider;
		$endpointOriginChanged = $this->extractOrigin($candidatePreview->resolvedEndpoint()) !== $this->extractOrigin($current->resolvedEndpoint());
		if (($providerChanged || $endpointOriginChanged) && '' !== $current->apiKey && '' === $incomingKey && !$clearApiKey) {
			throw new \InvalidArgumentException('Changing provider or endpoint origin requires providing a new API key or setting clearApiKey to true.');
		}

		// Validate all settings before mutating persisted state.
		$validated = new AiAuthoringConfig(
			enabled: $enabled,
			provider: $provider,
			endpoint: $endpoint,
			model: $model,
			apiKey: $clearApiKey ? '' : ('' !== $incomingKey ? $incomingKey : $current->apiKey),
			apiKeySource: $clearApiKey ? 'none' : ('' !== $incomingKey ? 'secret' : $current->apiKeySource),
			timeoutSeconds: $timeoutSeconds,
			maxBlocksPerGeneration: $maxBlocks,
			maxTreeDepth: $maxDepth,
			maxRepairAttempts: $maxRepair,
			rateLimitPerMinute: $rateLimit,
			includeSyncedComponents: $includeSynced,
			customInstructions: $customInstructions,
		);

		$application->setProperty(AiAuthoringConfig::CONFIG_PROPERTY, [
			'enabled' => $validated->enabled,
			'provider' => $validated->provider,
			'endpoint' => $validated->endpoint,
			'model' => $validated->model,
			'timeoutSeconds' => $validated->timeoutSeconds,
			'maxBlocksPerGeneration' => $validated->maxBlocksPerGeneration,
			'maxTreeDepth' => $validated->maxTreeDepth,
			'maxRepairAttempts' => $validated->maxRepairAttempts,
			'rateLimitPerMinute' => $validated->rateLimitPerMinute,
			'includeSyncedComponents' => $validated->includeSyncedComponents,
			'customInstructions' => $validated->customInstructions,
		]);

		if (null !== $this->secretsApi) {
			if ($clearApiKey) {
				$this->secretsApi->delete($application, AiAuthoringConfig::API_KEY_SECRET_PROPERTY);
			} elseif ('' !== $incomingKey) {
				$this->secretsApi->set($application, AiAuthoringConfig::API_KEY_SECRET_PROPERTY, $incomingKey);
			}
		}

		$this->entityManager->persist($application);
		$this->entityManager->flush();

		return $this->resolveForApplication($application);
	}

	public function resolveApplication(): ?Application
	{
		if (null !== $this->applicationRegistry && $this->applicationRegistry->hasCurrentApplication()) {
			return $this->applicationRegistry->getCurrent();
		}

		if (null !== $this->applicationRepository) {
			$all = $this->applicationRepository->findBy([], ['id' => 'ASC'], 1);
			if (isset($all[0])) {
				return $all[0];
			}
		}

		return null;
	}

	private function extractOrigin(string $url): string
	{
		$parts = parse_url($url);
		if (!is_array($parts)) {
			return '';
		}
		$scheme = strtolower($parts['scheme'] ?? '');
		$host = strtolower($parts['host'] ?? '');
		$port = isset($parts['port']) ? ':'.$parts['port'] : '';

		return $scheme.'://'.$host.$port;
	}
}
