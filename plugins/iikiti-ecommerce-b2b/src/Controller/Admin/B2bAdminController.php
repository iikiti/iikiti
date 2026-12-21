<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Controller\Admin;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\Extension\EcommerceB2b\EcommerceB2bBundle;
use iikiti\Extension\EcommerceB2b\Entity\B2bApplication;
use iikiti\Extension\EcommerceB2b\Entity\B2bCompany;
use iikiti\Extension\EcommerceB2b\Entity\B2bCompanyMember;
use iikiti\Extension\EcommerceB2b\Entity\B2bInvoice;
use iikiti\Extension\EcommerceB2b\Entity\B2bRfq;
use iikiti\Extension\EcommerceB2b\Entity\B2bRfqMessage;
use iikiti\Extension\EcommerceB2b\Mail\B2bEmailSenderProvider;
use iikiti\Extension\EcommerceB2b\Security\B2bSiteVoter;
use iikiti\Extension\EcommerceB2b\Service\B2bApplicationService;
use iikiti\Extension\EcommerceB2b\Service\B2bInvoiceRenderer;
use iikiti\Extension\EcommerceB2b\Service\B2bInvoiceService;
use iikiti\Extension\EcommerceB2b\Service\B2bRfqService;
use iikiti\Extension\EcommercePromotions\Entity\AccountType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceB2bBundle::PLUGIN_SLUG)]
#[Route('/api/admin/ecommerce/b2b')]
final class B2bAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly B2bApplicationService $applicationService,
		private readonly B2bRfqService $rfqService,
		private readonly B2bInvoiceService $invoiceService,
		private readonly B2bInvoiceRenderer $invoiceRenderer,
		private readonly AuditRecorder $auditRecorder,
		private readonly UserGroupMembershipService $groupMembershipService,
		private readonly EmailSenderInterface $emailSender,
	) {
	}

	#[Route('/companies', name: 'api_admin_b2b_companies_list', methods: ['GET'])]
	#[IsGranted(B2bSiteVoter::MANAGE)]
	public function listCompanies(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<B2bCompany> $rows */
		$rows = $this->entityManager->getRepository(B2bCompany::class)->findBy(['siteId' => $siteId], ['id' => 'DESC'], 200);

		return $this->privateJson(array_map(static fn (B2bCompany $c): array => $c->toArray(), $rows));
	}

	#[Route('/companies', name: 'api_admin_b2b_companies_create', methods: ['POST'])]
	#[IsGranted(B2bSiteVoter::MANAGE)]
	public function createCompany(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_string($data['name'] ?? null) || !is_string($data['code'] ?? null)) {
			return $this->privateJson(['error' => 'name and code are required.'], 422);
		}

		try {
			$company = new B2bCompany(
				siteId: $siteId,
				name: $data['name'],
				code: $data['code'],
				currencyCode: is_string($data['currencyCode'] ?? null) ? $data['currencyCode'] : 'USD',
			);
			$err = $this->applyCompanyFields($siteId, $company, $data);
			if (null !== $err) {
				return $this->privateJson(['error' => $err], 422);
			}
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 422);
		}

		$this->entityManager->persist($company);
		try {
			$this->entityManager->flush();
		} catch (UniqueConstraintViolationException) {
			return $this->privateJson(['error' => 'Company code already exists on this site.'], 409);
		}

		$this->auditRecorder->record('Created B2B company '.$company->getCode(), 'ecom_b2b_company_saved', 'ecommerce_b2b_companies', $company->getId(), siteId: $siteId);

		return $this->privateJson($company->toArray(), 201);
	}

	#[Route('/companies/{id}', name: 'api_admin_b2b_companies_update', methods: ['PATCH', 'PUT'], requirements: ['id' => '\d+'])]
	#[IsGranted(B2bSiteVoter::MANAGE)]
	public function updateCompany(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var B2bCompany|null $company */
		$company = $this->entityManager->getRepository(B2bCompany::class)->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (null === $company) {
			return $this->privateJson(['error' => 'Company not found.'], 404);
		}
		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->privateJson(['error' => 'Invalid JSON payload.'], 400);
		}

		try {
			$err = $this->applyCompanyFields($siteId, $company, $data);
			if (null !== $err) {
				return $this->privateJson(['error' => $err], 422);
			}
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 422);
		}

		$this->entityManager->flush();
		$this->reconcileCompanyGroupMemberships($siteId, $company);
		$this->auditRecorder->record('Updated B2B company '.$company->getCode(), 'ecom_b2b_company_saved', 'ecommerce_b2b_companies', $company->getId(), siteId: $siteId);

		return $this->privateJson($company->toArray());
	}

	#[Route('/companies/{id}/members', name: 'api_admin_b2b_members_list', methods: ['GET'], requirements: ['id' => '\d+'])]
	#[IsGranted(B2bSiteVoter::MANAGE)]
	public function listMembers(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var B2bCompany|null $company */
		$company = $this->entityManager->getRepository(B2bCompany::class)->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (null === $company) {
			return $this->privateJson(['error' => 'Company not found.'], 404);
		}
		/** @var list<B2bCompanyMember> $members */
		$members = $this->entityManager->getRepository(B2bCompanyMember::class)->findBy(['siteId' => $siteId, 'companyId' => $id], ['id' => 'ASC']);

		return $this->privateJson(array_map(static fn (B2bCompanyMember $m): array => $m->toArray(), $members));
	}

	#[Route('/companies/{id}/members/{memberId}', name: 'api_admin_b2b_members_remove', methods: ['DELETE'], requirements: ['id' => '\d+', 'memberId' => '\d+'])]
	#[IsGranted(B2bSiteVoter::MANAGE)]
	public function removeMember(int $id, int $memberId): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var B2bCompanyMember|null $member */
		$member = $this->entityManager->getRepository(B2bCompanyMember::class)->findOneBy(['id' => $memberId, 'siteId' => $siteId, 'companyId' => $id]);
		if (null === $member) {
			return $this->privateJson(['error' => 'Member not found.'], 404);
		}
		$this->groupMembershipService->reconcileSourceMemberships(
			UserGroupMembershipService::b2bCompanySourceKey($id),
			$member->getUserId(),
			[],
			siteId: $siteId,
		);
		$this->entityManager->remove($member);
		$this->entityManager->flush();
		$this->auditRecorder->record(sprintf('Removed B2B member user %d from company %d', $member->getUserId(), $id), 'ecom_b2b_member_removed', 'ecommerce_b2b_company_members', $memberId, siteId: $siteId);

		return $this->privateJson(['deleted' => true]);
	}

	#[Route('/companies/{id}/members', name: 'api_admin_b2b_members_upsert', methods: ['POST'], requirements: ['id' => '\d+'])]
	#[IsGranted(B2bSiteVoter::MANAGE)]
	public function upsertMember(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var B2bCompany|null $company */
		$company = $this->entityManager->getRepository(B2bCompany::class)->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (null === $company) {
			return $this->privateJson(['error' => 'Company not found.'], 404);
		}
		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_int($data['userId'] ?? null) || $data['userId'] <= 0) {
			return $this->privateJson(['error' => 'Positive integer userId is required.'], 422);
		}

		/** @var B2bCompanyMember|null $existing */
		$existing = $this->entityManager->getRepository(B2bCompanyMember::class)->findOneBy([
			'siteId' => $siteId,
			'userId' => $data['userId'],
		]);
		if ($existing instanceof B2bCompanyMember && $existing->getCompanyId() !== $id) {
			return $this->privateJson(['error' => 'User already belongs to another company on this site.'], 409);
		}

		try {
			$member = $existing ?? new B2bCompanyMember($siteId, $id, $data['userId'], is_string($data['role'] ?? null) ? $data['role'] : B2bCompanyMember::ROLE_BUYER);
			if (isset($data['role']) && is_string($data['role'])) {
				$member->setRole($data['role']);
			}
			if (array_key_exists('spendingLimitPerOrderMinor', $data)) {
				$member->setSpendingLimitPerOrderMinor(is_int($data['spendingLimitPerOrderMinor']) ? $data['spendingLimitPerOrderMinor'] : null);
			}
			if (array_key_exists('approvalThresholdMinor', $data)) {
				$member->setApprovalThresholdMinor(is_int($data['approvalThresholdMinor']) ? $data['approvalThresholdMinor'] : null);
			}
			if (array_key_exists('monthlySpendingLimitMinor', $data)) {
				$member->setMonthlySpendingLimitMinor(is_int($data['monthlySpendingLimitMinor']) ? $data['monthlySpendingLimitMinor'] : null);
			}
			if (isset($data['canPlacePo']) && is_bool($data['canPlacePo'])) {
				$member->setCanPlacePo($data['canPlacePo']);
			}
			if (isset($data['canRequestQuote']) && is_bool($data['canRequestQuote'])) {
				$member->setCanRequestQuote($data['canRequestQuote']);
			}
			if (isset($data['status']) && is_string($data['status'])) {
				$member->setStatus($data['status']);
			}
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 422);
		}

		$this->entityManager->persist($member);
		$this->entityManager->flush();
		$this->reconcileSingleMemberGroup($siteId, $company, $member);
		$this->auditRecorder->record(sprintf('Saved B2B member user %d in company %d', $member->getUserId(), $id), 'ecom_b2b_member_saved', 'ecommerce_b2b_company_members', $member->getId(), siteId: $siteId);

		return $this->privateJson($member->toArray(), null === $existing ? 201 : 200);
	}

	#[Route('/applications', name: 'api_admin_b2b_applications_list', methods: ['GET'])]
	#[IsGranted(B2bSiteVoter::MANAGE)]
	public function listApplications(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<B2bApplication> $rows */
		$rows = $this->entityManager->getRepository(B2bApplication::class)->findBy(['siteId' => $siteId], ['createdAt' => 'DESC'], 200);

		return $this->privateJson(array_map(static fn (B2bApplication $a): array => $a->toArray(), $rows));
	}

	#[Route('/applications/{id}/approve', name: 'api_admin_b2b_applications_approve', methods: ['POST'], requirements: ['id' => '\d+'])]
	#[IsGranted(B2bSiteVoter::MANAGE)]
	public function approveApplication(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		try {
			$res = $this->applicationService->approve($siteId, $id, $this->requireAdminUserId(), is_array($data) ? $data : []);
		} catch (\OutOfBoundsException) {
			return $this->privateJson(['error' => 'Application not found.'], 404);
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 422);
		} catch (\DomainException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 409);
		}

		return $this->privateJson(['application' => $res['application']->toArray(), 'company' => $res['company']->toArray()]);
	}

	#[Route('/applications/{id}/reject', name: 'api_admin_b2b_applications_reject', methods: ['POST'], requirements: ['id' => '\d+'])]
	#[IsGranted(B2bSiteVoter::MANAGE)]
	public function rejectApplication(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		$note = is_array($data) && is_string($data['reviewNote'] ?? null) ? $data['reviewNote'] : null;
		try {
			$app = $this->applicationService->reject($siteId, $id, $this->requireAdminUserId(), $note);
		} catch (\OutOfBoundsException) {
			return $this->privateJson(['error' => 'Application not found.'], 404);
		} catch (\DomainException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 409);
		}

		return $this->privateJson($app->toArray());
	}

	#[Route('/rfqs', name: 'api_admin_b2b_rfqs_list', methods: ['GET'])]
	#[IsGranted(B2bSiteVoter::MANAGE)]
	public function listRfqs(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<B2bRfq> $rows */
		$rows = $this->entityManager->getRepository(B2bRfq::class)->findBy(['siteId' => $siteId], ['createdAt' => 'DESC'], 200);

		return $this->privateJson(array_map(static fn (B2bRfq $r): array => $r->toArray(true), $rows));
	}

	#[Route('/rfqs/{id}', name: 'api_admin_b2b_rfqs_detail', methods: ['GET'], requirements: ['id' => '\d+'])]
	#[IsGranted(B2bSiteVoter::MANAGE)]
	public function getRfq(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$detail = $this->rfqService->getDetail($siteId, $id, null, true);
		if (null === $detail) {
			return $this->privateJson(['error' => 'RFQ not found.'], 404);
		}

		return $this->privateJson($detail);
	}

	#[Route('/rfqs/{id}/quote', name: 'api_admin_b2b_rfqs_quote', methods: ['POST'], requirements: ['id' => '\d+'])]
	#[IsGranted(B2bSiteVoter::MANAGE)]
	public function sendQuote(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->privateJson(['error' => 'Invalid JSON payload.'], 400);
		}
		$quotedPrices = [];
		if (is_array($data['quotedPrices'] ?? null)) {
			foreach ($data['quotedPrices'] as $itemId => $minor) {
				if (is_numeric($itemId) && is_int($minor)) {
					$quotedPrices[(int) $itemId] = $minor;
				}
			}
		}
		try {
			$validUntil = is_string($data['validUntil'] ?? null) ? new \DateTimeImmutable($data['validUntil']) : new \DateTimeImmutable('+30 days');
			$rfq = $this->rfqService->sendQuote(
				siteId: $siteId,
				rfqId: $id,
				sellerUserId: $this->requireAdminUserId(),
				quotedPricesByItemId: $quotedPrices,
				discountMinor: is_int($data['discountMinor'] ?? null) ? $data['discountMinor'] : 0,
				shippingMinor: is_int($data['shippingMinor'] ?? null) ? $data['shippingMinor'] : 0,
				taxMinor: is_int($data['taxMinor'] ?? null) ? $data['taxMinor'] : 0,
				validUntil: $validUntil,
				sellerNotes: is_string($data['sellerNotes'] ?? null) ? $data['sellerNotes'] : null,
			);
		} catch (\OutOfBoundsException) {
			return $this->privateJson(['error' => 'RFQ not found.'], 404);
		} catch (\DateMalformedStringException) {
			return $this->privateJson(['error' => 'validUntil must be a valid ISO-8601 timestamp.'], 422);
		} catch (\DomainException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 409);
		}

		return $this->privateJson($rfq->toArray(true));
	}

	#[Route('/rfqs/{id}/reject', name: 'api_admin_b2b_rfqs_reject', methods: ['POST'], requirements: ['id' => '\d+'])]
	#[IsGranted(B2bSiteVoter::MANAGE)]
	public function rejectRfq(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var B2bRfq|null $rfq */
		$rfq = $this->entityManager->getRepository(B2bRfq::class)->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (null === $rfq) {
			return $this->privateJson(['error' => 'RFQ not found.'], 404);
		}
		if (in_array($rfq->getState(), [B2bRfq::STATE_CONVERTED, B2bRfq::STATE_REJECTED, B2bRfq::STATE_CANCELLED], true)) {
			return $this->privateJson(['error' => sprintf('RFQ in state "%s" cannot be rejected.', $rfq->getState())], 409);
		}
		$rfq->setState(B2bRfq::STATE_REJECTED);
		$this->entityManager->flush();
		$this->auditRecorder->record('Rejected RFQ '.$rfq->getRfqNumber(), 'ecom_b2b_rfq_quoted', 'ecommerce_b2b_rfqs', $rfq->getId(), siteId: $siteId);

		return $this->privateJson($rfq->toArray(true));
	}

	#[Route('/rfqs/{id}/messages', name: 'api_admin_b2b_rfqs_message', methods: ['POST'], requirements: ['id' => '\d+'])]
	#[IsGranted(B2bSiteVoter::MANAGE)]
	public function postSellerMessage(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		$body = is_array($data) && is_string($data['body'] ?? null) ? trim($data['body']) : '';
		if ('' === $body) {
			return $this->privateJson(['error' => 'Message body is required.'], 422);
		}
		$isInternal = is_array($data) && is_bool($data['isInternal'] ?? null) && $data['isInternal'];
		try {
			$msg = $this->rfqService->addMessage($siteId, $id, $this->requireAdminUserId(), B2bRfqMessage::SIDE_SELLER, $body, $isInternal);
		} catch (\OutOfBoundsException) {
			return $this->privateJson(['error' => 'RFQ not found.'], 404);
		}

		return $this->privateJson($msg->toArray(), 201);
	}

	#[Route('/invoices', name: 'api_admin_b2b_invoices_list', methods: ['GET'])]
	#[IsGranted(B2bSiteVoter::FINANCE)]
	public function listInvoices(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<B2bInvoice> $rows */
		$rows = $this->entityManager->getRepository(B2bInvoice::class)->findBy(['siteId' => $siteId], ['dueAt' => 'ASC'], 200);

		return $this->privateJson(array_map(static fn (B2bInvoice $i): array => $i->toArray(), $rows));
	}

	#[Route('/invoices/{id}/payments', name: 'api_admin_b2b_invoices_record_payment', methods: ['POST'], requirements: ['id' => '\d+'])]
	#[IsGranted(B2bSiteVoter::FINANCE)]
	public function recordPayment(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_int($data['amountMinor'] ?? null) || !is_string($data['method'] ?? null) || !is_string($data['idempotencyKey'] ?? null)) {
			return $this->privateJson(['error' => 'amountMinor, method, and idempotencyKey are required.'], 422);
		}
		try {
			$res = $this->invoiceService->recordPayment(
				siteId: $siteId,
				invoiceId: $id,
				amountMinor: $data['amountMinor'],
				method: $data['method'],
				idempotencyKey: $data['idempotencyKey'],
				reference: is_string($data['reference'] ?? null) ? $data['reference'] : null,
				recordedByUserId: $this->requireAdminUserId(),
				notes: is_string($data['notes'] ?? null) ? $data['notes'] : null,
			);
		} catch (\OutOfBoundsException) {
			return $this->privateJson(['error' => 'Invoice not found.'], 404);
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 422);
		} catch (\DomainException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 409);
		}

		return $this->privateJson([
			'invoice' => $res['invoice']->toArray(),
			'payment' => $res['payment']->toArray(),
			'duplicate' => $res['duplicate'],
			'settled' => $res['settled'],
		], $res['duplicate'] ? 200 : 201);
	}

	#[Route('/invoices/{id}/void', name: 'api_admin_b2b_invoices_void', methods: ['POST'], requirements: ['id' => '\d+'])]
	#[IsGranted(B2bSiteVoter::FINANCE)]
	public function voidInvoice(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		$reason = is_array($data) && is_string($data['reason'] ?? null) ? $data['reason'] : null;
		try {
			$invoice = $this->invoiceService->voidInvoice($siteId, $id, $reason, $this->requireAdminUserId());
		} catch (\OutOfBoundsException) {
			return $this->privateJson(['error' => 'Invoice not found.'], 404);
		} catch (\DomainException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 409);
		}

		return $this->privateJson($invoice->toArray());
	}

	#[Route('/invoices/{id}/remind', name: 'api_admin_b2b_invoices_remind', methods: ['POST'], requirements: ['id' => '\d+'])]
	#[IsGranted(B2bSiteVoter::FINANCE)]
	public function remindInvoice(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var B2bInvoice|null $invoice */
		$invoice = $this->entityManager->getRepository(B2bInvoice::class)->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (null === $invoice) {
			return $this->privateJson(['error' => 'Invoice not found.'], 404);
		}
		if (in_array($invoice->getState(), [B2bInvoice::STATE_PAID, B2bInvoice::STATE_VOID], true)) {
			return $this->privateJson(['error' => 'Cannot send reminder for a paid or void invoice.'], 409);
		}
		/** @var B2bCompany|null $company */
		$company = $this->entityManager->getRepository(B2bCompany::class)->findOneBy(['id' => $invoice->getCompanyId(), 'siteId' => $siteId]);
		$email = $company?->getBillingEmail();
		if (null !== $email && '' !== $email) {
			$this->emailSender->send(
				B2bEmailSenderProvider::INVOICE_OVERDUE,
				$email,
				[
					'invoice_number' => $invoice->getInvoiceNumber(),
					'due_at' => $invoice->getDueAt()->format('Y-m-d'),
					'balance_formatted' => sprintf('%s %.2f', $invoice->getCurrencyCode(), $invoice->getBalanceMinor() / 100),
				],
				siteId: $siteId,
			);
		}
		$invoice->recordReminderSent(new \DateTimeImmutable());
		$this->entityManager->flush();
		$this->auditRecorder->record('Sent manual reminder for invoice '.$invoice->getInvoiceNumber(), 'ecom_b2b_invoice_reminded', 'ecommerce_b2b_invoices', $invoice->getId(), siteId: $siteId);

		return $this->privateJson(['sent' => null !== $email && '' !== $email, 'invoice' => $invoice->toArray()]);
	}

	#[Route('/invoices/{id}/download', name: 'api_admin_b2b_invoices_download', methods: ['GET'], requirements: ['id' => '\d+'])]
	#[IsGranted(B2bSiteVoter::FINANCE)]
	public function downloadInvoice(int $id): Response
	{
		$siteId = $this->requireSiteId();
		/** @var B2bInvoice|null $invoice */
		$invoice = $this->entityManager->getRepository(B2bInvoice::class)->findOneBy(['id' => $id, 'siteId' => $siteId]);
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

	/**
	 * @param array<string, mixed> $data
	 */
	private function applyCompanyFields(int $siteId, B2bCompany $company, array $data): ?string
	{
		if (isset($data['name']) && is_string($data['name'])) {
			$company->setName($data['name']);
		}
		if (array_key_exists('legalName', $data)) {
			$company->setLegalName(is_string($data['legalName']) ? $data['legalName'] : null);
		}
		if (array_key_exists('taxId', $data)) {
			$company->setTaxId(is_string($data['taxId']) ? $data['taxId'] : null);
		}
		if (array_key_exists('billingEmail', $data)) {
			$company->setBillingEmail(is_string($data['billingEmail']) ? $data['billingEmail'] : null);
		}
		if (isset($data['status']) && is_string($data['status'])) {
			$company->setStatus($data['status']);
		}
		if (array_key_exists('accountTypeId', $data)) {
			$atid = is_int($data['accountTypeId']) ? $data['accountTypeId'] : null;
			if (null !== $atid) {
				/** @var AccountType|null $type */
				$type = $this->entityManager->getRepository(AccountType::class)->findOneBy(['id' => $atid, 'siteId' => $siteId]);
				if (!$type instanceof AccountType || !$type->isB2bEligible()) {
					return 'Account type must exist on this site and have segment "b2b" or "any".';
				}
			}
			$company->setAccountTypeId($atid);
		}
		if (isset($data['paymentTermsDays']) && is_int($data['paymentTermsDays'])) {
			$company->setPaymentTermsDays($data['paymentTermsDays']);
		}
		if (isset($data['netTermsEnabled']) && is_bool($data['netTermsEnabled'])) {
			$company->setNetTermsEnabled($data['netTermsEnabled']);
		}
		if (isset($data['poRequired']) && is_bool($data['poRequired'])) {
			$company->setPoRequired($data['poRequired']);
		}
		if (isset($data['creditLimitMinor']) && is_int($data['creditLimitMinor'])) {
			$company->setCreditLimitMinor($data['creditLimitMinor']);
		}

		return null;
	}

	private function requireAdminUserId(): int
	{
		$user = $this->getUser();
		if (!$user instanceof User || null === $user->getId()) {
			throw $this->createAccessDeniedException('Authentication required.');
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

	private function reconcileCompanyGroupMemberships(int $siteId, B2bCompany $company): void
	{
		$companyId = $company->getId();
		if (null === $companyId) {
			return;
		}
		/** @var list<B2bCompanyMember> $members */
		$members = $this->entityManager->getRepository(B2bCompanyMember::class)->findBy([
			'siteId' => $siteId,
			'companyId' => $companyId,
		]);
		foreach ($members as $member) {
			$this->reconcileSingleMemberGroup($siteId, $company, $member);
		}
	}

	private function reconcileSingleMemberGroup(int $siteId, B2bCompany $company, B2bCompanyMember $member): void
	{
		$companyId = $company->getId();
		if (null === $companyId) {
			return;
		}
		$desired = [];
		if ($company->isActive() && $member->isActive() && null !== $company->getAccountTypeId()) {
			/** @var AccountType|null $type */
			$type = $this->entityManager->getRepository(AccountType::class)->findOneBy([
				'id' => $company->getAccountTypeId(),
				'siteId' => $siteId,
				'enabled' => true,
			]);
			if ($type instanceof AccountType && $type->isB2bEligible() && null !== $type->getUserGroupId()) {
				$desired[] = $type->getUserGroupId();
			}
		}
		$this->groupMembershipService->reconcileSourceMemberships(
			UserGroupMembershipService::b2bCompanySourceKey($companyId),
			$member->getUserId(),
			$desired,
			siteId: $siteId,
		);
	}

	/**
	 * @param array<string, mixed>|list<mixed> $data
	 */
	private function privateJson(array $data, int $status = Response::HTTP_OK): JsonResponse
	{
		$response = $this->json($data, $status);
		$response->headers->set('Cache-Control', 'private, no-store');
		$response->headers->set('X-Content-Type-Options', 'nosniff');

		return $response;
	}
}
