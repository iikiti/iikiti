<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Payment;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommercePayments\Entity\PaymentMethodConfig;
use iikiti\Extension\EcommercePayments\Entity\PaymentTransaction;
use iikiti\Extension\EcommercePayments\Service\PaymentGatewayRegistry;
use iikiti\Extension\EcommercePayments\Service\PaymentService;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Entity\FormSubmission;
use iikiti\Extension\Forms\Service\FormSubmissionTokenService;

/**
 * Optional bridge between `iikiti-forms` and `iikiti-ecommerce-payments` for
 * direct donations, fees, and deposits without a cart/order.
 *
 * Security & concurrency invariants:
 * - Nullable DI + site-scoped activation check (fails closed).
 * - Per-intent cryptographic ownership token prevents sequential ID hijacking.
 * - External gateway confirmation runs OUTSIDE DB transactions (no FOR UPDATE over HTTP).
 * - Final single-use binding runs under PESSIMISTIC_WRITE + refresh() alongside
 *   optional FormSubmission persistence.
 */
final readonly class FormPaymentBridge
{
	public const int MAX_USER_AMOUNT_MINOR = 100_000_000;
	public const int MAX_IDEMPOTENCY_KEY_LEN = 80;

	public function __construct(
		private EntityManagerInterface $entityManager,
		private PluginActivationChecker $activationChecker,
		private AuditRecorder $auditRecorder,
		private ?PaymentGatewayRegistry $gatewayRegistry = null,
		private ?PaymentService $paymentService = null,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
		private ?FormSubmissionTokenService $tokens = null,
	) {
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function findPaymentField(FormDefinition $form): ?array
	{
		foreach ($form->getFieldsSchema() as $field) {
			if (($field['type'] ?? null) === 'payment') {
				return $field;
			}
		}

		return null;
	}

	/**
	 * Computes the authoritative server-side payment amount from the form definition
	 * and submitted field payload. Never trusts client-supplied totals for fixed or preset modes.
	 *
	 * @param array<string, mixed> $fieldDef
	 */
	public function resolveAuthoritativeAmount(array $fieldDef, mixed $rawValue): Money
	{
		$currency = strtoupper(is_string($fieldDef['currency'] ?? null) ? trim($fieldDef['currency']) : 'USD');
		if (1 !== preg_match('/^[A-Z]{3}$/', $currency)) {
			throw new \InvalidArgumentException('Invalid payment currency configuration.');
		}

		$mode = is_string($fieldDef['paymentMode'] ?? null) ? $fieldDef['paymentMode'] : 'fixed';

		if ('preset_options' === $mode) {
			$selectedId = is_array($rawValue) ?
				(is_string($rawValue['presetId'] ?? null) ? trim($rawValue['presetId']) : '') :
				(is_string($rawValue) ? trim($rawValue) : '');
			$presets = is_array($fieldDef['presets'] ?? null) ? $fieldDef['presets'] : [];
			foreach ($presets as $preset) {
				if (is_array($preset) && (string) ($preset['id'] ?? '') === $selectedId) {
					$minor = (int) ($preset['amountMinor'] ?? 0);
					if ($minor <= 0) {
						throw new \InvalidArgumentException('Configured payment preset amount must be positive.');
					}

					return new Money($minor, $currency);
				}
			}
			throw new \InvalidArgumentException('Selected payment option is invalid.');
		}

		if ('user_amount' === $mode) {
			$rawAmount = is_array($rawValue) ? ($rawValue['amountMinor'] ?? null) : $rawValue;
			if (!is_numeric($rawAmount)) {
				throw new \InvalidArgumentException('A valid payment amount is required.');
			}
			$amountMinor = (int) $rawAmount;
			$minMinor = is_numeric($fieldDef['minAmountMinor'] ?? null) ? max(1, (int) $fieldDef['minAmountMinor']) : 100;
			$maxMinor = is_numeric($fieldDef['maxAmountMinor'] ?? null) ?
				max($minMinor, (int) $fieldDef['maxAmountMinor']) :
				self::MAX_USER_AMOUNT_MINOR;
			if ($amountMinor < $minMinor || $amountMinor > $maxMinor) {
				throw new \InvalidArgumentException(sprintf('Payment amount must be between %d and %d minor units.', $minMinor, $maxMinor));
			}

			return new Money($amountMinor, $currency);
		}

		$fixedMinor = (int) ($fieldDef['amountMinor'] ?? 0);
		if ($fixedMinor <= 0) {
			throw new \InvalidArgumentException('Form fixed payment amount is not configured.');
		}

		return new Money($fixedMinor, $currency);
	}

	/**
	 * Creates (or idempotently returns) a pending PaymentTransaction and initializes a DirectPaymentSession.
	 *
	 * @param array<string, mixed> $normalizedPayload
	 *
	 * @return array<string, mixed>
	 */
	public function createPaymentIntent(
		FormDefinition $form,
		array $normalizedPayload,
		string $idempotencyKey,
		string $bootstrapJti = '',
	): array {
		$siteId = $form->getSiteId();
		$this->assertPaymentsAvailable($siteId);

		$fieldDef = $this->findPaymentField($form);
		if (null === $fieldDef) {
			throw new \InvalidArgumentException('This form does not contain a payment field.');
		}

		$fieldName = is_string($fieldDef['name'] ?? null) ? trim($fieldDef['name']) : 'payment';
		$gatewayCode = strtolower(trim(is_string($fieldDef['gatewayCode'] ?? null) ? $fieldDef['gatewayCode'] : 'stripe'));
		$config = $this->assertGatewayEnabled($siteId, $gatewayCode);

		$sessionDriver = $this->gatewayRegistry?->getDirectSession($gatewayCode);
		if (null === $sessionDriver) {
			throw new \DomainException(sprintf('Payment gateway "%s" does not support direct form payments.', $gatewayCode));
		}

		$amount = $this->resolveAuthoritativeAmount($fieldDef, $normalizedPayload[$fieldName] ?? null);
		$formId = (int) $form->getId();
		$safeKey = substr($idempotencyKey, 0, self::MAX_IDEMPOTENCY_KEY_LEN);
		if ('' === $safeKey) {
			$safeKey = bin2hex(random_bytes(16));
		}
		$fullIdempotencyKey = sprintf('form:%d:%s', $formId, $safeKey);
		$sourceRef = sprintf('form:%d:pending:%s', $formId, $safeKey);

		$txRepo = $this->entityManager->getRepository(PaymentTransaction::class);
		$existing = $txRepo->findOneBy(['siteId' => $siteId, 'idempotencyKey' => $fullIdempotencyKey]);
		if ($existing instanceof PaymentTransaction) {
			$existingAmount = $existing->getAmount();
			if (
				PaymentTransaction::STATE_PENDING !== $existing->getState() ||
				$existingAmount->amountMinor !== $amount->amountMinor ||
				strtoupper($existingAmount->currencyCode) !== strtoupper($amount->currencyCode) ||
				$existing->getGatewayCode() !== $gatewayCode ||
				$existing->getSourceReference() !== $sourceRef
			) {
				throw new \DomainException('This payment idempotency key has already been used for a different request.');
			}
			$tx = $existing;
		} else {
			$tx = PaymentTransaction::forSource(
				siteId: $siteId,
				sourceType: PaymentTransaction::SOURCE_FORM_SUBMISSION,
				sourceReference: $sourceRef,
				gatewayCode: $gatewayCode,
				idempotencyKey: $fullIdempotencyKey,
				amount: $amount,
			);
			try {
				$this->entityManager->persist($tx);
				$this->entityManager->flush();
			} catch (UniqueConstraintViolationException) {
				throw new \DomainException('Concurrent duplicate payment request rejected. Please retry.');
			}
		}

		$sessionResult = $sessionDriver->createSession($tx, [
			'capture_mode' => $config->getCaptureMode(),
			'form_slug' => $form->getSlug(),
		]);

		if ('failed' === $sessionResult->status) {
			$tx->setState(PaymentTransaction::STATE_FAILED);
			$this->entityManager->flush();
			$this->auditRecorder->record(
				summary: sprintf('Direct form payment intent failed for form %s', $form->getSlug()),
				action: 'form_payment_failed',
				objectType: 'ecommerce_payment_transactions',
				objectId: $tx->getId(),
				details: ['formId' => $formId, 'gateway' => $gatewayCode],
				siteId: $siteId,
				actorType: 'user',
			);

			throw new \DomainException($sessionResult->message ?? 'Unable to initialize payment session.');
		}

		if (null !== $sessionResult->gatewayReference) {
			$tx->setGatewayReference($sessionResult->gatewayReference);
			$this->entityManager->flush();
		}

		$this->auditRecorder->record(
			summary: sprintf('Created direct form payment intent #%d for form %s', (int) $tx->getId(), $form->getSlug()),
			action: 'form_payment_intent_created',
			objectType: 'ecommerce_payment_transactions',
			objectId: $tx->getId(),
			details: [
				'formId' => $formId,
				'gateway' => $gatewayCode,
				'amountMinor' => $amount->amountMinor,
				'currency' => $amount->currencyCode,
			],
			siteId: $siteId,
			actorType: 'user',
		);

		$response = [
			'transactionId' => (int) $tx->getId(),
			'gatewayCode' => $gatewayCode,
			'amountMinor' => $amount->amountMinor,
			'currencyCode' => $amount->currencyCode,
			'session' => $sessionResult->toClientArray(),
		];
		if (null !== $this->tokens) {
			$response['ownershipToken'] = $this->tokens->issuePaymentOwnershipToken(
				siteId: $siteId,
				formSlug: $form->getSlug(),
				transactionId: (int) $tx->getId(),
				bootstrapJti: $bootstrapJti,
			);
		}

		return $response;
	}

	/**
	 * Verifies payment ownership, server-side pricing, and gateway status (OUTSIDE the DB lock),
	 * then atomically binds the transaction single-use under PESSIMISTIC_WRITE + refresh()
	 * and optionally persists the FormSubmission inside the same DB transaction.
	 *
	 * @param array<string, mixed> $normalizedPayload
	 *
	 * @return array<string, mixed>
	 */
	public function verifyAndAttachPayment(
		FormDefinition $form,
		int $transactionId,
		array $normalizedPayload,
		string $submissionUuid,
		string $ownershipToken = '',
		?string $bootstrapJti = null,
		?FormSubmission $submissionToPersist = null,
	): array {
		$siteId = $form->getSiteId();
		$this->assertPaymentsAvailable($siteId);

		$fieldDef = $this->findPaymentField($form);
		if (null === $fieldDef) {
			throw new \InvalidArgumentException('This form does not contain a payment field.');
		}

		// Cryptographic ownership proof prevents hijacking sequential transaction IDs. Fail closed if unavailable.
		if (null === $this->tokens) {
			throw new \DomainException('Payment ownership verification is unavailable.');
		}
		if (!$this->tokens->verifyPaymentOwnershipToken($siteId, $form->getSlug(), $transactionId, $ownershipToken, $bootstrapJti)) {
			throw new \DomainException('Invalid or missing payment ownership token.');
		}

		$fieldName = is_string($fieldDef['name'] ?? null) ? trim($fieldDef['name']) : 'payment';
		$expectedGatewayCode = strtolower(trim(is_string($fieldDef['gatewayCode'] ?? null) ? $fieldDef['gatewayCode'] : 'stripe'));
		$expectedAmount = $this->resolveAuthoritativeAmount($fieldDef, $normalizedPayload[$fieldName] ?? null);
		$formId = (int) $form->getId();
		$expectedPrefix = sprintf('form:%d:pending:', $formId);

		// Phase 1: pre-check without holding a DB row lock during external gateway HTTP I/O.
		$preCheckTx = $this->entityManager->find(PaymentTransaction::class, $transactionId);
		if (!$preCheckTx instanceof PaymentTransaction) {
			throw new \InvalidArgumentException('Payment transaction not found.');
		}
		$this->assertTransactionMatchesForm($preCheckTx, $siteId, $expectedGatewayCode, $expectedPrefix, $expectedAmount);

		$sessionDriver = $this->gatewayRegistry?->getDirectSession($preCheckTx->getGatewayCode());
		if (null === $sessionDriver) {
			throw new \DomainException('Payment gateway direct session driver is unavailable.');
		}
		$confirm = $sessionDriver->confirmSession($preCheckTx);
		if (!in_array($confirm['status'], ['captured', 'authorized'], true)) {
			throw new \DomainException($confirm['message'] ?? 'Payment has not been completed.');
		}

		// Phase 2: short atomic lock + refresh to guarantee single-use binding with FormSubmission.
		/** @var PaymentTransaction $tx */
		$tx = $this->entityManager->wrapInTransaction(function () use ($transactionId, $siteId, $expectedGatewayCode, $expectedPrefix, $expectedAmount, $formId, $submissionUuid, $confirm, $submissionToPersist): PaymentTransaction {
			/** @var PaymentTransaction|null $locked */
			$locked = $this->entityManager->find(PaymentTransaction::class, $transactionId, LockMode::PESSIMISTIC_WRITE);
			if (!$locked instanceof PaymentTransaction) {
				throw new \InvalidArgumentException('Payment transaction not found.');
			}
			$this->entityManager->refresh($locked);
			$this->assertTransactionMatchesForm($locked, $siteId, $expectedGatewayCode, $expectedPrefix, $expectedAmount);

			$locked->setSourceReference(sprintf('form:%d:submission:%s', $formId, $submissionUuid));
			if (null !== $confirm['reference']) {
				$locked->setGatewayReference($confirm['reference']);
			}
			if (null !== $submissionToPersist) {
				$this->entityManager->persist($submissionToPersist);
			}
			$this->entityManager->flush();

			return $locked;
		});

		if (null !== $this->paymentService && PaymentTransaction::STATE_PENDING === $tx->getState()) {
			$tx = $this->paymentService->transition((int) $tx->getId(), 'authorize', 'user');
			if ('captured' === $confirm['status']) {
				$tx = $this->paymentService->transition((int) $tx->getId(), 'capture', 'user');
			}
		}

		$summary = [
			'transactionId' => (int) $tx->getId(),
			'gatewayCode' => $tx->getGatewayCode(),
			'gatewayReference' => $tx->getGatewayReference(),
			'amountMinor' => $tx->getAmount()->amountMinor,
			'currencyCode' => $tx->getAmount()->currencyCode,
			'state' => $tx->getState(),
			'confirmedAt' => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
		];

		$this->auditRecorder->record(
			summary: sprintf('Confirmed direct payment #%d for submission %s', (int) $tx->getId(), $submissionUuid),
			action: 'form_payment_confirmed',
			objectType: 'ecommerce_payment_transactions',
			objectId: $tx->getId(),
			details: [
				'formId' => $formId,
				'submissionUuid' => $submissionUuid,
				'state' => $tx->getState(),
				'amountMinor' => $summary['amountMinor'],
				'currencyCode' => $summary['currencyCode'],
			],
			siteId: $siteId,
			actorType: 'user',
		);

		$this->pipelineDispatcher?->dispatch(
			$siteId,
			'forms.payment_completed',
			[
				'form_id' => $formId,
				'form_slug' => $form->getSlug(),
				'submission_uuid' => $submissionUuid,
				'transaction_id' => $summary['transactionId'],
				'amount_minor' => $summary['amountMinor'],
				'currency_code' => $summary['currencyCode'],
				'state' => $summary['state'],
			],
		);

		return $summary;
	}

	private function assertTransactionMatchesForm(
		PaymentTransaction $tx,
		int $siteId,
		string $expectedGatewayCode,
		string $expectedPrefix,
		Money $expectedAmount,
	): void {
		if ($tx->getSiteId() !== $siteId || PaymentTransaction::SOURCE_FORM_SUBMISSION !== $tx->getSourceType()) {
			throw new \DomainException('Payment transaction does not belong to this form submission.');
		}
		if (PaymentTransaction::STATE_PENDING !== $tx->getState()) {
			throw new \DomainException('Payment transaction is not in a pending state.');
		}
		if ($tx->getGatewayCode() !== $expectedGatewayCode) {
			throw new \DomainException('Payment transaction gateway does not match this form.');
		}
		$rawRef = $tx->getSourceReference();
		$ref = null !== $rawRef ? $rawRef : '';
		if (!str_starts_with($ref, $expectedPrefix)) {
			throw new \DomainException('Payment transaction has already been used or belongs to another form.');
		}
		$txAmount = $tx->getAmount();
		if ($txAmount->amountMinor !== $expectedAmount->amountMinor || strtoupper($txAmount->currencyCode) !== strtoupper($expectedAmount->currencyCode)) {
			throw new \DomainException('Payment amount or currency does not match the submitted form selection.');
		}
	}

	private function assertPaymentsAvailable(int $siteId): void
	{
		if (null === $this->gatewayRegistry || null === $this->paymentService) {
			throw new \RuntimeException('Payments plugin is not active for this site.');
		}
		$site = $this->entityManager->find(Site::class, $siteId);
		$active = $site instanceof Site ?
			$this->activationChecker->isActiveForSite('iikiti-ecommerce-payments', $site) :
			$this->activationChecker->isActive('iikiti-ecommerce-payments');
		if (!$active) {
			throw new \RuntimeException('Payments plugin is not active for this site.');
		}
	}

	private function assertGatewayEnabled(int $siteId, string $gatewayCode): PaymentMethodConfig
	{
		$repo = $this->entityManager->getRepository(PaymentMethodConfig::class);
		$config = $repo->findOneBy(['siteId' => $siteId, 'gatewayCode' => $gatewayCode, 'enabled' => true]);
		if (!$config instanceof PaymentMethodConfig) {
			throw new \DomainException(sprintf('Payment gateway "%s" is not enabled for this site.', $gatewayCode));
		}

		return $config;
	}
}
