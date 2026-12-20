<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommerceShipping\Entity\Shipment;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierLabelRequest;
use iikiti\Extension\EcommerceShippingCarriers\Entity\CarrierConfig;
use iikiti\Extension\EcommerceShippingCarriers\Entity\ShippingLabel;
use iikiti\Extension\EcommerceShippingCarriers\Pipeline\ShippingCarriersPipelineProvider;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class ShippingLabelService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private CarrierAdapterRegistry $adapterRegistry,
		private CarrierCredentialResolver $credentialResolver,
		private ShippingLabelStorage $labelStorage,
		private HttpClientInterface $httpClient,
		private AuditRecorder $auditRecorder,
		#[Target('ecommerce_shipment')]
		private ?WorkflowInterface $shipmentWorkflow = null,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
		private ?ProfilerTimer $profilerTimer = null,
	) {
	}

	public function purchaseLabel(int $siteId, Shipment $shipment, CarrierLabelRequest $request): ShippingLabel
	{
		if (null !== $this->profilerTimer) {
			return $this->profilerTimer->measure(
				'iikiti.ecommerce.shipping_carriers.label_purchase',
				fn (): ShippingLabel => $this->doPurchaseLabel($siteId, $shipment, $request),
				'ecommerce',
			);
		}

		return $this->doPurchaseLabel($siteId, $shipment, $request);
	}

	private function doPurchaseLabel(int $siteId, Shipment $shipment, CarrierLabelRequest $request): ShippingLabel
	{
		$site = $this->credentialResolver->loadSite($siteId);
		$targetCarrier = strtolower(trim($request->carrierCode ?? $shipment->getCarrierCode() ?? ''));
		if ('' === $targetCarrier) {
			throw new \InvalidArgumentException('carrierCode is required to purchase a shipping label.');
		}
		$config = $this->entityManager->getRepository(CarrierConfig::class)->findOneBy([
			'siteId' => $siteId,
			'carrierCode' => $targetCarrier,
		]);
		if (!$config instanceof CarrierConfig || !$config->isEnabled()) {
			throw new \RuntimeException('Carrier is not enabled for this site.');
		}
		$adapter = $this->adapterRegistry->get($config->getCarrierCode(), $site);
		if (null === $adapter) {
			throw new \RuntimeException('Carrier adapter plugin is not active on this site.');
		}

		$credentials = $this->credentialResolver->resolve($siteId, $adapter->getCarrierCode(), $config->getEnvironment());
		$result = $adapter->purchaseLabel($request, $credentials);
		if (!$result->success) {
			throw new \RuntimeException($result->errorMessage ?? 'Carrier failed to purchase shipping label.');
		}

		$bytes = $result->labelBytes;
		if ((null === $bytes || '' === $bytes) && null !== $result->labelUrl) {
			$bytes = $this->downloadRemoteLabelSafely($result->labelUrl, $adapter->getAllowedLabelHosts());
		}
		if (null === $bytes || '' === $bytes) {
			throw new \RuntimeException('Carrier returned no label content.');
		}

		$stored = $this->labelStorage->store($siteId, $result->labelFormat, $bytes);
		$label = new ShippingLabel(
			siteId: $siteId,
			shipmentId: (int) $shipment->getId(),
			orderId: $shipment->getOrderId(),
			carrierCode: $adapter->getCarrierCode(),
			labelFormat: $stored['format'],
			costMinor: null !== $result->cost ? $result->cost->amountMinor : 0,
			currencyCode: null !== $result->cost ? $result->cost->currencyCode : $request->currencyCode,
		);
		$label->setServiceCode($request->serviceCode);
		$label->setExternalShipmentId($result->externalShipmentId);
		$label->setExternalRateId($result->externalRateId);
		$label->setTrackingNumber($result->trackingNumber);
		$label->setTrackingUrl($result->trackingUrl);
		$label->setStoragePath($stored['storagePath']);
		$label->setSha256Hash($stored['sha256']);
		$label->setFileSizeBytes($stored['sizeBytes']);
		$label->setExpiresAt(new \DateTimeImmutable()->modify(sprintf('+%d days', $config->getLabelRetentionDays())));

		$shipment->setCarrierCode($adapter->getCarrierCode());
		if (null !== $result->trackingNumber && '' !== $result->trackingNumber) {
			$shipment->setTrackingNumber($result->trackingNumber);
		}
		if (null !== $this->shipmentWorkflow && $this->shipmentWorkflow->can($shipment, 'ship')) {
			$this->shipmentWorkflow->apply($shipment, 'ship');
		}

		$this->entityManager->persist($label);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Purchased %s label for shipment #%d', $adapter->getCarrierCode(), $shipment->getId()),
			action: 'shipping_label_purchased',
			objectType: 'ecommerce_shipping_labels',
			objectId: $label->getId(),
			siteId: $siteId,
		);
		$this->pipelineDispatcher?->dispatch($siteId, ShippingCarriersPipelineProvider::TRIGGER_LABEL_PURCHASED, [
			'site_id' => $siteId,
			'shipment_id' => (int) $shipment->getId(),
			'order_id' => $shipment->getOrderId(),
			'carrier_code' => $adapter->getCarrierCode(),
			'label_id' => (int) $label->getId(),
		]);

		return $label;
	}

	public function voidLabel(int $siteId, ShippingLabel $label): bool
	{
		if (ShippingLabel::STATE_VOIDED === $label->getState()) {
			return true;
		}
		$site = $this->credentialResolver->loadSite($siteId);
		$adapter = $this->adapterRegistry->get($label->getCarrierCode(), $site);
		$config = $this->entityManager->getRepository(CarrierConfig::class)->findOneBy([
			'siteId' => $siteId,
			'carrierCode' => $label->getCarrierCode(),
		]);
		if (null === $adapter || !$config instanceof CarrierConfig || null === $label->getExternalShipmentId()) {
			return false;
		}

		$credentials = $this->credentialResolver->resolve($siteId, $adapter->getCarrierCode(), $config->getEnvironment());
		$ok = $adapter->voidLabel($siteId, $label->getExternalShipmentId(), $credentials);
		if (!$ok) {
			return false;
		}

		$label->setState(ShippingLabel::STATE_VOIDED);
		$label->setVoidedAt(new \DateTimeImmutable());
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Voided %s label #%d', $label->getCarrierCode(), $label->getId()),
			action: 'shipping_label_voided',
			objectType: 'ecommerce_shipping_labels',
			objectId: $label->getId(),
			siteId: $siteId,
		);
		$this->pipelineDispatcher?->dispatch($siteId, ShippingCarriersPipelineProvider::TRIGGER_LABEL_VOIDED, [
			'site_id' => $siteId,
			'shipment_id' => $label->getShipmentId(),
			'carrier_code' => $label->getCarrierCode(),
			'label_id' => (int) $label->getId(),
		]);

		return true;
	}

	/**
	 * SSRF-hardened remote label download enforcing UriHelper, explicit adapter host allowlist,
	 * IPv4+IPv6 DNS validation (rejecting loopback/private/reserved/link-local/CGNAT),
	 * DNS pinning via Symfony HttpClient `resolve`, max_redirects=0, and streaming 10 MB cap.
	 *
	 * @param list<string> $allowedHosts
	 */
	public function downloadRemoteLabelSafely(string $url, array $allowedHosts): string
	{
		$parsed = UriHelper::parseAbsoluteAuthorityUrl($url, ['https'], allowCredentials: false);
		if (null === $parsed) {
			throw new \RuntimeException('Remote label URL is invalid or not HTTPS.');
		}
		$host = strtolower((string) $parsed->getAsciiHost());
		$normalizedAllowlist = array_map('strtolower', $allowedHosts);
		if ('' === $host || !in_array($host, $normalizedAllowlist, true)) {
			throw new \RuntimeException(sprintf('Remote label host "%s" is not allowlisted for this carrier.', $host));
		}

		$pinnedIp = $this->resolveAndAssertPublicIp($host);

		$response = $this->httpClient->request('GET', $url, [
			'max_redirects' => 0,
			'timeout' => 8.0,
			'resolve' => [$host => $pinnedIp],
		]);
		$status = $response->getStatusCode();
		if ($status < 200 || $status >= 300) {
			throw new \RuntimeException(sprintf('Failed to download remote label (HTTP %d).', $status));
		}

		// Stream response chunks and abort immediately if size exceeds MAX_BYTES to prevent memory exhaustion.
		$buffer = '';
		foreach ($this->httpClient->stream($response) as $chunk) {
			if ($chunk->isLast()) {
				$buffer .= $chunk->getContent();
				if (strlen($buffer) > ShippingLabelStorage::MAX_BYTES) {
					$response->cancel();
					throw new \RuntimeException('Remote label exceeds maximum allowed size (10 MB).');
				}
				break;
			}
			$buffer .= $chunk->getContent();
			if (strlen($buffer) > ShippingLabelStorage::MAX_BYTES) {
				$response->cancel();
				throw new \RuntimeException('Remote label exceeds maximum allowed size (10 MB).');
			}
		}

		return $buffer;
	}

	private function resolveAndAssertPublicIp(string $host): string
	{
		$records = @dns_get_record($host, DNS_A | DNS_AAAA);
		if (false === $records || [] === $records) {
			throw new \RuntimeException(sprintf('Unable to resolve remote label host "%s".', $host));
		}

		$ips = [];
		foreach ($records as $record) {
			if (isset($record['ip']) && is_string($record['ip'])) {
				$ips[] = $record['ip'];
			}
			if (isset($record['ipv6']) && is_string($record['ipv6'])) {
				$ips[] = $record['ipv6'];
			}
		}
		if ([] === $ips) {
			throw new \RuntimeException(sprintf('No A/AAAA records found for remote label host "%s".', $host));
		}

		foreach ($ips as $ip) {
			if (!self::isPublicRoutableIp($ip)) {
				throw new \RuntimeException('Remote label host resolved to a non-public IP address.');
			}
		}

		return $ips[0];
	}

	public static function isPublicRoutableIp(string $ip): bool
	{
		if (false === filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
			return false;
		}
		// Explicitly reject RFC 6598 CGNAT range (100.64.0.0/10) for IPv4.
		if (str_contains($ip, '.')) {
			$long = ip2long($ip);
			if (false !== $long && ($long & 0xFFC00000) === 0x64400000) {
				return false;
			}
		}
		// Explicitly reject IPv4-mapped IPv6 addresses (e.g. ::ffff:127.0.0.1).
		if (str_contains($ip, ':')) {
			$packed = @inet_pton($ip);
			if (false === $packed) {
				return false;
			}
			if (16 === strlen($packed) && str_starts_with($packed, str_repeat("\x00", 10)."\xff\xff")) {
				$mappedV4 = inet_ntop(substr($packed, 12, 4));

				return false !== $mappedV4 && self::isPublicRoutableIp($mappedV4);
			}
		}

		return true;
	}
}
