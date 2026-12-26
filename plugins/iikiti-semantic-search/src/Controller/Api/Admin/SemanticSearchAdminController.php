<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\ApplicationRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ApplicationRepository;
use iikiti\CMS\Search\Repository\SearchIndexRepository;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchSqlHelper;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\SemanticSearch\Embedding\EmbeddingProviderRegistry;
use iikiti\Extension\SemanticSearch\Embedding\EmbeddingPurpose;
use iikiti\Extension\SemanticSearch\Message\BackfillSearchEmbeddings;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfigResolver;
use iikiti\Extension\SemanticSearch\Service\VectorSchemaManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin API controller for configuring, testing, and backfilling the
 * `iikiti-semantic-search` plugin.
 */
#[AsController]
final class SemanticSearchAdminController extends AbstractController
{
	private const MAX_BODY_BYTES = 16384;

	/** @var list<string> */
	private const ALLOWED_FIELDS = [
		'provider',
		'endpoint',
		'model',
		'dimensions',
		'apiKey',
		'clearApiKey',
		'rrfK',
		'lexicalWeight',
		'semanticWeight',
		'minSimilarity',
		'candidateMultiplier',
		'chunkMaxChars',
		'chunkOverlapChars',
		'maxChunksPerObject',
		'queryTimeoutMs',
		'hybridIndexSlugs',
		'visionCaptioningEnabled',
		'visionModel',
		'captionPrivateAssets',
		'embedPrivateAssets',
		'relatedContentTypes',
	];

	public function __construct(
		private readonly ApplicationRegistry $applicationRegistry,
		private readonly ApplicationRepository $applicationRepository,
		private readonly EntityManagerInterface $entityManager,
		private readonly SecretsApi $secretsApi,
		private readonly SemanticSearchConfigResolver $configResolver,
		private readonly VectorSchemaManager $schemaManager,
		private readonly EmbeddingProviderRegistry $providerRegistry,
		private readonly SearchIndexRepository $indexRepository,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly PluginActivationChecker $activationChecker,
		private readonly ?MessageBusInterface $messageBus = null,
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
	}

