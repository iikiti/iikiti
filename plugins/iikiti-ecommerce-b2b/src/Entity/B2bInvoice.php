<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_b2b_invoices')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_b2b_inv_site_number', columns: ['site_id', 'invoice_number'])]
#[ORM\UniqueConstraint(name: 'uniq_ecom_b2b_inv_site_order', columns: ['site_id', 'order_id'])]
#[ORM\Index(name: 'idx_ecom_b2b_inv_company_state', columns: ['site_id', 'company_id', 'state', 'due_at'])]
class B2bInvoice
{
	public const string STATE_DRAFT = 'draft';
	public const string STATE_ISSUED = 'issued';
	public const string STATE_PARTIALLY_PAID = 'partially_paid';
	public const string STATE_PAID = 'paid';
	public const string STATE_OVERDUE = 'overdue';
	public const string STATE_VOID = 'void';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'invoice_number', type: Types::STRING, length: 64)]
	private string $invoiceNumber;

	#[ORM\Column(name: 'order_id', type: Types::BIGINT)]
	private int $orderId;

	#[ORM\Column(name: 'company_id', type: Types::BIGINT)]
	private int $companyId;

	#[ORM\Column(name: 'po_number', type: Types::STRING, length: 100, nullable: true)]
	private ?string $poNumber = null;

	#[ORM\Column(name: 'currency_code', type: Types::STRING, length: 3)]
	private string $currencyCode = 'USD';

	#[ORM\Column(name: 'payment_terms_days', type: Types::INTEGER)]
	private int $paymentTermsDays = 30;

	#[ORM\Column(name: 'issued_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $issuedAt;

	#[ORM\Column(name: 'due_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $dueAt;

	#[ORM\Column(name: 'subtotal_minor', type: Types::BIGINT)]
	private int $subtotalMinor = 0;

	#[ORM\Column(name: 'discount_minor', type: Types::BIGINT)]
	private int $discountMinor = 0;

	#[ORM\Column(name: 'tax_minor', type: Types::BIGINT)]
	private int $taxMinor = 0;

	#[ORM\Column(name: 'shipping_minor', type: Types::BIGINT)]
	private int $shippingMinor = 0;

	#[ORM\Column(name: 'total_minor', type: Types::BIGINT)]
	private int $totalMinor = 0;

	#[ORM\Column(name: 'paid_minor', type: Types::BIGINT)]
	private int $paidMinor = 0;

	#[ORM\Column(name: 'balance_minor', type: Types::BIGINT)]
	private int $balanceMinor = 0;

	#[ORM\Column(name: 'state', type: Types::STRING, length: 24)]
	private string $state = self::STATE_ISSUED;

	#[ORM\Column(name: 'last_reminder_sent_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $lastReminderSentAt = null;

	#[ORM\Column(name: 'reminder_count', type: Types::INTEGER)]
	private int $reminderCount = 0;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int $siteId,
		string $invoiceNumber,
		int $orderId,
		int $companyId,
		?string $poNumber,
		string $currencyCode,
		int $paymentTermsDays,
		int $subtotalMinor,
		int $discountMinor,
		int $taxMinor,
		int $shippingMinor,
		int $totalMinor,
		\DateTimeImmutable $issuedAt,
	) {
		$this->siteId = $siteId;
		$this->invoiceNumber = trim($invoiceNumber);
		$this->orderId = $orderId;
		$this->companyId = $companyId;
		$this->poNumber = null !== $poNumber && '' !== trim($poNumber) ? substr(trim($poNumber), 0, 100) : null;
		$this->currencyCode = strtoupper(trim($currencyCode));
		$this->paymentTermsDays = max(0, $paymentTermsDays);
		$this->issuedAt = $issuedAt;
		$this->dueAt = $issuedAt->modify(sprintf('+%d days', $this->paymentTermsDays));
		$this->subtotalMinor = max(0, $subtotalMinor);
		$this->discountMinor = max(0, $discountMinor);
		$this->taxMinor = max(0, $taxMinor);
		$this->shippingMinor = max(0, $shippingMinor);
		$this->totalMinor = max(0, $totalMinor);
		$this->paidMinor = 0;
		$this->balanceMinor = $this->totalMinor;
		$now = new \DateTimeImmutable();
		$this->createdAt = $now;
		$this->updatedAt = $now;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getInvoiceNumber(): string
	{
		return $this->invoiceNumber;
	}

	public function getOrderId(): int
	{
		return $this->orderId;
	}

	public function getCompanyId(): int
	{
		return $this->companyId;
	}

	public function getPoNumber(): ?string
	{
		return $this->poNumber;
	}

	public function getCurrencyCode(): string
	{
		return $this->currencyCode;
	}

	public function getPaymentTermsDays(): int
	{
		return $this->paymentTermsDays;
	}

	public function getIssuedAt(): \DateTimeImmutable
	{
		return $this->issuedAt;
	}

	public function getDueAt(): \DateTimeImmutable
	{
		return $this->dueAt;
	}

	public function getSubtotalMinor(): int
	{
		return $this->subtotalMinor;
	}

	public function getDiscountMinor(): int
	{
		return $this->discountMinor;
	}

	public function getTaxMinor(): int
	{
		return $this->taxMinor;
	}

	public function getShippingMinor(): int
	{
		return $this->shippingMinor;
	}

	public function getTotalMinor(): int
	{
		return $this->totalMinor;
	}

	public function getPaidMinor(): int
	{
		return $this->paidMinor;
	}

	public function getBalanceMinor(): int
	{
		return $this->balanceMinor;
	}

	public function applyPayment(int $amountMinor): self
	{
		if ($amountMinor <= 0 || $amountMinor > $this->balanceMinor) {
			throw new \DomainException('Payment amount must be positive and cannot exceed remaining balance.');
		}
		$this->paidMinor += $amountMinor;
		$this->balanceMinor -= $amountMinor;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getState(): string
	{
		return $this->state;
	}

	public function setState(string $state): self
	{
		$this->state = $state;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}

	public function getLastReminderSentAt(): ?\DateTimeImmutable
	{
		return $this->lastReminderSentAt;
	}

	public function getReminderCount(): int
	{
		return $this->reminderCount;
	}

	public function recordReminderSent(\DateTimeImmutable $at): self
	{
		$this->lastReminderSentAt = $at;
		++$this->reminderCount;
		$this->updatedAt = $at;

		return $this;
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'invoiceNumber' => $this->invoiceNumber,
			'orderId' => $this->orderId,
			'companyId' => $this->companyId,
			'poNumber' => $this->poNumber,
			'currencyCode' => $this->currencyCode,
			'paymentTermsDays' => $this->paymentTermsDays,
			'issuedAt' => $this->issuedAt->format(\DateTimeInterface::ATOM),
			'dueAt' => $this->dueAt->format(\DateTimeInterface::ATOM),
			'subtotalMinor' => $this->subtotalMinor,
			'discountMinor' => $this->discountMinor,
			'taxMinor' => $this->taxMinor,
			'shippingMinor' => $this->shippingMinor,
			'totalMinor' => $this->totalMinor,
			'paidMinor' => $this->paidMinor,
			'balanceMinor' => $this->balanceMinor,
			'state' => $this->state,
			'reminderCount' => $this->reminderCount,
			'lastReminderSentAt' => $this->lastReminderSentAt?->format(\DateTimeInterface::ATOM),
		];
	}
}
