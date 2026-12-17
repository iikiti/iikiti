<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Controller\Api;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Storage\AssetStorageInterface;
use iikiti\Extension\EcommerceCheckout\EcommerceCheckoutBundle;
use iikiti\Extension\EcommerceCheckout\Service\CustomerAddressService;
use iikiti\Extension\EcommerceCheckout\Service\CustomerInvoiceService;
use iikiti\Extension\EcommerceCheckout\Service\CustomerOrderQueryService;
use iikiti\Extension\EcommerceCheckout\Service\CustomerReturnService;
use iikiti\Extension\EcommerceCheckout\Service\DigitalDownloadService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceCheckoutBundle::PLUGIN_SLUG)]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
#[Route('/api/ecommerce/v1/account')]
final class CustomerAccountController extends AbstractController
{
	public function __construct(
		private readonly DigitalDownloadService $downloadService,
		private readonly CustomerOrderQueryService $orderQueryService,
		private readonly CustomerInvoiceService $invoiceService,
		private readonly CustomerReturnService $returnService,
		private readonly CustomerAddressService $addressService,
		private readonly AssetStorageInterface $assetStorage,
		#[Autowire(service: 'limiter.ecommerce_download_mint')]
		private readonly RateLimiterFactory $downloadMintLimiter,
		#[Autowire(service: 'limiter.ecommerce_order_modify')]
		private readonly RateLimiterFactory $orderModifyLimiter,
	) {
	}

	#[Route('/orders', name: 'api_ecommerce_v1_account_orders', methods: ['GET'])]
	public function listOrders(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}

		$page = max(1, (int) $request->query->get('page', 1));
		$limit = max(1, min(50, (int) $request->query->get('limit', 20)));

