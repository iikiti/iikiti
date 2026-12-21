<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\Extension\EcommerceB2b\Entity\B2bApplication;
use iikiti\Extension\EcommerceB2b\Entity\B2bCompany;
use iikiti\Extension\EcommerceB2b\Entity\B2bCompanyMember;
use iikiti\Extension\EcommercePromotions\Entity\AccountType;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Handles B2B/Wholesaler self-registration applications and admin review/provisioning.
 */
final readonly class B2bApplicationService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private AuditRecorder $auditRecorder,
		private UserGroupMembershipService $groupMembershipService,
		#[Target('ecommerce_b2b_application')]
		private ?WorkflowInterface $applicationWorkflow = null,
	) {
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public function submit(int $siteId, ?int $applicantUserId, array $data): B2bApplication
	{
		$companyName = is_string($data['companyName'] ?? null) ? trim($data['companyName']) : '';
		$contactName = is_string($data['contactName'] ?? null) ? trim($data['contactName']) : '';
		$contactEmail = is_string($data['contactEmail'] ?? null) ? strtolower(trim($data['contactEmail'])) : '';
		if ('' === $companyName || '' === $contactName || false === filter_var($contactEmail, FILTER_VALIDATE_EMAIL)) {
			throw new \InvalidArgumentException('companyName, contactName, and a valid contactEmail are required.');
		}

		$app = new B2bApplication($siteId, $companyName, $contactName, $contactEmail, $applicantUserId);
		$app->setPhone(is_string($data['phone'] ?? null) ? $data['phone'] : null);
		$app->setTaxId(is_string($data['taxId'] ?? null) ? $data['taxId'] : null);
		$app->setBusinessType(is_string($data['businessType'] ?? null) ? $data['businessType'] : null);
		$app->setNotes(is_string($data['notes'] ?? null) ? $data['notes'] : null);
		if (is_int($data['requestedAccountTypeId'] ?? null) && $data['requestedAccountTypeId'] > 0) {
			/** @var AccountType|null $type */
			$type = $this->entityManager->getRepository(AccountType::class)->findOneBy([
				'id' => $data['requestedAccountTypeId'],
				'siteId' => $siteId,
				'enabled' => true,
				'selectableOnApplication' => true,
			]);
			if (!$type instanceof AccountType || !$type->isB2bEligible()) {
				throw new \InvalidArgumentException('Requested account type is not available for B2B applications.');
			}
			$app->setRequestedAccountTypeId($type->getId());
		}

		$this->entityManager->persist($app);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Submitted B2B application for "%s"', $companyName),
			action: 'ecom_b2b_app_submitted',
			objectType: 'ecommerce_b2b_applications',
			objectId: $app->getId(),
			actorType: null !== $applicantUserId ? 'user' : 'anonymous',
			siteId: $siteId,
		);

		return $app;
	}

	/**
	 * @param array<string, mixed> $options
	 *
	 * @return array{application: B2bApplication, company: B2bCompany}
	 */
	public function approve(int $siteId, int $applicationId, int $reviewerUserId, array $options = []): array
	{
		$result = $this->entityManager->wrapInTransaction(function () use ($siteId, $applicationId, $reviewerUserId, $options): array {
			/** @var B2bApplication|null $app */
			$app = $this->entityManager->find(B2bApplication::class, $applicationId, LockMode::PESSIMISTIC_WRITE);
			if (!$app instanceof B2bApplication || $app->getSiteId() !== $siteId) {
				throw new \OutOfBoundsException('Application not found.');
			}
			if (!in_array($app->getState(), [B2bApplication::STATE_SUBMITTED, B2bApplication::STATE_UNDER_REVIEW], true)) {
				throw new \DomainException(sprintf('Application in state "%s" cannot be approved.', $app->getState()));
			}

			$accountTypeId = is_int($options['accountTypeId'] ?? null) ? $options['accountTypeId'] : $app->getRequestedAccountTypeId();
			$accountType = null;
			if (null !== $accountTypeId) {
				/** @var AccountType|null $type */
				$type = $this->entityManager->getRepository(AccountType::class)->findOneBy([
					'id' => $accountTypeId,
					'siteId' => $siteId,
				]);
				if (!$type instanceof AccountType || !$type->isB2bEligible()) {
					throw new \InvalidArgumentException('Account type must belong to this site and be B2B-eligible (segment b2b or any).');
				}
				$accountType = $type;
			}

			$rawSlug = preg_replace('/[^a-z0-9]+/', '-', strtolower($app->getCompanyName()));
			$code = trim(is_string($rawSlug) ? $rawSlug : 'company', '-');
			$code = substr('' !== $code ? $code : 'company', 0, 52).'-'.($app->getId() ?? random_int(100, 999));

			$company = new B2bCompany(
				siteId: $siteId,
				name: $app->getCompanyName(),
				code: $code,
				currencyCode: is_string($options['currencyCode'] ?? null) ? $options['currencyCode'] : 'USD',
			);
			$company->setTaxId($app->getTaxId());
			$company->setBillingEmail($app->getContactEmail());
			$company->setAccountTypeId($accountType?->getId());
			$company->setNetTermsEnabled(is_bool($options['netTermsEnabled'] ?? null) && $options['netTermsEnabled']);
			$company->setPoRequired(is_bool($options['poRequired'] ?? null) && $options['poRequired']);
			if (is_int($options['paymentTermsDays'] ?? null)) {
				$company->setPaymentTermsDays($options['paymentTermsDays']);
			}
			if (is_int($options['creditLimitMinor'] ?? null)) {
				$company->setCreditLimitMinor($options['creditLimitMinor']);
			}
			$this->entityManager->persist($company);
			$this->entityManager->flush();

			$applicantUserId = $app->getApplicantUserId();
			if (null !== $applicantUserId && $applicantUserId > 0) {
				$member = new B2bCompanyMember($siteId, (int) $company->getId(), $applicantUserId, B2bCompanyMember::ROLE_ADMIN);
				$this->entityManager->persist($member);
				if (null !== $accountType && null !== $accountType->getUserGroupId()) {
					$this->groupMembershipService->reconcileSourceMemberships(
						UserGroupMembershipService::b2bCompanySourceKey((int) $company->getId()),
						$applicantUserId,
						[$accountType->getUserGroupId()],
						siteId: $siteId,
					);
				}
			}

			$app->setReviewedByUserId($reviewerUserId);
			$app->setReviewNote(is_string($options['reviewNote'] ?? null) ? $options['reviewNote'] : null);
			$app->setCreatedCompanyId($company->getId());
			if (null !== $this->applicationWorkflow && $this->applicationWorkflow->can($app, 'approve')) {
				$this->applicationWorkflow->apply($app, 'approve');
			} else {
				$app->setState(B2bApplication::STATE_APPROVED);
			}
			$this->entityManager->flush();

			return ['application' => $app, 'company' => $company];
		});

		$this->auditRecorder->record(
			summary: sprintf('Approved B2B application #%d -> company %s', $applicationId, $result['company']->getCode()),
			action: 'ecom_b2b_app_reviewed',
			objectType: 'ecommerce_b2b_applications',
			objectId: $applicationId,
			siteId: $siteId,
		);

		return $result;
	}

	public function reject(int $siteId, int $applicationId, int $reviewerUserId, ?string $reviewNote = null): B2bApplication
	{
		$app = $this->entityManager->wrapInTransaction(function () use ($siteId, $applicationId, $reviewerUserId, $reviewNote): B2bApplication {
			/** @var B2bApplication|null $entity */
			$entity = $this->entityManager->find(B2bApplication::class, $applicationId, LockMode::PESSIMISTIC_WRITE);
			if (!$entity instanceof B2bApplication || $entity->getSiteId() !== $siteId) {
				throw new \OutOfBoundsException('Application not found.');
			}
			if (!in_array($entity->getState(), [B2bApplication::STATE_SUBMITTED, B2bApplication::STATE_UNDER_REVIEW], true)) {
				throw new \DomainException(sprintf('Application in state "%s" cannot be rejected.', $entity->getState()));
			}
			$entity->setReviewedByUserId($reviewerUserId)->setReviewNote($reviewNote);
			if (null !== $this->applicationWorkflow && $this->applicationWorkflow->can($entity, 'reject')) {
				$this->applicationWorkflow->apply($entity, 'reject');
			} else {
				$entity->setState(B2bApplication::STATE_REJECTED);
			}
			$this->entityManager->flush();

			return $entity;
		});

		$this->auditRecorder->record(
			summary: sprintf('Rejected B2B application #%d', $applicationId),
			action: 'ecom_b2b_app_reviewed',
			objectType: 'ecommerce_b2b_applications',
			objectId: $applicationId,
			siteId: $siteId,
		);

		return $app;
	}
}
