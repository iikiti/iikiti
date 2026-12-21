<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_b2b_sequences')]
class B2bSequence
{
	public const string KEY_RFQ = 'rfq';
	public const string KEY_INVOICE = 'invoice';

	#[ORM\Id]
	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Id]
	#[ORM\Column(name: 'sequence_key', type: Types::STRING, length: 32)]
	private string $sequenceKey;

	#[ORM\Column(name: 'next_value', type: Types::BIGINT)]
	private int $nextValue = 1000;

	public function __construct(int $siteId, string $sequenceKey, int $nextValue = 1000)
	{
		$this->siteId = $siteId;
		$this->sequenceKey = $sequenceKey;
		$this->nextValue = $nextValue;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getSequenceKey(): string
	{
		return $this->sequenceKey;
	}

	public function getNextValue(): int
	{
		return $this->nextValue;
	}

	public function increment(): int
	{
		$current = $this->nextValue;
		++$this->nextValue;

		return $current;
	}
}