		return $this->privateJson($this->orderQueryService->listOrders($siteId, $userId, $page, $limit));
	}

	#[Route('/orders/{orderNumber}', name: 'api_ecommerce_v1_account_order_detail', methods: ['GET'])]
	public function orderDetail(string $orderNumber): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}

		$detail = $this->orderQueryService->getOrderDetail($siteId, $userId, $orderNumber);
		if (null === $detail) {
			return $this->privateJson(['error' => 'Order not found.'], 404);
		}

		return $this->privateJson($detail);
	}

	#[Route('/orders/{orderNumber}/invoice', name: 'api_ecommerce_v1_account_order_invoice', methods: ['GET'])]
	public function downloadInvoice(string $orderNumber, Request $request): Response
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}

		if (!$this->downloadMintLimiter->create('dl_user_'.$userId)->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}

		$invoice = $this->invoiceService->renderInvoiceForCustomer($siteId, $userId, $orderNumber);
		if (null === $invoice) {
			return $this->privateJson(['error' => 'Order not found.'], 404);
		}

		return new Response($invoice['content'], Response::HTTP_OK, [
			'Content-Type' => $invoice['mimeType'],
			'Content-Disposition' => sprintf('attachment; filename="%s"', $invoice['filename']),
			'Content-Security-Policy' => 'sandbox',
			'Cache-Control' => 'private, no-store',
			'X-Content-Type-Options' => 'nosniff',
		]);
	}

	#[Route('/downloads', name: 'api_ecommerce_v1_account_downloads_list', methods: ['GET'])]
	public function listDownloads(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}

		return $this->privateJson(['items' => $this->downloadService->listEntitlements($siteId, $userId)]);
	}

	#[Route('/downloads/{entitlementId}', name: 'api_ecommerce_v1_account_download', methods: ['GET'])]
	public function download(int $entitlementId, Request $request): Response
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}

		if (!$this->downloadMintLimiter->create('dl_user_'.$userId)->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}

		$resolved = $this->downloadService->consumeAndResolveAsset($siteId, $entitlementId, $userId);
		if (null === $resolved) {
			// Uniform 404 prevents entitlement ID enumeration across users.
			return $this->privateJson(['error' => 'Download entitlement not found or unavailable.'], 404);
		}

		$storageKey = $resolved['storageKey'];
		$headers = [
			'Content-Type' => $resolved['mimeType'],
			'Content-Disposition' => sprintf('attachment; filename="%s"', $resolved['filename']),
			'Content-Security-Policy' => 'sandbox',
			'Cache-Control' => 'private, no-store',
			'X-Content-Type-Options' => 'nosniff',
		];
		if (null !== $resolved['size']) {
			$headers['Content-Length'] = (string) $resolved['size'];
		}

		return new StreamedResponse(function () use ($storageKey): void {
			$stream = $this->assetStorage->readStream($storageKey);
			if (is_resource($stream)) {
				fpassthru($stream);
				fclose($stream);
			}
		}, Response::HTTP_OK, $headers);
	}

	#[Route('/returns', name: 'api_ecommerce_v1_account_returns_list', methods: ['GET'])]
	public function listReturns(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}

		return $this->privateJson(['items' => $this->returnService->listReturns($siteId, $userId)]);
	}

	#[Route('/returns', name: 'api_ecommerce_v1_account_returns_create', methods: ['POST'])]
	public function createReturn(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}

		if (!$this->orderModifyLimiter->create('rma_'.$userId)->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload) || !is_string($payload['orderNumber'] ?? null) || !is_string($payload['reason'] ?? null)) {
			return $this->privateJson(['error' => 'orderNumber and reason are required.'], 422);
		}

		try {
			$rma = $this->returnService->createReturn($siteId, $userId, $payload['orderNumber'], $payload['reason']);
		} catch (\OutOfBoundsException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 404);
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 422);
		} catch (\DomainException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 409);
		}

		return $this->privateJson([
			'id' => $rma->getId(),
			'orderId' => $rma->getOrderId(),
			'state' => $rma->getState(),
			'reason' => $rma->getReason(),
			'createdAt' => $rma->getCreatedAt()->format(\DateTimeInterface::ATOM),
		], Response::HTTP_CREATED);
	}

	#[Route('/addresses', name: 'api_ecommerce_v1_account_addresses_list', methods: ['GET'])]
	public function listAddresses(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}

		return $this->privateJson(['items' => $this->addressService->list($siteId, $userId)]);
	}

	#[Route('/addresses', name: 'api_ecommerce_v1_account_addresses_create', methods: ['POST'])]
	public function createAddress(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}

		if (!$this->orderModifyLimiter->create('addr_'.$userId)->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->privateJson(['error' => 'Invalid JSON body.'], 400);
		}

		try {
			$address = $this->addressService->create($siteId, $userId, $payload);
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 422);
		} catch (\DomainException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 409);
		}

		return $this->privateJson($address->toArray(), Response::HTTP_CREATED);
	}

	#[Route('/addresses/{id}', name: 'api_ecommerce_v1_account_addresses_update', methods: ['PATCH'])]
	public function updateAddress(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}

		if (!$this->orderModifyLimiter->create('addr_'.$userId)->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->privateJson(['error' => 'Invalid JSON body.'], 400);
		}

		try {
			$address = $this->addressService->update($siteId, $userId, $id, $payload);
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 422);
		}

		if (null === $address) {
			return $this->privateJson(['error' => 'Address not found.'], 404);
		}

		return $this->privateJson($address->toArray());
	}

	#[Route('/addresses/{id}', name: 'api_ecommerce_v1_account_addresses_delete', methods: ['DELETE'])]
	public function deleteAddress(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}

		if (!$this->orderModifyLimiter->create('addr_'.$userId)->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}

		if (!$this->addressService->delete($siteId, $userId, $id)) {
			return $this->privateJson(['error' => 'Address not found.'], 404);
		}

		return $this->privateJson(['deleted' => true]);
	}

	private function requireUserId(): ?int
	{
		$user = $this->getUser();
		if (!$user instanceof User || null === $user->getId()) {
			return null;
		}

		return (int) $user->getId();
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

	/**
	 * @param array<string,mixed> $data
	 */
	private function privateJson(array $data, int $status = Response::HTTP_OK): JsonResponse
	{
		$response = $this->json($data, $status);
		$response->headers->set('Cache-Control', 'private, no-store');
		$response->headers->set('X-Content-Type-Options', 'nosniff');

		return $response;
	}
}
