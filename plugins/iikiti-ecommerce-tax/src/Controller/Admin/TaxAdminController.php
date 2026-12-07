<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTax\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use iikiti\Extension\EcommerceTax\EcommerceTaxBundle;
use iikiti\Extension\EcommerceTax\Entity\TaxClass;
use iikiti\Extension\EcommerceTax\Entity\TaxJurisdictionRate;
use iikiti\Extension\EcommerceTax\Entity\TaxSourceConfig;
use iikiti\Extension\EcommerceTax\Service\TaxRateSyncService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceTaxBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce/tax')]
final class TaxAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly TaxRateSyncService $syncService,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	#[Route('/classes', name: 'api_admin_ecommerce_tax_classes_list', methods: ['GET'])]
	public function listClasses(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<TaxClass> $classes */
		$classes = $this->entityManager->getRepository(TaxClass::class)->findBy(['siteId' => $siteId]);

		return $this->json(array_map(static fn (TaxClass $c): array => [
			'id' => $c->getId(),
			'code' => $c->getCode(),
			'name' => $c->getName(),
			'isDefault' => $c->isDefault(),
		], $classes));
	}

	#[Route('/rates', name: 'api_admin_ecommerce_tax_rates_list', methods: ['GET'])]
	public function listRates(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<TaxJurisdictionRate> $rates */
		$rates = $this->entityManager->getRepository(TaxJurisdictionRate::class)->findBy(['siteId' => $siteId]);

		return $this->json(array_map(static fn (TaxJurisdictionRate $r): array => [
			'id' => $r->getId(),
			'sourceCode' => $r->getSourceCode(),
			'taxClassCode' => $r->getTaxClassCode(),
			'level' => $r->getLevel(),
			'countryCode' => $r->getCountryCode(),
			'regionCode' => $r->getRegionCode(),
			'postalPrefix' => $r->getPostalPrefix(),
			'ratePpm' => $r->getRatePpm(),
			'isCompound' => $r->isCompound(),
			'priority' => $r->getPriority(),
			'label' => $r->getLabel(),
		], $rates));
	}

	#[Route('/sources', name: 'api_admin_ecommerce_tax_sources_list', methods: ['GET'])]
	public function listSources(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<TaxSourceConfig> $configs */
		$configs = $this->entityManager->getRepository(TaxSourceConfig::class)->findBy(['siteId' => $siteId]);

		return $this->json([
			'registeredProviders' => $this->syncService->listRegisteredSources(),
			'configured' => array_map(static fn (TaxSourceConfig $c): array => [
				'id' => $c->getId(),
				'sourceCode' => $c->getSourceCode(),
				'enabled' => $c->isEnabled(),
				'endpointUrl' => $c->getEndpointUrl(),
				'datasetVersion' => $c->getDatasetVersion(),
				'lastCheckedAt' => $c->getLastCheckedAt()?->format(\DateTimeInterface::ATOM),
				'lastSyncedAt' => $c->getLastSyncedAt()?->format(\DateTimeInterface::ATOM),
				'lastStatus' => $c->getLastStatus(),
			], $configs),
		]);
	}

	#[Route('/sources/{code}/check-updates', name: 'api_admin_ecommerce_tax_source_check', methods: ['POST'])]
	public function checkUpdates(string $code): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var TaxSourceConfig|null $config */
		$config = $this->entityManager->getRepository(TaxSourceConfig::class)->findOneBy([
			'siteId' => $siteId,
			'sourceCode' => $code,
		]);
		if (null === $config) {
			return $this->json(['error' => 'Tax source not configured.'], 404);
		}

		$result = $this->syncService->checkForUpdates($config);

		return $this->json([
			'hasUpdate' => $result->hasUpdate,
			'remoteVersion' => $result->remoteVersion,
			'message' => $result->message,
		]);
	}

	#[Route('/sources/{code}/sync', name: 'api_admin_ecommerce_tax_source_sync', methods: ['POST'])]
	public function sync(string $code): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var TaxSourceConfig|null $config */
		$config = $this->entityManager->getRepository(TaxSourceConfig::class)->findOneBy([
			'siteId' => $siteId,
			'sourceCode' => $code,
		]);
		if (null === $config) {
			return $this->json(['error' => 'Tax source not configured.'], 404);
		}

		$count = $this->syncService->syncSource($config, null, 'user');
		$this->auditRecorder->record(
			summary: sprintf('Manually triggered tax sync for "%s" (%d rates)', $code, $count),
			action: 'tax_source_updated',
			objectType: 'ecommerce_tax_source_configs',
			objectId: $config->getId(),
			siteId: $siteId,
		);

		return $this->json(['syncedCount' => $count, 'datasetVersion' => $config->getDatasetVersion()]);
	}

	private function requireSiteId(): int
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			throw $this->createAccessDeniedException('Site context is required.');
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		if ($siteId <= 0) {
			throw $this->createAccessDeniedException('Site context is required.');
		}

		return $siteId;
	}
}
