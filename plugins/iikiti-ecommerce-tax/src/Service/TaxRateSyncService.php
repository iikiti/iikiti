<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTax\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\EcommerceCore\Contract\TaxRateSourceInterface;
use iikiti\Extension\EcommerceCore\Contract\TaxSourceConfigDto;
use iikiti\Extension\EcommerceCore\Contract\TaxUpdateCheckResult;
use iikiti\Extension\EcommerceTax\Entity\TaxJurisdictionRate;
use iikiti\Extension\EcommerceTax\Entity\TaxSourceConfig;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Coordinates update checks, in-memory dataset validation, atomic single-TX swaps,
 * and DatabaseCacheManager generation invalidation for tax rate sources.
 */
final class TaxRateSyncService
{
	/** @var array<string, TaxRateSourceInterface> */
	private array $sources = [];

	/**
	 * @param iterable<TaxRateSourceInterface> $sources
	 */
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseCacheManager $cacheManager,
		private readonly AuditRecorder $auditRecorder,
		#[AutowireIterator('iikiti.ecommerce.tax_rate_source')]
		iterable $sources,
	) {
		foreach ($sources as $source) {
			$this->sources[$source->getCode()] = $source;
		}
	}

	/**
	 * @return list<array{code: string, label: string}>
	 */
	public function listRegisteredSources(): array
	{
		$out = [];
		foreach ($this->sources as $source) {
			$out[] = ['code' => $source->getCode(), 'label' => $source->getLabel()];
		}

		return $out;
	}

	public function checkForUpdates(TaxSourceConfig $config, ?string $apiKey = null): TaxUpdateCheckResult
	{
		$source = $this->sources[$config->getSourceCode()] ?? null;
		if (null === $source) {
			throw new \InvalidArgumentException(sprintf('Unknown tax rate source "%s".', $config->getSourceCode()));
		}

		$dto = new TaxSourceConfigDto(
			siteId: $config->getSiteId(),
			sourceCode: $config->getSourceCode(),
			endpointUrl: $config->getEndpointUrl(),
			etag: $config->getEtag(),
			lastModifiedHeader: $config->getLastModifiedHeader(),
			datasetVersion: $config->getDatasetVersion(),
			apiKey: $apiKey,
		);

		$result = $source->checkForUpdates($dto);
		$config->setLastCheckedAt(new \DateTimeImmutable());
		$config->setLastStatus($result->hasUpdate ? 'update_available' : 'up_to_date');
		$config->setLastError(null);
		$this->entityManager->flush();

		return $result;
	}

	public function syncSource(TaxSourceConfig $config, ?string $apiKey = null, string $actorType = 'system'): int
	{
		$source = $this->sources[$config->getSourceCode()] ?? null;
		if (null === $source) {
			throw new \InvalidArgumentException(sprintf('Unknown tax rate source "%s".', $config->getSourceCode()));
		}

		$dto = new TaxSourceConfigDto(
			siteId: $config->getSiteId(),
			sourceCode: $config->getSourceCode(),
			endpointUrl: $config->getEndpointUrl(),
			etag: $config->getEtag(),
			lastModifiedHeader: $config->getLastModifiedHeader(),
			datasetVersion: $config->getDatasetVersion(),
			apiKey: $apiKey,
		);

		// Download and validate entire dataset in memory before opening DB transaction.
		$dataset = $source->downloadRates($dto);

		$count = $this->entityManager->wrapInTransaction(function () use ($config, $dataset): int {
			$this->entityManager->getConnection()->executeStatement(
				'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
				['lockKey' => sprintf('ecom_tax_sync:%d:%s', $config->getSiteId(), $config->getSourceCode())],
			);

			$this->entityManager->createQueryBuilder()->
				delete(TaxJurisdictionRate::class, 'r')->
				where('r.siteId = :siteId AND r.sourceCode = :sourceCode')->
				setParameter('siteId', $config->getSiteId())->
				setParameter('sourceCode', $config->getSourceCode())->
				getQuery()->
				execute();

			foreach ($dataset->records as $record) {
				$this->entityManager->persist(new TaxJurisdictionRate(
					siteId: $config->getSiteId(),
					sourceCode: $config->getSourceCode(),
					taxClassCode: $record->taxClassCode,
					level: $record->level,
					countryCode: $record->countryCode,
					regionCode: $record->regionCode,
					postalPrefix: $record->postalPrefix,
					ratePpm: $record->ratePpm,
					isCompound: $record->isCompound,
					priority: $record->priority,
					label: $record->label,
					effectiveFrom: $record->effectiveFrom,
					effectiveTo: $record->effectiveTo,
				));
			}

			$now = new \DateTimeImmutable();
			$config->setDatasetVersion($dataset->version);
			$config->setEtag($dataset->etag);
			$config->setLastModifiedHeader($dataset->lastModifiedHeader);
			$config->setLastSyncedAt($now);
			$config->setLastCheckedAt($now);
			$config->setLastStatus('synced');
			$config->setLastError(null);
			$this->entityManager->flush();

			return count($dataset->records);
		});

		$this->cacheManager->bumpGeneration(sprintf('ecom_tax:%d', $config->getSiteId()));
		$this->auditRecorder->record(
			summary: sprintf('Synced %d tax rates from source "%s" (version %s)', $count, $config->getSourceCode(), $dataset->version),
			action: 'tax_rate_synced',
			objectType: 'ecommerce_tax_source_configs',
			objectId: $config->getId(),
			siteId: $config->getSiteId(),
			actorType: $actorType,
		);

		return $count;
	}
}
