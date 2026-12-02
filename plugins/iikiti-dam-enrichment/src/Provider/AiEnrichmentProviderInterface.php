<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Provider;

use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfig;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.dam_enrichment.provider')]
interface AiEnrichmentProviderInterface
{
	public function supportsProvider(string $provider): bool;

	public function enrich(EnrichmentInput $input, DamEnrichmentConfig $config): EnrichmentOutput;

	public function extractOcrText(string $imageBytes, string $mimeType, DamEnrichmentConfig $config): ?string;

	public function testConnection(DamEnrichmentConfig $config): void;
}
