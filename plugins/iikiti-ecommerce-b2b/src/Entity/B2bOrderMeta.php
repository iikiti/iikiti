<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_b2b_order_meta')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_b2b_order_meta_order', columns: ['site_id', 'order_id'])]
#[ORM\Index(name: 'idx_ecom_b2b_order_meta_company', columns: ['site_id', 'company_id', 'created_at'])]
#[ORM\Index(name: 'idx_ecom_b2b_order_meta_po', columns: ['site_id', 'po_number'])]
class B2bOrderMeta
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'order_id', type: Types::BIGINT)]
	private int $orderId;

	#[ORM\Column(name: 'company_id', type: Types::BIGINT)]
	private int $companyId;

	#[ORM\Column(name: 'ordered_by_user_id', type: Types::BIGINT)]
	private int $orderedByUserId;

	#[ORM\Column(name: 'approved_by_user_id', type: Types::BIGINT, nullable: true)]
	private ?int $approvedByUserId = null;

	#[ORM\Column(name: 'po_number', type: Types::STRING, length: 100, nullable: true)]
	private ?string $poNumber = null;

	#[ORM\Column(name: 'payment_terms_days', type: Types::INTEGER)]
	private int $paymentTermsDays = 0;

	#[ORM\Column(name: 'rfq_id', type: Types::BIGINT, nullable: true)]
	private ?int $rfqId = null;

	#[ORM\Column(name: 'approval_request_id', type: Types::BIGINT, nullable: true)]
	private ?int $approvalRequestId = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(
		int $siteId,
		int $orderId,
		int $companyId,
		int $orderedByUserId,
		?string $poNumber = null,
		int $paymentTermsDays = 0,
		?int $approvedByUserId = null,
		?int $rfqId = null,
		?int $approvalRequestId = null,
	) {
		$this->siteId = $siteId;
		$this->orderId = $orderId;
		$this->companyId = $companyId;
		$this->orderedByUserId = $orderedByUserId;
		$this->poNumber = null !== $poNumber && '' !== trim($poNumber) ? substr(trim($poNumber), 0, 100) : null;
		$this->paymentTermsDays = $paymentTermsDays;
		$this->approvedByUserId = $approvedByUserId;
		$this->rfqId = $rfqId;
		$this->approvalRequestId = $approvalRequestId;
		$this->createdAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getOrderId(): int
	{
		return $this->orderId;
	}

	public function getCompanyId(): int
	{
		return $this->companyId;
	}

	public function getOrderedByUserId(): int
	{
		return $this->orderedByUserId;
	}

	public function getApprovedByUserId(): ?int
	{
		return $this->approvedByUserId;
	}

	public function getPoNumber(): ?string
	{
		return $this->poNumber;
	}

	public function getPaymentTermsDays(): int
	{
		return $this->paymentTermsDays;
	}

	public function getRfqId(): ?int
	{
		return $this->rfqId;
	}

	public function getApprovalRequestId(): ?int
	{
		return $this->approvalRequestId;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}
}
