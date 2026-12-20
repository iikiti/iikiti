<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use iikiti\Extension\EcommerceShipping\Entity\Shipment;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierAddress;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierLabelRequest;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierParcel;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierRateRequest;
use iikiti\Extension\EcommerceShippingCarriers\EcommerceShippingCarriersBundle;
use iikiti\Extension\EcommerceShippingCarriers\Entity\CarrierConfig;
use iikiti\Extension\EcommerceShippingCarriers\Entity\ShippingLabel;
use iikiti\Extension\EcommerceShippingCarriers\Entity\ShippingTrackingEvent;
use iikiti\Extension\EcommerceShippingCarriers\Service\CarrierAdapterRegistry;
use iikiti\Extension\EcommerceShippingCarriers\Service\CarrierCredentialResolver;
use iikiti\Extension\EcommerceShippingCarriers\Service\ShippingLabelService;
use iikiti\Extension\EcommerceShippingCarriers\Service\ShippingLabelStorage;
use iikiti\Extension\EcommerceShippingCarriers\Service\TrackingSyncService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceShippingCarriersBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce/shipping-carriers')]
final class ShippingCarriersAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly CarrierAdapterRegistry $adapterRegistry,
		private readonly CarrierCredentialResolver $credentialResolver,
		private readonly ShippingLabelService $labelService,
		private readonly ShippingLabelStorage $labelStorage,
		private readonly TrackingSyncService $trackingSyncService,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	#[Route('/adapters', name: 'api_admin_ecommerce_shipping_carriers_adapters', methods: ['GET'])]
	public function listAdapters(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$site = $this->credentialResolver->loadSite($siteId);
		$active = null !== $site ? $this->adapterRegistry->allActiveForSite($site) : [];
		$activeCodes = array_map(static fn ($a): string => $a->getCarrierCode(), $active);

		return $this->noStoreJson(array_map(fn ($adapter): array => [
			'pluginSlug' => $adapter->getPluginSlug(),
			'carrierCode' => $adapter->getCarrierCode(),
			'displayName' => $adapter->getDisplayName(),
			'capabilities' => $adapter->getCapabilities()->toArray(),
			'activeOnSite' => in_array($adapter->getCarrierCode(), $activeCodes, true),
			'hasCredentials' => $this->credentialResolver->hasCredentials($siteId, $adapter->getCarrierCode()),
		], $this->adapterRegistry->all()));
	}

	#[Route('/{carrierCode}/config', name: 'api_admin_ecommerce_shipping_carriers_config_get', methods: ['GET'])]
	public function getConfig(string $carrierCode): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$norm = strtolower(trim($carrierCode));
		if (!$this->isKnownCarrier($norm)) {
			return $this->noStoreJson(['error' => 'Unknown shipping carrier code.'], 404);
		}
		$config = $this->entityManager->getRepository(CarrierConfig::class)->findOneBy(['siteId' => $siteId, 'carrierCode' => $norm]) ??
			new CarrierConfig($siteId, $norm);

		return $this->noStoreJson([
			'carrierCode' => $config->getCarrierCode(),
			'enabled' => $config->isEnabled(),
			'environment' => $config->getEnvironment(),
			'fallbackPolicy' => $config->getFallbackPolicy(),
			'defaultLabelFormat' => $config->getDefaultLabelFormat(),
			'defaultParcel' => $config->getDefaultParcelJson(),
			'originAddress' => $config->getOriginAddressJson(),
			'allowedServices' => $config->getAllowedServicesJson(),
			'rateMarkupMinor' => $config->getRateMarkupMinor(),
			'rateMarkupBps' => $config->getRateMarkupBps(),
			'labelRetentionDays' => $config->getLabelRetentionDays(),
			'hasCredentials' => $this->credentialResolver->hasCredentials($siteId, $norm),
		]);
	}

	#[Route('/{carrierCode}/config', name: 'api_admin_ecommerce_shipping_carriers_config_put', methods: ['PUT'])]
	public function updateConfig(string $carrierCode, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$norm = strtolower(trim($carrierCode));
		if (!$this->isKnownCarrier($norm)) {
			return $this->noStoreJson(['error' => 'Unknown shipping carrier code.'], 422);
		}
		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->noStoreJson(['error' => 'Invalid JSON payload.'], 400);
		}

		$config = $this->entityManager->getRepository(CarrierConfig::class)->findOneBy(['siteId' => $siteId, 'carrierCode' => $norm]);
		if (!$config instanceof CarrierConfig) {
			$config = new CarrierConfig($siteId, $norm);
			$this->entityManager->persist($config);
		}

		if (is_bool($data['enabled'] ?? null)) {
			$config->setEnabled($data['enabled']);
		}
		if (is_string($data['environment'] ?? null)) {
			$config->setEnvironment($data['environment']);
		}
		if (is_string($data['fallbackPolicy'] ?? null)) {
			$config->setFallbackPolicy($data['fallbackPolicy']);
		}
		if (is_string($data['defaultLabelFormat'] ?? null)) {
			$config->setDefaultLabelFormat($data['defaultLabelFormat']);
		}
		if (is_array($data['defaultParcel'] ?? null)) {
			$config->setDefaultParcelJson($data['defaultParcel']);
		}
		if (array_key_exists('originAddress', $data) && (null === $data['originAddress'] || is_array($data['originAddress']))) {
			$config->setOriginAddressJson($data['originAddress']);
		}
		if (is_array($data['allowedServices'] ?? null)) {
			$config->setAllowedServicesJson(array_values(array_filter($data['allowedServices'], 'is_string')));
		}
		if (is_int($data['rateMarkupMinor'] ?? null)) {
			$config->setRateMarkupMinor($data['rateMarkupMinor']);
		}
		if (is_int($data['rateMarkupBps'] ?? null)) {
			$config->setRateMarkupBps($data['rateMarkupBps']);
		}
		if (is_int($data['labelRetentionDays'] ?? null)) {
			$config->setLabelRetentionDays($data['labelRetentionDays']);
		}

		$this->entityManager->flush();
		$this->auditRecorder->record(
			summary: sprintf('Updated shipping carrier configuration for %s', $norm),
			action: 'carrier_config_saved',
			objectType: 'ecommerce_carrier_configs',
			objectId: $config->getId(),
			siteId: $siteId,
		);

		return $this->getConfig($norm);
	}

	#[Route('/{carrierCode}/credentials', name: 'api_admin_ecommerce_shipping_carriers_creds_put', methods: ['PUT'])]
	public function updateCredentials(string $carrierCode, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$norm = strtolower(trim($carrierCode));
		if (!$this->isKnownCarrier($norm)) {
			return $this->noStoreJson(['error' => 'Unknown shipping carrier code.'], 422);
		}
		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_array($data['credentials'] ?? null)) {
			return $this->noStoreJson(['error' => 'credentials object is required.'], 422);
		}
		if (!$this->credentialResolver->store($siteId, $norm, $data['credentials'])) {
			return $this->noStoreJson(['error' => 'Unable to store credentials.'], 500);
		}
		$this->auditRecorder->record(
			summary: sprintf('Updated encrypted credentials for shipping carrier %s', $norm),
			action: 'carrier_creds_saved',
			objectType: 'ecommerce_carrier_configs',
			siteId: $siteId,
		);

		return $this->noStoreJson(['ok' => true, 'carrierCode' => $norm]);
	}

	#[Route('/{carrierCode}/webhook-secret', name: 'api_admin_ecommerce_shipping_carriers_wh_secret', methods: ['PUT'])]
	public function updateWebhookSecret(string $carrierCode, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$norm = strtolower(trim($carrierCode));
		if (!$this->isKnownCarrier($norm)) {
			return $this->noStoreJson(['error' => 'Unknown shipping carrier code.'], 422);
		}
		$data = json_decode($request->getContent(), true);
		$secret = is_array($data) ? ($data['secrets'] ?? $data['secret'] ?? null) : null;
		if (!is_string($secret) && !is_array($secret)) {
			return $this->noStoreJson(['error' => 'secret string or secrets array is required.'], 422);
		}
		$stored = $this->credentialResolver->storeWebhookSecrets(
			$siteId,
			$norm,
			is_array($secret) ? array_values(array_filter($secret, 'is_string')) : $secret,
		);
		if (!$stored) {
			return $this->noStoreJson(['error' => 'Unable to store webhook signing secret.'], 500);
		}
		$this->auditRecorder->record(
			summary: sprintf('Updated webhook signing secret for shipping carrier %s', $norm),
			action: 'carrier_creds_saved',
			objectType: 'ecommerce_carrier_configs',
			siteId: $siteId,
		);

		return $this->noStoreJson(['ok' => true, 'carrierCode' => $norm]);
	}

	#[Route('/{carrierCode}/test-connection', name: 'api_admin_ecommerce_shipping_carriers_test', methods: ['POST'])]
	public function testConnection(string $carrierCode): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$norm = strtolower(trim($carrierCode));
		$site = $this->credentialResolver->loadSite($siteId);
		$adapter = $this->adapterRegistry->get($norm, $site);
		if (null === $adapter) {
			return $this->noStoreJson(['ok' => false, 'message' => 'Carrier adapter plugin is not active on this site.'], 422);
		}
		if (!$this->credentialResolver->hasCredentials($siteId, $norm)) {
			return $this->noStoreJson(['ok' => false, 'message' => 'Carrier credentials are not configured.'], 422);
		}

		return $this->noStoreJson(['ok' => true, 'message' => sprintf('%s adapter is active and credentials are configured.', $adapter->getDisplayName())]);
	}

	#[Route('/shipments/{shipmentId}/rates', name: 'api_admin_ecommerce_shipping_carriers_rates', requirements: ['shipmentId' => '\d+'], methods: ['POST'])]
	public function shopRates(int $shipmentId, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$shipment = $this->entityManager->getRepository(Shipment::class)->findOneBy(['id' => $shipmentId, 'siteId' => $siteId]);
		if (!$shipment instanceof Shipment) {
			throw $this->createNotFoundException('Shipment not found.');
		}
		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->noStoreJson(['error' => 'Invalid JSON payload.'], 400);
		}
		$carrierCode = is_string($data['carrierCode'] ?? null) ? strtolower(trim($data['carrierCode'])) : '';
		$site = $this->credentialResolver->loadSite($siteId);
		$adapter = $this->adapterRegistry->get($carrierCode, $site);
		$config = $this->entityManager->getRepository(CarrierConfig::class)->findOneBy(['siteId' => $siteId, 'carrierCode' => $carrierCode]);
		if (null === $adapter || !$config instanceof CarrierConfig || !$config->isEnabled()) {
			return $this->noStoreJson(['error' => 'Carrier is not active or enabled for this site.'], 422);
		}

		$destData = is_array($data['destination'] ?? null) ? $data['destination'] : [];
		$originData = is_array($data['origin'] ?? null) ? $data['origin'] : ($config->getOriginAddressJson() ?? []);
		$parcelData = is_array($data['parcel'] ?? null) ? $data['parcel'] : $config->getDefaultParcelJson();
		$credentials = $this->credentialResolver->resolve($siteId, $carrierCode, $config->getEnvironment());

		$quotes = $adapter->quoteRates(
			new CarrierRateRequest(
				siteId: $siteId,
				origin: $this->arrayToAddress($originData),
				destination: $this->arrayToAddress($destData),
				parcel: new CarrierParcel(
					weightGrams: max(100, (int) ($parcelData['weightGrams'] ?? 500)),
					lengthMm: max(10, (int) ($parcelData['lengthMm'] ?? 200)),
					widthMm: max(10, (int) ($parcelData['widthMm'] ?? 150)),
					heightMm: max(10, (int) ($parcelData['heightMm'] ?? 100)),
				),
				currencyCode: is_string($data['currencyCode'] ?? null) ? strtoupper($data['currencyCode']) : 'USD',
			),
			$credentials,
		);

		return $this->noStoreJson(array_map(static fn ($q): array => [
			'serviceCode' => $q->serviceCode,
			'label' => $q->label,
			'amountMinor' => $q->amount->amountMinor,
			'currencyCode' => $q->amount->currencyCode,
			'rateId' => $q->rateId,
			'estimatedDays' => $q->estimatedDays,
		], $quotes));
	}

	#[Route('/shipments/{shipmentId}/labels', name: 'api_admin_ecommerce_shipping_carriers_label_create', requirements: ['shipmentId' => '\d+'], methods: ['POST'])]
	public function purchaseLabel(int $shipmentId, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$shipment = $this->entityManager->getRepository(Shipment::class)->findOneBy(['id' => $shipmentId, 'siteId' => $siteId]);
		if (!$shipment instanceof Shipment) {
			throw $this->createNotFoundException('Shipment not found.');
		}
		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_string($data['carrierCode'] ?? null) || !is_string($data['serviceCode'] ?? null)) {
			return $this->noStoreJson(['error' => 'carrierCode and serviceCode are required.'], 422);
		}
		$carrierCode = strtolower(trim($data['carrierCode']));
		$config = $this->entityManager->getRepository(CarrierConfig::class)->findOneBy(['siteId' => $siteId, 'carrierCode' => $carrierCode]);
		$originData = is_array($data['origin'] ?? null) ? $data['origin'] : ($config?->getOriginAddressJson() ?? []);
		$destData = is_array($data['destination'] ?? null) ? $data['destination'] : [];
		$parcelData = is_array($data['parcel'] ?? null) ? $data['parcel'] : ($config?->getDefaultParcelJson() ?? []);

		$label = $this->labelService->purchaseLabel(
			$siteId,
			$shipment,
			new CarrierLabelRequest(
				siteId: $siteId,
				shipmentId: $shipmentId,
				orderId: $shipment->getOrderId(),
				origin: $this->arrayToAddress($originData),
				destination: $this->arrayToAddress($destData),
				parcel: new CarrierParcel(
					weightGrams: max(100, (int) ($parcelData['weightGrams'] ?? 500)),
					lengthMm: max(10, (int) ($parcelData['lengthMm'] ?? 200)),
					widthMm: max(10, (int) ($parcelData['widthMm'] ?? 150)),
					heightMm: max(10, (int) ($parcelData['heightMm'] ?? 100)),
				),
				serviceCode: trim($data['serviceCode']),
				labelFormat: is_string($data['labelFormat'] ?? null) ? strtolower(trim($data['labelFormat'])) : ($config?->getDefaultLabelFormat() ?? 'pdf'),
				rateId: is_string($data['rateId'] ?? null) ? $data['rateId'] : null,
				externalShipmentId: is_string($data['externalShipmentId'] ?? null) ? $data['externalShipmentId'] : null,
				currencyCode: is_string($data['currencyCode'] ?? null) ? strtoupper($data['currencyCode']) : 'USD',
				carrierCode: $carrierCode,
			),
		);

		return $this->noStoreJson([
			'id' => $label->getId(),
			'shipmentId' => $label->getShipmentId(),
			'carrierCode' => $label->getCarrierCode(),
			'serviceCode' => $label->getServiceCode(),
			'trackingNumber' => $label->getTrackingNumber(),
			'labelFormat' => $label->getLabelFormat(),
			'state' => $label->getState(),
			'downloadUrl' => sprintf('/api/admin/ecommerce/shipping-carriers/labels/%d/download', (int) $label->getId()),
		], 201);
	}

	#[Route('/labels/{labelId}/void', name: 'api_admin_ecommerce_shipping_carriers_label_void', requirements: ['labelId' => '\d+'], methods: ['POST'])]
	public function voidLabel(int $labelId): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$label = $this->entityManager->getRepository(ShippingLabel::class)->findOneBy(['id' => $labelId, 'siteId' => $siteId]);
		if (!$label instanceof ShippingLabel) {
			throw $this->createNotFoundException('Shipping label not found.');
		}
		$ok = $this->labelService->voidLabel($siteId, $label);

		return $this->noStoreJson(['ok' => $ok, 'state' => $label->getState()], $ok ? 200 : 502);
	}

	#[Route('/labels/{labelId}/download', name: 'api_admin_ecommerce_shipping_carriers_label_download', requirements: ['labelId' => '\d+'], methods: ['GET'])]
	public function downloadLabel(int $labelId): Response
	{
		$siteId = $this->requireSiteId();
		$label = $this->entityManager->getRepository(ShippingLabel::class)->findOneBy(['id' => $labelId, 'siteId' => $siteId]);
		if (!$label instanceof ShippingLabel || null === $label->getStoragePath()) {
			throw $this->createNotFoundException('Shipping label file not found.');
		}

		$bytes = $this->labelStorage->read($label->getStoragePath(), $label->getSha256Hash());
		$ext = (string) preg_replace('/[^a-z0-9]/', '', strtolower($label->getLabelFormat()));
		$safeCarrier = (string) preg_replace('/[^a-z0-9_-]/', '', strtolower($label->getCarrierCode()));
		$filename = sprintf('label-%s-%d.%s', $safeCarrier, $label->getShipmentId(), $ext);

		$this->auditRecorder->record(
			summary: sprintf('Downloaded shipping label #%d', $labelId),
			action: 'shipping_label_purchased',
			objectType: 'ecommerce_shipping_labels',
			objectId: $labelId,
			siteId: $siteId,
		);

		return new Response($bytes, 200, [
			'Content-Type' => ShippingLabelStorage::contentTypeForFormat($ext),
			'Content-Disposition' => sprintf('attachment; filename="%s"', $filename),
			'Content-Security-Policy' => 'sandbox',
			'X-Content-Type-Options' => 'nosniff',
			'Cache-Control' => 'private, no-store',
		]);
	}

	#[Route('/shipments/{shipmentId}/tracking', name: 'api_admin_ecommerce_shipping_carriers_tracking', requirements: ['shipmentId' => '\d+'], methods: ['GET'])]
	public function getTracking(int $shipmentId): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$shipment = $this->entityManager->getRepository(Shipment::class)->findOneBy(['id' => $shipmentId, 'siteId' => $siteId]);
		if (!$shipment instanceof Shipment) {
			throw $this->createNotFoundException('Shipment not found.');
		}
		/** @var list<ShippingTrackingEvent> $events */
		$events = $this->entityManager->getRepository(ShippingTrackingEvent::class)->findBy(
			['siteId' => $siteId, 'shipmentId' => $shipmentId],
			['occurredAt' => 'DESC'],
		);

		return $this->noStoreJson(array_map(static fn (ShippingTrackingEvent $e): array => [
			'id' => $e->getId(),
			'carrierCode' => $e->getCarrierCode(),
			'status' => $e->getStatus(),
			'rawStatus' => $e->getRawStatus(),
			'message' => $e->getMessage(),
			'location' => $e->getLocation(),
			'occurredAt' => $e->getOccurredAt()->format(\DateTimeInterface::ATOM),
		], $events));
	}

	#[Route('/shipments/{shipmentId}/tracking/refresh', name: 'api_admin_ecommerce_shipping_carriers_tracking_refresh', requirements: ['shipmentId' => '\d+'], methods: ['POST'])]
	public function refreshTracking(int $shipmentId): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$shipment = $this->entityManager->getRepository(Shipment::class)->findOneBy(['id' => $shipmentId, 'siteId' => $siteId]);
		if (!$shipment instanceof Shipment || null === $shipment->getCarrierCode() || null === $shipment->getTrackingNumber()) {
			return $this->noStoreJson(['ok' => false, 'message' => 'Shipment has no carrier or tracking number.'], 422);
		}
		$site = $this->credentialResolver->loadSite($siteId);
		$adapter = $this->adapterRegistry->get($shipment->getCarrierCode(), $site);
		$config = $this->entityManager->getRepository(CarrierConfig::class)->findOneBy(['siteId' => $siteId, 'carrierCode' => $shipment->getCarrierCode()]);
		if (null === $adapter || !$config instanceof CarrierConfig) {
			return $this->noStoreJson(['ok' => false, 'message' => 'Carrier adapter is not active.'], 422);
		}
		$credentials = $this->credentialResolver->resolve($siteId, $adapter->getCarrierCode(), $config->getEnvironment());
		$update = $adapter->fetchTracking($siteId, $shipment->getTrackingNumber(), $credentials);
		if (null === $update) {
			return $this->noStoreJson(['ok' => false, 'message' => 'No tracking update available.'], 200);
		}
		$event = new ShippingTrackingEvent(
			$siteId,
			$adapter->getCarrierCode(),
			$shipment->getTrackingNumber(),
			sprintf('poll-%s-%s', $shipment->getTrackingNumber(), $update->status),
			$update->status,
			new \DateTimeImmutable(),
		);
		$event->setShipmentId($shipmentId);
		$this->entityManager->getConnection()->executeStatement(
			'INSERT INTO ecommerce_shipping_tracking_events (site_id, shipment_id, carrier_code, tracking_number, external_event_id, status, raw_status, message, location, occurred_at, received_at)
			 VALUES (:siteId, :shipmentId, :carrierCode, :trackingNumber, :externalEventId, :status, :rawStatus, :message, :location, :occurredAt, :receivedAt)
			 ON CONFLICT (site_id, carrier_code, external_event_id) DO NOTHING',
			[
				'siteId' => $event->getSiteId(),
				'shipmentId' => $event->getShipmentId(),
				'carrierCode' => $event->getCarrierCode(),
				'trackingNumber' => $event->getTrackingNumber(),
				'externalEventId' => $event->getExternalEventId(),
				'status' => $event->getStatus(),
				'rawStatus' => $event->getRawStatus(),
				'message' => $event->getMessage(),
				'location' => $event->getLocation(),
				'occurredAt' => $event->getOccurredAt()->format('Y-m-d H:i:s'),
				'receivedAt' => $event->getReceivedAt()->format('Y-m-d H:i:s'),
			],
		);
		$this->trackingSyncService->syncEvent($event);

		return $this->noStoreJson(['ok' => true, 'status' => $update->status, 'shipmentState' => $shipment->getState()]);
	}

	private function isKnownCarrier(string $carrierCode): bool
	{
		foreach ($this->adapterRegistry->all() as $adapter) {
			if ($adapter->getCarrierCode() === $carrierCode) {
				return true;
			}
		}

		return false;
	}

	/** @param array<string, mixed> $data */
	private function arrayToAddress(array $data): CarrierAddress
	{
		return new CarrierAddress(
			country: is_string($data['country'] ?? null) ? strtoupper(trim($data['country'])) : 'US',
			name: is_string($data['name'] ?? null) ? $data['name'] : null,
			company: is_string($data['company'] ?? null) ? $data['company'] : null,
			line1: is_string($data['line1'] ?? null) ? $data['line1'] : null,
			line2: is_string($data['line2'] ?? null) ? $data['line2'] : null,
			city: is_string($data['city'] ?? null) ? $data['city'] : null,
			state: is_string($data['state'] ?? null) ? $data['state'] : null,
			postalCode: is_string($data['postalCode'] ?? null) ? $data['postalCode'] : null,
			phone: is_string($data['phone'] ?? null) ? $data['phone'] : null,
			email: is_string($data['email'] ?? null) ? $data['email'] : null,
		);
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
