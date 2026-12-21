<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_b2b_invoice_payments')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_b2b_inv_pay_idem', columns: ['site_id', 'idempotency_key'])]
#[ORM\Index(name: 'idx_ecom_b2b_inv_pay_invoice', columns: ['invoice_id', 'recorded_at'])]
class B2bInvoicePayment
{
	public const array ALLOWED_METHODS = ['ach', 'wire', 'check', 'card', 'manual', 'credit_memo'];

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'invoice_id', type: Types::BIGINT)]
	private int $invoiceId;

	#[ORM\Column(name: 'company_id', type: Types::BIGINT)]
	private int $companyId;

	#[ORM\Column(name: 'amount_minor', type: Types::BIGINT)]
	private int $amountMinor;

	#[ORM\Column(name: 'currency_code', type: Types::STRING, length: 3)]
	private string $currencyCode;

	#[ORM\Column(name: 'method', type: Types::STRING, length: 24)]
	private string $method;

	#[ORM\Column(name: 'reference', type: Types::STRING, length: 120, nullable: true)]
	private ?string $reference = null;

	#[ORM\Column(name: 'idempotency_key', type: Types::STRING, length: 128)]
	private string $idempotencyKey;

	#[ORM\Column(name: 'recorded_by_user_id', type: Types::BIGINT, nullable: true)]
	private ?int $recordedByUserId = null;

	#[ORM\Column(name: 'recorded_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $recordedAt;

	#[ORM\Column(name: 'notes', type: Types::TEXT, nullable: true)]
	private ?string $notes = null;

	public function __construct(
		int $siteId,
		int $invoiceId,
		int $companyId,
		int $amountMinor,
		string $currencyCode,
		string $method,
		string $idempotencyKey,
		?string $reference = null,
		?int $recordedByUserId = null,
		?string $notes = null,
	) {
		if ($amountMinor <= 0) {
			throw new \InvalidArgumentException('Payment amount_minor must be positive.');
		}
		$normalizedMethod = strtolower(trim($method));
		if (!in_array($normalizedMethod, self::ALLOWED_METHODS, true)) {
			throw new \InvalidArgumentException(sprintf('Invalid payment method "%s".', $method));
		}
		$this->siteId = $siteId;
		$this->invoiceId = $invoiceId;
		$this->companyId = $companyId;
		$this->amountMinor = $amountMinor;
		$this->currencyCode = strtoupper(trim($currencyCode));
		$this->method = $normalizedMethod;
		$this->idempotencyKey = substr(trim($idempotencyKey), 0, 128);
		$this->reference = null !== $reference && '' !== trim($reference) ? substr(trim($reference), 0, 120) : null;
		$this->recordedByUserId = $recordedByUserId;
		$this->notes = null !== $notes && '' !== trim($notes) ? trim($notes) : null;
		$this->recordedAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getInvoiceId(): int
	{
		return $this->invoiceId;
	}

	public function getCompanyId(): int
	{
		return $this->companyId;
	}

	public function getAmountMinor(): int
	{
		return $this->amountMinor;
	}

	public function getCurrencyCode(): string
	{
		return $this->currencyCode;
	}

	public function getMethod(): string
	{
		return $this->method;
	}

	public function getReference(): ?string
	{
		return $this->reference;
	}

	public function getIdempotencyKey(): string
	{
		return $this->idempotencyKey;
	}

	public function getRecordedByUserId(): ?int
	{
		return $this->recordedByUserId;
	}

	public function getRecordedAt(): \DateTimeImmutable
	{
		return $this->recordedAt;
	}

	public function getNotes(): ?string
	{
		return $this->notes;
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'invoiceId' => $this->invoiceId,
			'amountMinor' => $this->amountMinor,
			'currencyCode' => $this->currencyCode,
			'method' => $this->method,
			'reference' => $this->reference,
			'idempotencyKey' => $this->idempotencyKey,
			'recordedByUserId' => $this->recordedByUserId,
			'recordedAt' => $this->recordedAt->format(\DateTimeInterface::ATOM),
			'notes' => $this->notes,
		];
	}
}