	#[Route('/api/admin/plugins/iikiti-semantic-search/config', name: 'api_admin_plugin_semantic_search_config_get', methods: ['GET'])]
	public function getConfig(): JsonResponse
	{
		$this->requireGlobalAdmin();
		$application = $this->resolveApplication();
		if (!$this->activationChecker->isActiveForApplication(SemanticSearchConfig::PLUGIN_SLUG, $application)) {
			throw $this->createNotFoundException();
		}

		$config = $this->configResolver->resolveForApplication($application);

		return $this->privateJson($this->buildStateResponse($config));
	}

	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	#[Route('/api/admin/plugins/iikiti-semantic-search/config', name: 'api_admin_plugin_semantic_search_config_put', methods: ['PUT'])]
	public function updateConfig(Request $request): JsonResponse
	{
		$this->requireGlobalAdmin();
		$application = $this->resolveApplication();
		if (!$this->activationChecker->isActiveForApplication(SemanticSearchConfig::PLUGIN_SLUG, $application)) {
			throw $this->createNotFoundException();
		}

		$existing = $this->configResolver->resolveForApplication($application);

		try {
			$payload = $this->decodeJsonObject($request);
			$validated = $this->validateConfigPayload($payload, $existing);
		} catch (\InvalidArgumentException $exception) {
			return $this->privateJson(['error' => $exception->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
		}

		$targetProvider = $validated['settings']['provider'];
		$targetEndpoint = '' !== $validated['settings']['endpoint'] ?
			$validated['settings']['endpoint'] :
			SemanticSearchConfig::DEFAULT_ENDPOINTS[$targetProvider];
		$endpointOrProviderChanged = $targetProvider !== $existing->provider || $targetEndpoint !== $existing->resolvedEndpoint();
		if ('secret' === $existing->apiKeySource &&
			$endpointOrProviderChanged &&
			null === $validated['apiKey'] &&
			!$validated['clearApiKey']
		) {
			return $this->privateJson([
				'error' => 'Changing the provider or endpoint while an encrypted API key is stored requires re-entering the API key or clearing it (clearApiKey: true).',
			], JsonResponse::HTTP_BAD_REQUEST);
		}
		if ('env' === $existing->apiKeySource &&
			$endpointOrProviderChanged &&
			null === $validated['apiKey'] &&
			SemanticSearchConfig::PROVIDER_OLLAMA !== $targetProvider
		) {
			return $this->privateJson([
				'error' => 'Changing the provider or endpoint while an environment API key is active requires entering a new API key (or switching to a keyless provider such as Ollama).',
			], JsonResponse::HTTP_BAD_REQUEST);
		}

		$configuration = $application->getConfiguration();
		$configuration->setPluginConfiguration(SemanticSearchConfig::PLUGIN_SLUG, $validated['settings']);
		$application->setConfiguration($configuration);

		if ($validated['clearApiKey']) {
			$this->secretsApi->delete($application, SemanticSearchConfig::API_KEY_SECRET_PROPERTY);
		} elseif (null !== $validated['apiKey']) {
			$this->secretsApi->set($application, SemanticSearchConfig::API_KEY_SECRET_PROPERTY, $validated['apiKey']);
		}

		$this->entityManager->persist($application);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Updated Semantic Search (%s / %s) configuration for Application #%s', $validated['settings']['provider'], $validated['settings']['model'], (string) ($application->getId() ?? '0')),
			action: 'updated_configuration',
			objectType: 'Application',
			objectId: $application->getId(),
			details: [
				'plugin' => SemanticSearchConfig::PLUGIN_SLUG,
				'provider' => $validated['settings']['provider'],
				'model' => $validated['settings']['model'],
				'dimensions' => $validated['settings']['dimensions'],
				'visionCaptioningEnabled' => $validated['settings']['visionCaptioningEnabled'],
				'embedPrivateAssets' => $validated['settings']['embedPrivateAssets'],
				'relatedContentTypes' => $validated['settings']['relatedContentTypes'],
				'apiKeyUpdated' => $validated['clearApiKey'] || null !== $validated['apiKey'],
			],
		);

		$this->syncRelatedContentPublicTypes($existing->relatedContentTypes, $validated['settings']['relatedContentTypes']);

		$updated = $this->configResolver->resolveForApplication($application);

		return $this->privateJson($this->buildStateResponse($updated));
	}

	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	#[Route('/api/admin/plugins/iikiti-semantic-search/test', name: 'api_admin_plugin_semantic_search_test', methods: ['POST'])]
	public function testConnection(): JsonResponse
	{
		$this->requireGlobalAdmin();
		$application = $this->resolveApplication();
		if (!$this->activationChecker->isActiveForApplication(SemanticSearchConfig::PLUGIN_SLUG, $application)) {
			throw $this->createNotFoundException();
		}

		$config = $this->configResolver->resolveForApplication($application);
		$pgvector = $this->schemaManager->probeCapability()->toArray();

		if (!$config->isConfigured()) {
			return $this->privateJson([
				'ok' => false,
				'pgvector' => $pgvector,
				'error' => 'Semantic search embedding provider is not fully configured.',
			], JsonResponse::HTTP_BAD_REQUEST);
		}

		try {
			SemanticSearchConfig::assertSafeEndpointUrl($config->resolvedEndpoint(), 'endpoint', resolveDns: true);
		} catch (\InvalidArgumentException $exception) {
			return $this->privateJson([
				'ok' => false,
				'pgvector' => $pgvector,
				'error' => $exception->getMessage(),
			], JsonResponse::HTTP_BAD_REQUEST);
		}

		$startedAt = hrtime(true);
		try {
			$provider = $this->providerRegistry->resolve($config->provider);
			$vectors = $provider->embedTexts(['semantic search health check'], $config, EmbeddingPurpose::Query);
			$latencyMs = round((hrtime(true) - $startedAt) / 1_000_000, 2);

			return $this->privateJson([
				'ok' => true,
				'provider' => $config->provider,
				'model' => $config->model,
				'dimensions' => count($vectors[0] ?? []),
				'latencyMs' => $latencyMs,
				'pgvector' => $pgvector,
			]);
		} catch (\Throwable $exception) {
			return $this->privateJson([
				'ok' => false,
				'provider' => $config->provider,
				'model' => $config->model,
				'pgvector' => $pgvector,
				'error' => $exception->getMessage(),
			], JsonResponse::HTTP_BAD_GATEWAY);
		}
	}

	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	#[Route('/api/admin/plugins/iikiti-semantic-search/backfill', name: 'api_admin_plugin_semantic_search_backfill', methods: ['POST'])]
	public function triggerBackfill(Request $request): JsonResponse
	{
		$this->requireGlobalAdmin();
		$application = $this->resolveApplication();
		if (!$this->activationChecker->isActiveForApplication(SemanticSearchConfig::PLUGIN_SLUG, $application)) {
			throw $this->createNotFoundException();
		}

		$config = $this->configResolver->resolveForApplication($application);
		if (!$config->isConfigured()) {
			return $this->privateJson(['ok' => false, 'error' => 'Embedding provider must be configured before backfilling.'], JsonResponse::HTTP_BAD_REQUEST);
		}
		if (!$config->isEndpointAllowed()) {
			return $this->privateJson(['ok' => false, 'error' => 'Embedding provider endpoint is blocked by private-network policy.'], JsonResponse::HTTP_BAD_REQUEST);
		}
		if (null === $this->messageBus) {
			return $this->privateJson(['ok' => false, 'error' => 'Async message bus is not available.'], JsonResponse::HTTP_SERVICE_UNAVAILABLE);
		}

		$indexSlug = null;
		$force = false;
		$pruneStale = false;
		$rawContent = trim($request->getContent());
		if ('' !== $rawContent) {
			try {
				$payload = $this->decodeJsonObject($request);
				foreach (array_keys($payload) as $field) {
					if (!in_array($field, ['indexSlug', 'force', 'pruneStale'], true)) {
						throw new \InvalidArgumentException(sprintf('Unknown field "%s".', $field));
					}
				}
				if (isset($payload['indexSlug'])) {
					$slug = strtolower(trim($this->stringField($payload['indexSlug'], 'indexSlug', 128)));
					if (1 !== preg_match('/^[a-z0-9_-]{1,128}$/', $slug)) {
						throw new \InvalidArgumentException('Field "indexSlug" must be a valid search index slug.');
					}
					$matchingIndex = $this->indexRepository->findBySlug($slug) ??
						$this->indexRepository->findOneBy(['slug' => $slug, 'isEnabled' => true]);
					if (null === $matchingIndex || !$matchingIndex->isEnabled()) {
						return $this->privateJson([
							'ok' => false,
							'error' => sprintf('Search index "%s" does not exist or is disabled.', $slug),
						], JsonResponse::HTTP_BAD_REQUEST);
					}
					$indexSlug = $matchingIndex->getSlug();
				}
				if (isset($payload['force'])) {
					if (!is_bool($payload['force'])) {
						throw new \InvalidArgumentException('Field "force" must be a boolean.');
					}
					$force = $payload['force'];
				}
				if (isset($payload['pruneStale'])) {
					if (!is_bool($payload['pruneStale'])) {
						throw new \InvalidArgumentException('Field "pruneStale" must be a boolean.');
					}
					$pruneStale = $payload['pruneStale'];
				}
			} catch (\InvalidArgumentException $exception) {
				return $this->privateJson(['ok' => false, 'error' => $exception->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
			}
		}

		$status = $this->schemaManager->ensureSchema($config);
		if (!$status->schemaReady) {
			return $this->privateJson([
				'ok' => false,
				'pgvector' => $status->toArray(),
				'error' => $status->message,
			], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
		}

		$prunedRows = 0;
		if ($pruneStale) {
			$prunedRows = $this->pruneStaleModels($config);
		}

		$targetSlugs = null !== $indexSlug ? [$indexSlug] : $this->resolveTargetIndexSlugs($config);
		$queued = [];
		foreach ($targetSlugs as $slug) {
			$this->messageBus->dispatch(new BackfillSearchEmbeddings($slug, 0, 25, $force));
			$queued[] = $slug;
		}

		$this->auditRecorder?->record(
			summary: sprintf('Triggered Semantic Search embedding backfill (%s) for Application #%s', [] !== $queued ? implode(', ', $queued) : 'none', (string) ($application->getId() ?? '0')),
			action: 'semantic_backfill_triggered',
			objectType: 'Application',
			objectId: $application->getId(),
			details: [
				'plugin' => SemanticSearchConfig::PLUGIN_SLUG,
				'queuedIndexes' => $queued,
				'force' => $force,
				'pruneStale' => $pruneStale,
				'prunedRows' => $prunedRows,
			],
		);

		return $this->privateJson([
			'ok' => true,
			'queuedIndexes' => $queued,
			'prunedRows' => $prunedRows,
			'pgvector' => $status->toArray(),
		]);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function buildStateResponse(SemanticSearchConfig $config): array
	{
		$indexes = [];
		$seen = [];
		foreach ($this->indexRepository->findBy(['isEnabled' => true]) as $index) {
			$slug = $index->getSlug();
			if (isset($seen[$slug])) {
				continue;
			}
			$seen[$slug] = true;
			$indexes[] = [
				'slug' => $slug,
				'name' => $index->getName(),
				'engine' => $index->getEngine(),
				'systemLocked' => $index->isSystemLocked(),
				'hybridEnabled' => 'postgresql_hybrid' === $index->getEngine() ||
					true === $index->getOption('hybrid_enabled', false) ||
					in_array(strtolower($slug), $config->hybridIndexSlugs, true),
				'coverage' => $this->schemaManager->getIndexCoverage($slug, $config),
			];
		}

		return [
			'plugin' => SemanticSearchConfig::PLUGIN_SLUG,
			'providers' => $this->providerRegistry->describe(),
			'pgvector' => $this->schemaManager->probeCapability()->toArray(),
			'indexes' => $indexes,
			'config' => $config->toSanitizedArray(),
		];
	}

	/**
	 * @return list<string>
	 */
	private function resolveTargetIndexSlugs(SemanticSearchConfig $config): array
	{
		$slugs = [];
		foreach ($this->indexRepository->findBy(['isEnabled' => true]) as $index) {
			$slug = $index->getSlug();
			if ('postgresql_hybrid' === $index->getEngine() ||
				true === $index->getOption('hybrid_enabled', false) ||
				in_array(strtolower($slug), $config->hybridIndexSlugs, true)
			) {
				$slugs[] = $slug;
			}
		}

		return array_values(array_unique($slugs));
	}

	private function pruneStaleModels(SemanticSearchConfig $config): int
	{
		$connection = $this->entityManager->getConnection();
		$table = $this->schemaManager->getTableName();
		if (!new PostgreSQLSearchSqlHelper()->tableExists($connection, $table)) {
			return 0;
		}

		return (int) $connection->executeStatement(
			sprintf('DELETE FROM %s WHERE provider <> :provider OR model <> :model OR dimensions <> :dimensions', $table),
			[
				'provider' => $config->provider,
				'model' => $config->model,
				'dimensions' => $config->dimensions,
			],
		);
	}

	private function requireGlobalAdmin(): void
	{
		$this->denyAccessUnlessGranted('ROLE_ADMIN');
		$user = $this->getUser();
		if (!$user instanceof User || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
			throw $this->createAccessDeniedException('Global administrator privileges are required to manage semantic search configuration.');
		}
	}

	private function resolveApplication(): Application
	{
		if (SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() && $this->applicationRegistry->hasCurrentApplication()) {
			return $this->applicationRegistry->getCurrent();
		}

		$application = $this->applicationRepository->findOneBy([], ['id' => 'ASC']);
		if ($application instanceof Application) {
			return $application;
		}

		throw new NotFoundHttpException('Application not found.');
	}

	/**
	 * @return array<string,mixed>
	 */
	private function decodeJsonObject(Request $request): array
	{
		$content = $request->getContent();
		if (strlen($content) > self::MAX_BODY_BYTES) {
			throw new \InvalidArgumentException(sprintf('Request body exceeds %d bytes.', self::MAX_BODY_BYTES));
		}

		try {
			$decoded = json_decode($content, true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException $exception) {
			throw new \InvalidArgumentException('Invalid JSON request body.', 0, $exception);
		}

		if (!is_array($decoded) || (array_is_list($decoded) && [] !== $decoded)) {
			throw new \InvalidArgumentException('Request body must be a JSON object.');
		}

		/** @var array<string,mixed> $result */
		$result = [];
		foreach ($decoded as $key => $value) {
			if (!is_string($key)) {
				throw new \InvalidArgumentException('Request body keys must be strings.');
			}
			$result[$key] = $value;
		}

		return $result;
	}

	/**
	 * @param array<string,mixed> $payload
	 *
	 * @return array{
	 *     settings: array<string,mixed>,
	 *     apiKey: ?string,
	 *     clearApiKey: bool,
	 * }
	 */
	private function validateConfigPayload(array $payload, SemanticSearchConfig $existing): array
	{
		foreach (array_keys($payload) as $field) {
			if (!in_array($field, self::ALLOWED_FIELDS, true)) {
				throw new \InvalidArgumentException(sprintf('Unknown configuration field "%s".', $field));
			}
		}

		$provider = $existing->provider;
		if (array_key_exists('provider', $payload)) {
			$provider = strtolower($this->stringField($payload['provider'], 'provider', 32));
			if (!in_array($provider, SemanticSearchConfig::ALLOWED_PROVIDERS, true)) {
				throw new \InvalidArgumentException('Field "provider" must be one of openai, ollama, or gemini.');
			}
		}

		$endpoint = array_key_exists('endpoint', $payload) ?
			$this->urlField($payload['endpoint'], 'endpoint') :
			$existing->endpoint;
		if ('' === $endpoint && SemanticSearchConfig::PROVIDER_OLLAMA === $provider) {
			SemanticSearchConfig::assertSafeEndpointUrl(SemanticSearchConfig::DEFAULT_ENDPOINTS[SemanticSearchConfig::PROVIDER_OLLAMA], 'endpoint', resolveDns: true);
		}

		$model = array_key_exists('model', $payload) ?
			$this->stringField($payload['model'], 'model', 128) :
			$existing->model;
		if ('' === $model) {
			$model = SemanticSearchConfig::DEFAULT_MODELS[$provider];
		}
		$model = SemanticSearchConfig::validateModelIdentifier($model, 'model');

		$dimensions = array_key_exists('dimensions', $payload) ?
			$this->intField($payload['dimensions'], 'dimensions', 64, 4000) :
			$existing->dimensions;
		$rrfK = array_key_exists('rrfK', $payload) ?
			$this->intField($payload['rrfK'], 'rrfK', 1, 200) :
			$existing->rrfK;
		$lexicalWeight = array_key_exists('lexicalWeight', $payload) ?
			$this->floatField($payload['lexicalWeight'], 'lexicalWeight', 0.0, 10.0) :
			$existing->lexicalWeight;
		$semanticWeight = array_key_exists('semanticWeight', $payload) ?
			$this->floatField($payload['semanticWeight'], 'semanticWeight', 0.0, 10.0) :
			$existing->semanticWeight;
		$minSimilarity = array_key_exists('minSimilarity', $payload) ?
			$this->floatField($payload['minSimilarity'], 'minSimilarity', 0.0, 1.0) :
			$existing->minSimilarity;
		$candidateMultiplier = array_key_exists('candidateMultiplier', $payload) ?
			$this->intField($payload['candidateMultiplier'], 'candidateMultiplier', 2, 10) :
			$existing->candidateMultiplier;
		$chunkMaxChars = array_key_exists('chunkMaxChars', $payload) ?
			$this->intField($payload['chunkMaxChars'], 'chunkMaxChars', 300, 4000) :
			$existing->chunkMaxChars;
		$chunkOverlapChars = array_key_exists('chunkOverlapChars', $payload) ?
			$this->intField($payload['chunkOverlapChars'], 'chunkOverlapChars', 0, min(500, $chunkMaxChars - 1)) :
			min($existing->chunkOverlapChars, $chunkMaxChars - 1);
		$maxChunksPerObject = array_key_exists('maxChunksPerObject', $payload) ?
			$this->intField($payload['maxChunksPerObject'], 'maxChunksPerObject', 1, 64) :
			$existing->maxChunksPerObject;
		$queryTimeoutMs = array_key_exists('queryTimeoutMs', $payload) ?
			$this->intField($payload['queryTimeoutMs'], 'queryTimeoutMs', 500, 10000) :
			$existing->queryTimeoutMs;

		$hybridIndexSlugs = $existing->hybridIndexSlugs;
		if (array_key_exists('hybridIndexSlugs', $payload)) {
			if (!is_array($payload['hybridIndexSlugs'])) {
				throw new \InvalidArgumentException('Field "hybridIndexSlugs" must be a list of search index slugs.');
			}
			$slugs = [];
			foreach ($payload['hybridIndexSlugs'] as $rawSlug) {
				$slug = strtolower($this->stringField($rawSlug, 'hybridIndexSlugs', 128));
				if ('' !== $slug) {
					if (1 !== preg_match('/^[a-z0-9_-]{1,128}$/', $slug)) {
						throw new \InvalidArgumentException(sprintf('Invalid index slug "%s".', $slug));
					}
					$slugs[] = $slug;
				}
			}
			$hybridIndexSlugs = array_values(array_unique($slugs));
		}

		$visionCaptioningEnabled = array_key_exists('visionCaptioningEnabled', $payload) ?
			$this->boolField($payload['visionCaptioningEnabled'], 'visionCaptioningEnabled') :
			$existing->visionCaptioningEnabled;
		$visionModel = array_key_exists('visionModel', $payload) ?
			$this->stringField($payload['visionModel'], 'visionModel', 128) :
			$existing->visionModel;
		if ('' !== $visionModel) {
			$visionModel = SemanticSearchConfig::validateModelIdentifier($visionModel, 'visionModel');
		}
		$captionPrivateAssets = array_key_exists('captionPrivateAssets', $payload) ?
			$this->boolField($payload['captionPrivateAssets'], 'captionPrivateAssets') :
			$existing->captionPrivateAssets;
		$embedPrivateAssets = array_key_exists('embedPrivateAssets', $payload) ?
			$this->boolField($payload['embedPrivateAssets'], 'embedPrivateAssets') :
			$existing->embedPrivateAssets;

		$relatedContentTypes = $existing->relatedContentTypes;
		if (array_key_exists('relatedContentTypes', $payload)) {
			if (!is_array($payload['relatedContentTypes']) || !array_is_list($payload['relatedContentTypes'])) {
				throw new \InvalidArgumentException('Field "relatedContentTypes" must be a list of strings.');
			}
			$relatedContentTypes = [];
			foreach ($payload['relatedContentTypes'] as $item) {
				$normalized = strtolower(trim($this->stringField($item, 'relatedContentTypes[]', 64)));
				if (!in_array($normalized, SemanticSearchConfig::ALLOWED_RELATED_CONTENT_TYPES, true)) {
					throw new \InvalidArgumentException(sprintf('Unsupported relatedContentTypes value "%s".', $normalized));
				}
				$relatedContentTypes[] = $normalized;
			}
			$relatedContentTypes = array_values(array_unique($relatedContentTypes));
		}

		$clearApiKey = array_key_exists('clearApiKey', $payload) ?
			$this->boolField($payload['clearApiKey'], 'clearApiKey') :
			false;

		$apiKey = null;
		if (array_key_exists('apiKey', $payload) && null !== $payload['apiKey']) {
			$candidate = $this->stringField($payload['apiKey'], 'apiKey', 512);
			if ('' !== $candidate) {
				$apiKey = $candidate;
			}
		}

		return [
			'settings' => [
				'provider' => $provider,
				'endpoint' => $endpoint,
				'model' => $model,
				'dimensions' => $dimensions,
				'rrfK' => $rrfK,
				'lexicalWeight' => $lexicalWeight,
				'semanticWeight' => $semanticWeight,
				'minSimilarity' => $minSimilarity,
				'candidateMultiplier' => $candidateMultiplier,
				'chunkMaxChars' => $chunkMaxChars,
				'chunkOverlapChars' => $chunkOverlapChars,
				'maxChunksPerObject' => $maxChunksPerObject,
				'queryTimeoutMs' => $queryTimeoutMs,
				'hybridIndexSlugs' => $hybridIndexSlugs,
				'visionCaptioningEnabled' => $visionCaptioningEnabled,
				'visionModel' => $visionModel,
				'captionPrivateAssets' => $captionPrivateAssets,
				'embedPrivateAssets' => $embedPrivateAssets,
				'relatedContentTypes' => $relatedContentTypes,
			],
			'apiKey' => $apiKey,
			'clearApiKey' => $clearApiKey,
		];
	}

	private function stringField(mixed $value, string $field, int $maxLength): string
	{
		if (!is_string($value) || 1 === preg_match('/[\x00-\x1f\x7f]/', $value)) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must be a valid string.', $field));
		}
		$trimmed = trim($value);
		if (strlen($trimmed) > $maxLength) {
			throw new \InvalidArgumentException(sprintf('Field "%s" exceeds maximum length of %d characters.', $field, $maxLength));
		}

		return $trimmed;
	}

	private function urlField(mixed $value, string $field): string
	{
		$url = rtrim($this->stringField($value, $field, 512), '/');
		if ('' === $url) {
			return '';
		}

		return SemanticSearchConfig::assertSafeEndpointUrl($url, $field, resolveDns: true);
	}

	private function intField(mixed $value, string $field, int $min, int $max): int
	{
		if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must be an integer.', $field));
		}
		$int = (int) $value;
		if ($int < $min || $int > $max) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must be between %d and %d.', $field, $min, $max));
		}

		return $int;
	}

	private function floatField(mixed $value, string $field, float $min, float $max): float
	{
		if (!is_int($value) && !is_float($value) && !is_numeric($value)) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must be numeric.', $field));
		}
		$float = (float) $value;
		if (!is_finite($float) || $float < $min || $float > $max) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must be between %.2f and %.2f.', $field, $min, $max));
		}

		return $float;
	}

	/**
	 * Syncs opt-in `relatedContentTypes` into the `frontend` search index `public_types`
	 * option and queues a backfill when new types are added.
	 *
	 * @param list<string> $previous
	 * @param list<string> $next
	 */
	private function syncRelatedContentPublicTypes(array $previous, array $next): void
	{
		if ($previous === $next) {
			return;
		}

		$frontend = $this->indexRepository->findBySlug('frontend') ??
			$this->indexRepository->findOneBy(['slug' => 'frontend', 'isEnabled' => true]);
		if (null === $frontend) {
			return;
		}

		$options = $frontend->getOptions();
		$currentPublicTypes = is_array($options['public_types'] ?? null) ?
			array_values(array_filter($options['public_types'], 'is_string')) :
			\iikiti\CMS\Search\Service\SearchService::DEFAULT_PUBLIC_ALLOWED_TYPES;

		$baseTypes = array_values(array_diff($currentPublicTypes, SemanticSearchConfig::ALLOWED_RELATED_CONTENT_TYPES));
		$merged = array_values(array_unique(array_merge($baseTypes, $next)));
		$options['public_types'] = $merged;
		$frontend->setOptions($options);
		$this->entityManager->flush();

		$removed = array_values(array_diff($previous, $next));
		if ([] !== $removed) {
			try {
				$embTable = $this->schemaManager->getTableName();
				$this->entityManager->getConnection()->executeStatement(
					sprintf('DELETE FROM %s WHERE index_slug = :slug AND lower(object_type) IN (:types)', $embTable),
					['slug' => 'frontend', 'types' => $removed],
					['types' => \Doctrine\DBAL\ArrayParameterType::STRING],
				);
			} catch (\Throwable) {
				// Best-effort prune when search_embeddings table does not yet exist.
			}
		}

		$added = array_values(array_diff($next, $previous));
		if ([] !== $added && null !== $this->messageBus) {
			$this->messageBus->dispatch(new BackfillSearchEmbeddings('frontend'));
		}
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function privateJson(array $data, int $status = JsonResponse::HTTP_OK): JsonResponse
	{
		return new JsonResponse($data, $status, ['Cache-Control' => 'private, no-store']);
	}

	private function boolField(mixed $value, string $field): bool
	{
		if (!is_bool($value)) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must be a boolean.', $field));
		}

		return $value;
	}
}
