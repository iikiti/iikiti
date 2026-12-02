<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Service;

use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Registry\ApplicationRegistry;
use iikiti\CMS\Repository\Object\ApplicationRepository;
use iikiti\CMS\Secrets\SecretsApi;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Resolves {@see DamEnrichmentConfig} from the current Application configuration
 * and {@see SecretsApi}, falling back to `DAM_ENRICHMENT_*` environment variables.
 */
final readonly class DamEnrichmentConfigResolver
{
	public function __construct(
		private ?ApplicationRegistry $applicationRegistry = null,
		private ?ApplicationRepository $applicationRepository = null,
		private ?SecretsApi $secretsApi = null,
		#[Autowire('%dam_enrichment_provider%')]
		private string $envProvider = DamEnrichmentConfig::PROVIDER_OPENAI,
		#[Autowire('%dam_enrichment_endpoint%')]
		private string $envEndpoint = '',
		#[Autowire('%dam_enrichment_model%')]
		private string $envModel = '',
		#[Autowire('%dam_enrichment_api_key%')]
		private string $envApiKey = '',
		#[Autowire('%dam_enrichment_timeout_seconds%')]
		private int $envTimeoutSeconds = 30,
	) {
	}

	public function resolve(): DamEnrichmentConfig
	{
		return $this->resolveForApplication($this->resolveApplication());
	}

	public function resolveForApplication(?Application $application): DamEnrichmentConfig
	{
		return DamEnrichmentConfig::fromApplicationAndEnv(
			application: $application,
			secretsApi: $this->secretsApi,
			envDefaults: [
				'provider' => $this->envProvider,
				'endpoint' => $this->envEndpoint,
				'model' => $this->envModel,
				'apiKey' => $this->envApiKey,
				'timeoutSeconds' => $this->envTimeoutSeconds,
			],
		);
	}

	public function resolveApplication(): ?Application
	{
		try {
			if (true === $this->applicationRegistry?->hasCurrentApplication()) {
				return $this->applicationRegistry->getCurrent();
			}
		} catch (\Throwable) {
			// CLI or background contexts may have no active SiteRegistry context.
		}

		$all = $this->applicationRepository?->findBy([], ['id' => 'ASC'], 1) ?? [];

		return $all[0] ?? null;
	}
}
