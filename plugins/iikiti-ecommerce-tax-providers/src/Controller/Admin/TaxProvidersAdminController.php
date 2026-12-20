<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use iikiti\Extension\EcommerceTaxProviders\EcommerceTaxProvidersBundle;
use iikiti\Extension\EcommerceTaxProviders\Entity\TaxProviderConfig;
use iikiti\Extension\EcommerceTaxProviders\Entity\TaxTransactionRecord;
use iikiti\Extension\EcommerceTaxProviders\Entity\VatValidationCache;
use iikiti\Extension\EcommerceTaxProviders\Message\CommitTaxTransactionMessage;
use iikiti\Extension\EcommerceTaxProviders\Message\VoidTaxTransactionMessage;
use iikiti\Extension\EcommerceTaxProviders\Service\LiveTaxAdapterRegistry;
use iikiti\Extension\EcommerceTaxProviders\Service\TaxProviderCredentialResolver;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceTaxProvidersBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce/tax-providers')]
final class TaxProvidersAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly LiveTaxAdapterRegistry $adapterRegistry,
		private readonly TaxProviderCredentialResolver $credentialResolver,
		private readonly AuditRecorder $auditRecorder,
		private readonly MessageBusInterface $messageBus,
	) {
	}

	#[Route('/adapters', name: 'api_admin_ecommerce_tax_providers_adapters', methods: ['GET'])]
	public function listAdapters(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$site = $this->credentialResolver->loadSite($siteId);
		$active = null !== $site ? $this->adapterRegistry->allActiveForSite($site) : [];
		$activeCodes = array_map(static fn ($a): string => $a->getProviderCode(), $active);

		return $this->noStoreJson(array_map(fn ($adapter): array => [
			'pluginSlug' => $adapter->getPluginSlug(),
			'providerCode' => $adapter->getProviderCode(),
			'displayName' => $adapter->getDisplayName(),
			'activeOnSite' => in_array($adapter->getProviderCode(), $activeCodes, true),
			'hasCredentials' => $this->credentialResolver->hasCredentials($siteId, $adapter->getProviderCode()),
		], $this->adapterRegistry->all()));
	}

	#[Route('/config', name: 'api_admin_ecommerce_tax_providers_config_get', methods: ['GET'])]
	public function getConfig(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$config = $this->entityManager->getRepository(TaxProviderConfig::class)->findOneBy(['siteId' => $siteId]) ?? new TaxProviderConfig($siteId);

		return $this->noStoreJson([
			'providerCode' => $config->getProviderCode(),
			'environment' => $config->getEnvironment(),
			'enabled' => $config->isEnabled(),
			'fallbackPolicy' => $config->getFallbackPolicy(),
			'commitTransactions' => $config->shouldCommitTransactions(),
			'vatValidationEnabled' => $config->isVatValidationEnabled(),
			'vatReverseChargeEnabled' => $config->isVatReverseChargeEnabled(),
			'sellerCountryCode' => $config->getSellerCountryCode(),
			'originAddress' => $config->getOriginAddressJson(),
			'providerOptions' => $config->getProviderOptionsJson(),
			'hasCredentials' => 'none' !== $config->getProviderCode() && $this->credentialResolver->hasCredentials($siteId, $config->getProviderCode()),
		]);
	}

	#[Route('/config', name: 'api_admin_ecommerce_tax_providers_config_put', methods: ['PUT'])]
	public function updateConfig(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->noStoreJson(['error' => 'Invalid JSON payload.'], 400);
		}

		if (is_string($data['providerCode'] ?? null)) {
			$requestedCode = strtolower(trim($data['providerCode']));
			if ('none' !== $requestedCode && !$this->isKnownProvider($requestedCode)) {
				return $this->noStoreJson(['error' => 'Unknown tax provider code.'], 422);
			}
		}

		$config = $this->entityManager->getRepository(TaxProviderConfig::class)->findOneBy(['siteId' => $siteId]);
		if (!$config instanceof TaxProviderConfig) {
			$config = new TaxProviderConfig($siteId);
			$this->entityManager->persist($config);
		}

		if (is_string($data['providerCode'] ?? null)) {
			$config->setProviderCode($data['providerCode']);
		}
		if (is_string($data['environment'] ?? null)) {
			$config->setEnvironment($data['environment']);
		}
		if (is_bool($data['enabled'] ?? null)) {
			$config->setEnabled($data['enabled']);
		}
		if (is_string($data['fallbackPolicy'] ?? null)) {
			$config->setFallbackPolicy($data['fallbackPolicy']);
		}
		if (is_bool($data['commitTransactions'] ?? null)) {
			$config->setCommitTransactions($data['commitTransactions']);
		}
		if (is_bool($data['vatValidationEnabled'] ?? null)) {
			$config->setVatValidationEnabled($data['vatValidationEnabled']);
		}
		if (is_bool($data['vatReverseChargeEnabled'] ?? null)) {
			$config->setVatReverseChargeEnabled($data['vatReverseChargeEnabled']);
		}
		if (array_key_exists('sellerCountryCode', $data)) {
			$config->setSellerCountryCode(is_string($data['sellerCountryCode']) ? $data['sellerCountryCode'] : null);
		}
		if (array_key_exists('originAddress', $data) && (null === $data['originAddress'] || is_array($data['originAddress']))) {
			$config->setOriginAddressJson($data['originAddress']);
		}
		if (is_array($data['providerOptions'] ?? null)) {
			$config->setProviderOptionsJson($data['providerOptions']);
		}

		$this->entityManager->flush();
		$this->auditRecorder->record(
			summary: sprintf('Updated live tax provider configuration (%s, enabled=%s)', $config->getProviderCode(), $config->isEnabled() ? 'true' : 'false'),
			action: 'tax_provider_config_saved',
			objectType: 'ecommerce_tax_provider_configs',
			objectId: $config->getId(),
			siteId: $siteId,
		);

		return $this->getConfig();
	}

	#[Route('/credentials', name: 'api_admin_ecommerce_tax_providers_credentials_put', methods: ['PUT'])]
	public function updateCredentials(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_string($data['providerCode'] ?? null) || !is_array($data['credentials'] ?? null)) {
			return $this->noStoreJson(['error' => 'providerCode and credentials object are required.'], 422);
		}

		$providerCode = strtolower(trim($data['providerCode']));
		if ('uk_hmrc' !== $providerCode && !$this->isKnownProvider($providerCode)) {
			return $this->noStoreJson(['error' => 'Unknown tax provider code.'], 422);
		}
		if (!$this->credentialResolver->store($siteId, $providerCode, $data['credentials'])) {
			return $this->noStoreJson(['error' => 'Unable to store credentials.'], 500);
		}

		$this->auditRecorder->record(
			summary: sprintf('Updated encrypted credentials for tax provider %s', $providerCode),
			action: 'tax_provider_creds_saved',
			objectType: 'ecommerce_tax_provider_configs',
			siteId: $siteId,
		);

		return $this->noStoreJson(['ok' => true, 'providerCode' => $providerCode]);
	}

	#[Route('/test-connection', name: 'api_admin_ecommerce_tax_providers_test', methods: ['POST'])]
	public function testConnection(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$config = $this->entityManager->getRepository(TaxProviderConfig::class)->findOneBy(['siteId' => $siteId]);
		if (!$config instanceof TaxProviderConfig || 'none' === $config->getProviderCode()) {
			return $this->noStoreJson(['ok' => false, 'message' => 'No live tax provider is configured.'], 422);
		}

		$site = $this->credentialResolver->loadSite($siteId);
		$adapter = $this->adapterRegistry->get($config->getProviderCode(), $site);
		if (null === $adapter) {
			return $this->noStoreJson(['ok' => false, 'message' => 'Configured tax provider plugin is not active on this site.'], 422);
		}

		$credentials = $this->credentialResolver->resolve($siteId, $adapter->getProviderCode(), $config->getEnvironment());

		return $this->noStoreJson($adapter->testConnection($config, $credentials));
	}

	#[Route('/transactions', name: 'api_admin_ecommerce_tax_providers_transactions', methods: ['GET'])]
	public function listTransactions(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<TaxTransactionRecord> $rows */
		$rows = $this->entityManager->getRepository(TaxTransactionRecord::class)->findBy(
			['siteId' => $siteId],
			['createdAt' => 'DESC'],
			100,
		);

		return $this->noStoreJson(array_map(static fn (TaxTransactionRecord $r): array => [
			'id' => $r->getId(),
			'orderId' => $r->getOrderId(),
			'orderNumber' => $r->getOrderNumber(),
			'providerCode' => $r->getProviderCode(),
			'externalTransactionId' => $r->getExternalTransactionId(),
			'state' => $r->getState(),
			'totalTaxMinor' => $r->getTotalTaxMinor(),
			'currencyCode' => $r->getCurrencyCode(),
			'vatReverseCharge' => $r->isVatReverseCharge(),
			'lastError' => $r->getLastError(),
			'updatedAt' => $r->getUpdatedAt()->format(\DateTimeInterface::ATOM),
		], $rows));
	}

	#[Route('/transactions/{id}/retry-commit', name: 'api_admin_ecommerce_tax_providers_tx_retry', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function retryCommit(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$record = $this->entityManager->getRepository(TaxTransactionRecord::class)->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (!$record instanceof TaxTransactionRecord) {
			throw $this->createNotFoundException('Tax transaction not found.');
		}
		$this->messageBus->dispatch(new CommitTaxTransactionMessage($siteId, $record->getOrderId()));

		return $this->noStoreJson(['queued' => true], 202);
	}

	#[Route('/transactions/{id}/void', name: 'api_admin_ecommerce_tax_providers_tx_void', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function voidTransaction(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$record = $this->entityManager->getRepository(TaxTransactionRecord::class)->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (!$record instanceof TaxTransactionRecord) {
			throw $this->createNotFoundException('Tax transaction not found.');
		}
		$this->messageBus->dispatch(new VoidTaxTransactionMessage($siteId, $record->getOrderId(), null, 'admin_void'));

		return $this->noStoreJson(['queued' => true], 202);
	}

	#[Route('/vat-validations', name: 'api_admin_ecommerce_tax_providers_vat_list', methods: ['GET'])]
	public function listVatValidations(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<VatValidationCache> $rows */
		$rows = $this->entityManager->getRepository(VatValidationCache::class)->findBy(
			['siteId' => $siteId],
			['validatedAt' => 'DESC'],
			100,
		);

		return $this->noStoreJson(array_map(static fn (VatValidationCache $v): array => [
			'id' => $v->getId(),
			'countryCode' => $v->getCountryCode(),
			'vatNumber' => $v->getVatNumber(),
			'valid' => $v->isValid(),
			'traderName' => $v->getTraderName(),
			'source' => $v->getSource(),
			'validatedAt' => $v->getValidatedAt()->format(\DateTimeInterface::ATOM),
			'expiresAt' => $v->getExpiresAt()->format(\DateTimeInterface::ATOM),
		], $rows));
	}

	#[Route('/vat-validations/{id}', name: 'api_admin_ecommerce_tax_providers_vat_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
	public function deleteVatValidation(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$row = $this->entityManager->getRepository(VatValidationCache::class)->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (!$row instanceof VatValidationCache) {
			throw $this->createNotFoundException('VAT validation cache entry not found.');
		}
		$cc = $row->getCountryCode();
		$this->entityManager->remove($row);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Deleted VAT validation cache entry #%d (%s)', $id, $cc),
			action: 'tax_vat_validated',
			objectType: 'ecommerce_vat_validations',
			objectId: $id,
			siteId: $siteId,
		);

		return $this->noStoreJson(['deleted' => true]);
	}

	private function isKnownProvider(string $providerCode): bool
	{
		foreach ($this->adapterRegistry->all() as $adapter) {
			if ($adapter->getProviderCode() === $providerCode) {
				return true;
			}
		}

		return false;
	}

	private function noStoreJson(mixed $data, int $status = 200): JsonResponse
	{
		$response = $this->json($data, $status);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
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
