<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Service;

use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Registry\ApplicationRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ApplicationRepository;
use iikiti\CMS\Secrets\SecretsApi;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Resolves {@see SemanticSearchConfig} from the current Application plugin
 * configuration and {@see SecretsApi}, falling back to `SEMANTIC_SEARCH_*`
 * environment variables.
 */
final readonly class SemanticSearchConfigResolver
{
	public function __construct(
		private ?ApplicationRegistry $applicationRegistry = null,
		private ?ApplicationRepository $applicationRepository = null,
		private ?SecretsApi $secretsApi = null,
		#[Autowire('%semantic_search_provider%')]
		private string $envProvider = SemanticSearchConfig::PROVIDER_OPENAI,
		#[Autowire('%semantic_search_endpoint%')]
		private string $envEndpoint = '',
		#[Autowire('%semantic_search_model%')]
		private string $envModel = '',
		#[Autowire('%semantic_search_dimensions%')]
		private int $envDimensions = 0,
		#[Autowire('%semantic_search_api_key%')]
		private string $envApiKey = '',
		#[Autowire('%semantic_search_timeout_ms%')]
		private int $envTimeoutMs = 2500,
	) {
	}

	public function resolve(): SemanticSearchConfig
	{
		return $this->resolveForApplication($this->resolveApplication());
	}

	public function resolveForApplication(?Application $application): SemanticSearchConfig
	{
		return SemanticSearchConfig::fromApplicationAndEnv(
			application: $application,
			secretsApi: $this->secretsApi,
			envDefaults: [
				'provider' => $this->envProvider,
				'endpoint' => $this->envEndpoint,
				'model' => $this->envModel,
				'dimensions' => $this->envDimensions,
				'apiKey' => $this->envApiKey,
				'queryTimeoutMs' => $this->envTimeoutMs,
			],
		);
	}

	public function resolveApplication(): ?Application
	{
		try {
			if (null !== $this->applicationRegistry && SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() && $this->applicationRegistry->hasCurrentApplication()) {
				return $this->applicationRegistry->getCurrent();
			}
			if (null !== $this->applicationRepository) {
				$application = $this->applicationRepository->findOneBy([], ['id' => 'ASC']);
				if ($application instanceof Application) {
					return $application;
				}
			}
		} catch (\Throwable) {
			// Fall back to environment defaults if database context is unavailable.
		}

		return null;
	}
}
