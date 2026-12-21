<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Controller\Api;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommerceB2b\EcommerceB2bBundle;
use iikiti\Extension\EcommerceB2b\Entity\B2bCompany;
use iikiti\Extension\EcommerceB2b\Entity\B2bCompanyMember;
use iikiti\Extension\EcommerceB2b\Entity\B2bInvoice;
use iikiti\Extension\EcommerceB2b\Entity\B2bPurchaseApproval;
use iikiti\Extension\EcommerceB2b\Entity\B2bRfq;
use iikiti\Extension\EcommerceB2b\Entity\B2bRfqMessage;
use iikiti\Extension\EcommerceB2b\Service\B2bApplicationService;
use iikiti\Extension\EcommerceB2b\Service\B2bApprovalService;
use iikiti\Extension\EcommerceB2b\Service\B2bInvoiceRenderer;
use iikiti\Extension\EcommerceB2b\Service\B2bQuickOrderCsvParser;
use iikiti\Extension\EcommerceB2b\Service\B2bRfqService;
use iikiti\Extension\EcommerceCheckout\Service\CartService;
use iikiti\Extension\EcommerceCheckout\Service\OrderCreationService;
use iikiti\Extension\EcommerceCore\Service\CustomerPricingContextResolver;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceB2bBundle::PLUGIN_SLUG)]
#[Route('/api/ecommerce/v1/b2b')]
final class B2bStorefrontController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly B2bApplicationService $applicationService,
		private readonly B2bApprovalService $approvalService,
		private readonly B2bRfqService $rfqService,
		private readonly B2bInvoiceRenderer $invoiceRenderer,
		private readonly B2bQuickOrderCsvParser $csvParser,
		private readonly OrderCreationService $orderCreationService,
		private readonly CustomerPricingContextResolver $pricingContextResolver,
		private readonly CartService $cartService,
		private readonly AuditRecorder $auditRecorder,
		#[Autowire(service: 'limiter.ecommerce_b2b_application')]
		private readonly RateLimiterFactory $applicationLimiter,
		#[Autowire(service: 'limiter.ecommerce_b2b_quick_order')]
		private readonly RateLimiterFactory $quickOrderLimiter,
		#[Autowire(service: 'limiter.ecommerce_b2b_rfq_write')]
		private readonly RateLimiterFactory $rfqWriteLimiter,
		#[Autowire(service: 'limiter.ecommerce_b2b_approval_decide')]
		private readonly RateLimiterFactory $approvalDecideLimiter,
	) {
	}

	#[Route('/applications', name: 'api_ecommerce_v1_b2b_applications_submit', methods: ['POST'])]
	public function submitApplication(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->privateJson(['error' => 'Cross-origin request rejected.'], 403);
		}
		if (!$this->applicationLimiter->create($request->getClientIp() ?? 'unknown')->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}
		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->privateJson(['error' => 'Invalid JSON payload.'], 400);
		}
		$user = $this->getUser();
		$userId = $user instanceof User && null !== $user->getId() ? (int) $user->getId() : null;

		try {
			$app = $this->applicationService->submit($siteId, $userId, $data);
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 422);
		}

		return $this->privateJson(['id' => $app->getId(), 'state' => $app->getState()], 201);
	}

	#[Route('/company', name: 'api_ecommerce_v1_b2b_company_get', methods: ['GET'])]
	#[IsGranted('IS_AUTHENTICATED_FULLY')]
	public function getCompany(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$member = $this->requireActiveMember($siteId);
		if (null === $member) {
			return $this->privateJson(['error' => 'No active B2B company membership.'], 404);
		}
		/** @var B2bCompany|null $company */
		$company = $this->entityManager->getRepository(B2bCompany::class)->findOneBy([
			'id' => $member->getCompanyId(),
			'siteId' => $siteId,
		]);
		if (null === $company) {
			return $this->privateJson(['error' => 'Company not found.'], 404);
		}

		$members = [];
		if ($member->isAdmin()) {
			/** @var list<B2bCompanyMember> $rows */
			$rows = $this->entityManager->getRepository(B2bCompanyMember::class)->findBy([
				'siteId' => $siteId,
				'companyId' => $company->getId(),
			]);
			$members = array_map(static fn (B2bCompanyMember $m): array => $m->toArray(), $rows);
		}

		return $this->privateJson([
			'company' => $company->toArray(),
			'member' => $member->toArray(),
			'members' => $members,
		]);
	}

	#[Route('/approvals', name: 'api_ecommerce_v1_b2b_approvals_list', methods: ['GET'])]
	#[IsGranted('IS_AUTHENTICATED_FULLY')]
	public function listApprovals(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$member = $this->requireActiveMember($siteId);
		if (null === $member) {
			return $this->privateJson(['items' => []]);
		}

		$criteria = ['siteId' => $siteId, 'companyId' => $member->getCompanyId()];
		if (!$member->canApprovePurchases()) {
			$criteria['requestedByUserId'] = $member->getUserId();
		}

		/** @var list<B2bPurchaseApproval> $rows */
		$rows = $this->entityManager->getRepository(B2bPurchaseApproval::class)->findBy($criteria, ['createdAt' => 'DESC'], 100);

		return $this->privateJson(['items' => array_map(static fn (B2bPurchaseApproval $a): array => $a->toArray(), $rows)]);
	}

	#[Route('/approvals/{id}/approve', name: 'api_ecommerce_v1_b2b_approvals_approve', methods: ['POST'], requirements: ['id' => '\d+'])]
	#[IsGranted('IS_AUTHENTICATED_FULLY')]
	public function approveRequest(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->privateJson(['error' => 'Cross-origin request rejected.'], 403);
		}
		$member = $this->requireActiveMember($siteId);
		if (null === $member || !$member->canApprovePurchases()) {
			return $this->privateJson(['error' => 'Company approver or admin role required.'], 403);
		}
		if (!$this->approvalDecideLimiter->create('apr_'.$member->getUserId())->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}
		$data = json_decode($request->getContent(), true);
		$note = is_array($data) && is_string($data['note'] ?? null) ? $data['note'] : null;

		try {
			$result = $this->approvalService->approve($siteId, $id, $member->getUserId(), $member->getCompanyId(), false, $note);
		} catch (\OutOfBoundsException) {
			return $this->privateJson(['error' => 'Approval request not found.'], 404);
		} catch (\DomainException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 409);
		}

		return $this->privateJson([
			'approval' => $result['approval']->toArray(),
			'orderNumber' => $result['orderNumber'],
			'state' => $result['state'],
			'invoiceNumber' => $result['invoiceNumber'],
		]);
	}

	#[Route('/approvals/{id}/reject', name: 'api_ecommerce_v1_b2b_approvals_reject', methods: ['POST'], requirements: ['id' => '\d+'])]
	#[IsGranted('IS_AUTHENTICATED_FULLY')]
	public function rejectRequest(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->privateJson(['error' => 'Cross-origin request rejected.'], 403);
		}
		$member = $this->requireActiveMember($siteId);
		if (null === $member || !$member->canApprovePurchases()) {
			return $this->privateJson(['error' => 'Company approver or admin role required.'], 403);
		}
		if (!$this->approvalDecideLimiter->create('apr_'.$member->getUserId())->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}
		$data = json_decode($request->getContent(), true);
		$note = is_array($data) && is_string($data['note'] ?? null) ? $data['note'] : null;

		try {
			$approval = $this->approvalService->reject($siteId, $id, $member->getUserId(), $member->getCompanyId(), $note);
		} catch (\OutOfBoundsException) {
			return $this->privateJson(['error' => 'Approval request not found.'], 404);
		} catch (\DomainException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 409);
		}

		return $this->privateJson(['approval' => $approval->toArray()]);
	}

	#[Route('/rfqs', name: 'api_ecommerce_v1_b2b_rfqs_list', methods: ['GET'])]
	#[IsGranted('IS_AUTHENTICATED_FULLY')]
	public function listRfqs(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$member = $this->requireActiveMember($siteId);
		if (null === $member) {
			return $this->privateJson(['items' => []]);
		}
		/** @var list<B2bRfq> $rfqs */
		$rfqs = $this->entityManager->getRepository(B2bRfq::class)->findBy(
			['siteId' => $siteId, 'companyId' => $member->getCompanyId()],
			['createdAt' => 'DESC'],
			100,
		);

		return $this->privateJson(['items' => array_map(static fn (B2bRfq $r): array => $r->toArray(false), $rfqs)]);
	}

	#[Route('/rfqs', name: 'api_ecommerce_v1_b2b_rfqs_create', methods: ['POST'])]
	#[IsGranted('IS_AUTHENTICATED_FULLY')]
	public function createRfq(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->privateJson(['error' => 'Cross-origin request rejected.'], 403);
		}
		$member = $this->requireActiveMember($siteId);
		if (null === $member || !$member->isCanRequestQuote()) {
			return $this->privateJson(['error' => 'Quote requests are not enabled for your account.'], 403);
		}
		if (!$this->rfqWriteLimiter->create('rfq_'.$member->getUserId())->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}
		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_array($data['items'] ?? null)) {
			return $this->privateJson(['error' => 'items array is required.'], 422);
		}

		$items = [];
		foreach ($data['items'] as $row) {
			if (is_array($row) && is_int($row['variantId'] ?? null) && is_int($row['quantity'] ?? null)) {
				$items[] = [
					'variantId' => $row['variantId'],
					'quantity' => $row['quantity'],
					'requestedUnitPriceMinor' => is_int($row['requestedUnitPriceMinor'] ?? null) ? $row['requestedUnitPriceMinor'] : null,
					'notes' => is_string($row['notes'] ?? null) ? $row['notes'] : null,
				];
			}
		}

		try {
			$rfq = $this->rfqService->createRfq(
				siteId: $siteId,
				companyId: $member->getCompanyId(),
				userId: $member->getUserId(),
				requestedItems: $items,
				currencyCode: is_string($data['currencyCode'] ?? null) ? $data['currencyCode'] : 'USD',
				buyerNotes: is_string($data['buyerNotes'] ?? null) ? $data['buyerNotes'] : null,
				poNumber: is_string($data['poNumber'] ?? null) ? $data['poNumber'] : null,
				submitImmediately: is_bool($data['submit'] ?? null) && $data['submit'],
			);
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 422);
		}

		return $this->privateJson($rfq->toArray(false), 201);
	}

	#[Route('/rfqs/{id}', name: 'api_ecommerce_v1_b2b_rfqs_detail', methods: ['GET'], requirements: ['id' => '\d+'])]
	#[IsGranted('IS_AUTHENTICATED_FULLY')]
	public function getRfq(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$member = $this->requireActiveMember($siteId);
		if (null === $member) {
			return $this->privateJson(['error' => 'RFQ not found.'], 404);
		}
		$detail = $this->rfqService->getDetail($siteId, $id, $member->getCompanyId(), false);
		if (null === $detail) {
			return $this->privateJson(['error' => 'RFQ not found.'], 404);
		}

		return $this->privateJson($detail);
	}

	#[Route('/rfqs/{id}/messages', name: 'api_ecommerce_v1_b2b_rfqs_message', methods: ['POST'], requirements: ['id' => '\d+'])]
	#[IsGranted('IS_AUTHENTICATED_FULLY')]
	public function postRfqMessage(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->privateJson(['error' => 'Cross-origin request rejected.'], 403);
		}
		$member = $this->requireActiveMember($siteId);
		if (null === $member) {
			return $this->privateJson(['error' => 'RFQ not found.'], 404);
		}
		if (!$this->rfqWriteLimiter->create('rfq_'.$member->getUserId())->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}
		$data = json_decode($request->getContent(), true);
		$body = is_array($data) && is_string($data['body'] ?? null) ? trim($data['body']) : '';
		if ('' === $body) {
			return $this->privateJson(['error' => 'Message body is required.'], 422);
		}

		try {
			$msg = $this->rfqService->addMessage($siteId, $id, $member->getUserId(), B2bRfqMessage::SIDE_BUYER, $body, false, $member->getCompanyId());
		} catch (\OutOfBoundsException) {
			return $this->privateJson(['error' => 'RFQ not found.'], 404);
		}

		return $this->privateJson($msg->toArray(), 201);
	}

	#[Route('/rfqs/{id}/{transition}', name: 'api_ecommerce_v1_b2b_rfqs_transition', methods: ['POST'], requirements: ['id' => '\d+', 'transition' => 'submit|accept|request_revision|cancel'])]
	#[IsGranted('IS_AUTHENTICATED_FULLY')]
	public function transitionRfq(int $id, string $transition, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->privateJson(['error' => 'Cross-origin request rejected.'], 403);
		}
		$member = $this->requireActiveMember($siteId);
		if (null === $member) {
			return $this->privateJson(['error' => 'RFQ not found.'], 404);
		}
		if (!$this->rfqWriteLimiter->create('rfq_'.$member->getUserId())->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}

		try {
			$rfq = $this->rfqService->transitionBuyer($siteId, $id, $member->getCompanyId(), $transition);
		} catch (\OutOfBoundsException) {
			return $this->privateJson(['error' => 'RFQ not found.'], 404);
		} catch (\DomainException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 409);
		}

		return $this->privateJson($rfq->toArray(false));
	}

	#[Route('/rfqs/{id}/convert', name: 'api_ecommerce_v1_b2b_rfqs_convert', methods: ['POST'], requirements: ['id' => '\d+'])]
	#[IsGranted('IS_AUTHENTICATED_FULLY')]
	public function convertRfq(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->privateJson(['error' => 'Cross-origin request rejected.'], 403);
		}
		$member = $this->requireActiveMember($siteId);
		if (null === $member) {
			return $this->privateJson(['error' => 'RFQ not found.'], 404);
		}
		if (!$this->rfqWriteLimiter->create('rfq_'.$member->getUserId())->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}
		$user = $this->getUser();
		$emails = $user instanceof User ? ($user->getEmails() ?? []) : [];
		$email = is_string($emails[0] ?? null) ? $emails[0] : '';
		$data = json_decode($request->getContent(), true);
		$paymentMethod = is_array($data) && is_string($data['paymentMethod'] ?? null) ? trim($data['paymentMethod']) : 'net_terms';
		$poNumber = is_array($data) && is_string($data['poNumber'] ?? null) ? trim($data['poNumber']) : null;

		try {
			$res = $this->rfqService->convertToOrder($siteId, $id, $member->getCompanyId(), $member->getUserId(), $email, $paymentMethod, $poNumber);
		} catch (\OutOfBoundsException) {
			return $this->privateJson(['error' => 'RFQ not found.'], 404);
		} catch (\DomainException $e) {
			if ('approval_required' === $e->getMessage()) {
				return $this->privateJson(['error' => 'approval_required', 'message' => 'A company approver or admin must convert this quote.'], 403);
			}

			return $this->privateJson(['error' => $e->getMessage()], 409);
		}

		return $this->privateJson([
			'rfq' => $res['rfq']->toArray(false),
			'orderNumber' => $res['orderNumber'],
			'state' => $res['state'],
			'invoiceNumber' => $res['invoiceNumber'],
		]);
	}

	#[Route('/invoices', name: 'api_ecommerce_v1_b2b_invoices_list', methods: ['GET'])]
	#[IsGranted('IS_AUTHENTICATED_FULLY')]
	public function listInvoices(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$member = $this->requireActiveMember($siteId);
		if (null === $member) {
			return $this->privateJson(['items' => []]);
		}
		/** @var list<B2bInvoice> $invoices */
		$invoices = $this->entityManager->getRepository(B2bInvoice::class)->findBy(
			['siteId' => $siteId, 'companyId' => $member->getCompanyId()],
			['dueAt' => 'ASC'],
			100,
		);

		return $this->privateJson(['items' => array_map(static fn (B2bInvoice $i): array => $i->toArray(), $invoices)]);
	}

	#[Route('/invoices/{id}/download', name: 'api_ecommerce_v1_b2b_invoices_download', methods: ['GET'], requirements: ['id' => '\d+'])]
	#[IsGranted('IS_AUTHENTICATED_FULLY')]
	public function downloadInvoice(int $id): Response
	{
		$siteId = $this->requireSiteId();
		$member = $this->requireActiveMember($siteId);
		if (null === $member) {
			return $this->privateJson(['error' => 'Invoice not found.'], 404);
		}
		/** @var B2bInvoice|null $invoice */
		$invoice = $this->entityManager->getRepository(B2bInvoice::class)->findOneBy([
			'id' => $id,
			'siteId' => $siteId,
			'companyId' => $member->getCompanyId(),
		]);
		if (null === $invoice) {
			return $this->privateJson(['error' => 'Invoice not found.'], 404);
		}
		/** @var B2bCompany|null $company */
		$company = $this->entityManager->getRepository(B2bCompany::class)->findOneBy(['id' => $invoice->getCompanyId(), 'siteId' => $siteId]);
		$conn = $this->entityManager->getConnection();
		$q = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$items = $conn->fetchAllAssociative(
			sprintf('SELECT sku, title, quantity, unit_price_minor AS "unitPriceMinor", total_minor AS "totalMinor" FROM %s.ecommerce_order_items WHERE order_id = :orderId ORDER BY id ASC', $q),
			['orderId' => $invoice->getOrderId()],
		);

		$content = $this->invoiceRenderer->render([
			'invoice' => $invoice->toArray(),
			'company' => $company?->toArray() ?? ['name' => ''],
			'items' => $items,
		]);
		$safeNum = preg_replace('/[^A-Za-z0-9_-]/', '-', $invoice->getInvoiceNumber()) ?? 'invoice';

		return new Response($content, Response::HTTP_OK, [
			'Content-Type' => $this->invoiceRenderer->getMimeType(),
			'Content-Disposition' => sprintf('attachment; filename="%s.%s"', $safeNum, $this->invoiceRenderer->getFileExtension()),
			'Content-Security-Policy' => 'sandbox',
			'Cache-Control' => 'private, no-store',
			'X-Content-Type-Options' => 'nosniff',
		]);
	}

	#[Route('/quick-order/sku-lookup', name: 'api_ecommerce_v1_b2b_quick_order_lookup', methods: ['GET'])]
	#[IsGranted('IS_AUTHENTICATED_FULLY')]
	public function skuLookup(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$user = $this->getUser();
		if (!$user instanceof User || null === $user->getId()) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}
		if (!$this->quickOrderLimiter->create('qo_'.$user->getId())->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}
		$query = strtoupper(trim((string) $request->query->get('q', '')));
		if (strlen($query) < 2) {
			return $this->privateJson(['items' => []]);
		}
		$escapedPrefix = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query).'%';

		$conn = $this->entityManager->getConnection();
		$q = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$rows = $conn->fetchAllAssociative(
			sprintf("SELECT v.id, v.product_id, v.sku, v.title, v.price_minor, v.currency_code FROM %1\$s.ecommerce_product_variants v INNER JOIN %1\$s.objects p ON p.id = v.product_id WHERE v.site_id = :siteId AND v.enabled = TRUE AND p.is_published = TRUE AND v.sku LIKE :prefix ESCAPE '\\' ORDER BY v.sku ASC LIMIT 20", $q),
			['siteId' => $siteId, 'prefix' => $escapedPrefix],
		);

		$pricingCtx = $this->pricingContextResolver->resolve($siteId, (int) $user->getId());
		$items = [];
		foreach ($rows as $row) {
			$vid = (int) $row['id'];
			$pid = (int) ($row['product_id'] ?? 0);
			$baseMinor = (int) ($row['price_minor'] ?? 0);
			$currency = is_string($row['currency_code'] ?? null) ? $row['currency_code'] : 'USD';
			$resolved = $this->orderCreationService->resolveUnitPrice($siteId, $vid, 1, $currency, $baseMinor, $pricingCtx, $pid > 0 ? $pid : null);
			$items[] = [
				'variantId' => $vid,
				'sku' => (string) $row['sku'],
				'title' => (string) ($row['title'] ?? $row['sku']),
				'unitPriceMinor' => $resolved['unitPriceMinor'],
				'currencyCode' => $currency,
			];
		}

		return $this->privateJson(['items' => $items]);
	}

	#[Route('/quick-order/parse-csv', name: 'api_ecommerce_v1_b2b_quick_order_parse', methods: ['POST'])]
	#[IsGranted('IS_AUTHENTICATED_FULLY')]
	public function parseQuickOrderCsv(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->privateJson(['error' => 'Cross-origin request rejected.'], 403);
		}
		$user = $this->getUser();
		if (!$user instanceof User || null === $user->getId()) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}
		if (!$this->quickOrderLimiter->create('qo_'.$user->getId())->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}

		$file = $request->files->get('file');
		if (null !== $file) {
			if ($file->getSize() > B2bQuickOrderCsvParser::MAX_BYTES) {
				return $this->privateJson(['error' => 'CSV payload exceeds the 512 KB maximum size.'], 422);
			}
			$csv = (string) file_get_contents($file->getPathname());
		} else {
			$data = json_decode($request->getContent(), true);
			$csv = is_array($data) && is_string($data['csv'] ?? null) ? $data['csv'] : $request->getContent();
		}

		return ProfilerTimer::measure('iikiti.ecommerce.b2b.quick_order_csv', function () use ($siteId, $user, $csv): JsonResponse {
			try {
				$parsed = $this->csvParser->parse($csv);
			} catch (\InvalidArgumentException $e) {
				return $this->privateJson(['error' => $e->getMessage()], 422);
			}

			$skus = array_values(array_unique(array_map(static fn (array $r): string => $r['sku'], $parsed['rows'])));
			$bySku = [];
			if ([] !== $skus) {
				$conn = $this->entityManager->getConnection();
				$q = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
				$variantRows = $conn->fetchAllAssociative(
					sprintf('SELECT v.id, v.product_id, v.sku, v.title, v.price_minor, v.currency_code FROM %1$s.ecommerce_product_variants v INNER JOIN %1$s.objects p ON p.id = v.product_id WHERE v.site_id = :siteId AND v.enabled = TRUE AND p.is_published = TRUE AND v.sku IN (:skus)', $q),
					['siteId' => $siteId, 'skus' => $skus],
					['skus' => ArrayParameterType::STRING],
				);
				foreach ($variantRows as $vr) {
					$bySku[strtoupper((string) $vr['sku'])] = $vr;
				}
			}

			$pricingCtx = $this->pricingContextResolver->resolve($siteId, (int) $user->getId());
			$valid = [];
			$errors = $parsed['errors'];
			foreach ($parsed['rows'] as $row) {
				$vr = $bySku[$row['sku']] ?? null;
				if (null === $vr) {
					$errors[] = ['row' => $row['row'], 'message' => sprintf('SKU "%s" was not found or is disabled.', $row['sku'])];
					continue;
				}
				$vid = (int) $vr['id'];
				$pid = (int) ($vr['product_id'] ?? 0);
				$baseMinor = (int) ($vr['price_minor'] ?? 0);
				$currency = is_string($vr['currency_code'] ?? null) ? $vr['currency_code'] : 'USD';
				$resolved = $this->orderCreationService->resolveUnitPrice($siteId, $vid, $row['quantity'], $currency, $baseMinor, $pricingCtx, $pid > 0 ? $pid : null);
				$valid[] = [
					'row' => $row['row'],
					'variantId' => $vid,
					'sku' => $row['sku'],
					'title' => (string) ($vr['title'] ?? $row['sku']),
					'quantity' => $row['quantity'],
					'unitPriceMinor' => $resolved['unitPriceMinor'],
					'lineTotalMinor' => $resolved['unitPriceMinor'] * $row['quantity'],
					'currencyCode' => $currency,
					'note' => $row['note'],
				];
			}

			return $this->privateJson(['items' => $valid, 'errors' => $errors]);
		}, 'ecommerce');
	}

	#[Route('/quick-order/submit', name: 'api_ecommerce_v1_b2b_quick_order_submit', methods: ['POST'])]
	#[IsGranted('IS_AUTHENTICATED_FULLY')]
	public function submitQuickOrder(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->privateJson(['error' => 'Cross-origin request rejected.'], 403);
		}
		$user = $this->getUser();
		if (!$user instanceof User || null === $user->getId()) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}
		$userId = (int) $user->getId();
		if (!$this->quickOrderLimiter->create('qo_'.$userId)->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}

		$data = json_decode($request->getContent(), true);
		$target = is_array($data) && is_string($data['target'] ?? null) ? $data['target'] : 'cart';
		$rawItems = is_array($data) && is_array($data['items'] ?? null) ? $data['items'] : [];
		if ([] === $rawItems || count($rawItems) > B2bQuickOrderCsvParser::MAX_ROWS) {
			return $this->privateJson(['error' => sprintf('Provide between 1 and %d items.', B2bQuickOrderCsvParser::MAX_ROWS)], 422);
		}

		$items = [];
		foreach ($rawItems as $row) {
			if (
				is_array($row) &&
				is_int($row['variantId'] ?? null) && $row['variantId'] > 0 &&
				is_int($row['quantity'] ?? null) && $row['quantity'] > 0 && $row['quantity'] <= 1_000_000
			) {
				$items[] = ['variantId' => $row['variantId'], 'quantity' => $row['quantity']];
			}
		}
		if ([] === $items) {
			return $this->privateJson(['error' => 'No valid items provided.'], 422);
		}

		if ('rfq' === $target) {
			$member = $this->requireActiveMember($siteId);
			if (null === $member || !$member->isCanRequestQuote()) {
				return $this->privateJson(['error' => 'Active B2B membership required to submit an RFQ.'], 403);
			}
			try {
				$rfq = $this->rfqService->createRfq($siteId, $member->getCompanyId(), $userId, $items, submitImmediately: true);
			} catch (\InvalidArgumentException $e) {
				return $this->privateJson(['error' => $e->getMessage()], 422);
			}
			$this->auditRecorder->record('Submitted quick-order batch to RFQ '.$rfq->getRfqNumber(), 'ecom_b2b_quick_order_used', 'ecommerce_b2b_rfqs', $rfq->getId(), siteId: $siteId);

			return $this->privateJson(['target' => 'rfq', 'rfq' => $rfq->toArray(false)], 201);
		}

		$variantIds = array_map(static fn (array $i): int => $i['variantId'], $items);
		$loaded = $this->orderCreationService->batchLoadVariantsAndTerms($siteId, $variantIds);
		$pricingCtx = $this->pricingContextResolver->resolve($siteId, $userId);
		$addedCount = $this->entityManager->wrapInTransaction(function () use ($siteId, $userId, $items, $loaded, $pricingCtx): int {
			$cart = $this->cartService->getOrCreateUserCart($siteId, $userId);
			$count = 0;
			foreach ($items as $item) {
				$vr = $loaded['variantsById'][$item['variantId']] ?? null;
				if (null === $vr) {
					continue;
				}
				$pid = (int) ($vr['product_id'] ?? 0);
				$baseMinor = (int) ($vr['price_minor'] ?? 0);
				$resolved = $this->orderCreationService->resolveUnitPrice($siteId, $item['variantId'], $item['quantity'], $cart->getCurrencyCode(), $baseMinor, $pricingCtx, $pid > 0 ? $pid : null, $loaded['termsByProductId'][$pid] ?? []);
				$this->cartService->addItem($cart, $item['variantId'], $item['quantity'], $resolved['unitPriceMinor']);
				++$count;
			}

			return $count;
		});

		$this->auditRecorder->record(sprintf('Added %d quick-order line(s) to cart', $addedCount), 'ecom_b2b_quick_order_used', 'ecommerce_carts', null, siteId: $siteId);

		return $this->privateJson(['target' => 'cart', 'addedCount' => $addedCount], 201);
	}

	private function requireActiveMember(int $siteId): ?B2bCompanyMember
	{
		$user = $this->getUser();
		if (!$user instanceof User || null === $user->getId()) {
			return null;
		}

		/** @var B2bCompanyMember|null $member */
		$member = $this->entityManager->getRepository(B2bCompanyMember::class)->findOneBy([
			'siteId' => $siteId,
			'userId' => (int) $user->getId(),
			'status' => B2bCompanyMember::STATUS_ACTIVE,
		]);
		if (!$member instanceof B2bCompanyMember) {
			return null;
		}

		/** @var B2bCompany|null $company */
		$company = $this->entityManager->getRepository(B2bCompany::class)->findOneBy([
			'id' => $member->getCompanyId(),
			'siteId' => $siteId,
			'status' => B2bCompany::STATUS_ACTIVE,
		]);

		return $company instanceof B2bCompany ? $member : null;
	}

	private function isSameOriginSafe(Request $request): bool
	{
		// Header-token API clients without session cookies are not vulnerable to cookie CSRF.
		if (null !== $request->headers->get('X-AUTH-TOKEN') && 0 === $request->cookies->count()) {
			return true;
		}
		$secFetchSite = $request->headers->get('Sec-Fetch-Site');
		if (null !== $secFetchSite) {
			return in_array(strtolower($secFetchSite), ['same-origin', 'none'], true);
		}
		$origin = $request->headers->get('Origin');
		if (null !== $origin && '' !== $origin) {
			return strtolower(rtrim($origin, '/')) === strtolower($request->getSchemeAndHttpHost());
		}
		$referer = $request->headers->get('Referer');
		if (null !== $referer && '' !== $referer) {
			$uri = UriHelper::parseAbsoluteAuthorityUrl($referer);
			if (null !== $uri && null !== $uri->getAsciiHost()) {
				$port = $uri->getPort();
				$refOrigin = $uri->getScheme().'://'.$uri->getAsciiHost().(null !== $port ? ':'.$port : '');

				return strtolower($refOrigin) === strtolower($request->getSchemeAndHttpHost());
			}
		}

		return false;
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
	 * @param array<string, mixed> $data
	 */
	private function privateJson(array $data, int $status = Response::HTTP_OK): JsonResponse
	{
		$response = $this->json($data, $status);
		$response->headers->set('Cache-Control', 'private, no-store');
		$response->headers->set('X-Content-Type-Options', 'nosniff');

		return $response;
	}
}
