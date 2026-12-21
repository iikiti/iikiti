<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\Extension\EcommerceB2b\Entity\B2bSequence;

/**
 * Allocates race-free, site-scoped sequential numbers from `ecommerce_b2b_sequences`
 * using atomic PostgreSQL upsert so B2B numbering never contends with `ecommerce_store_settings`.
 */
final readonly class B2bSequenceAllocator
{
	public function __construct(
		private Connection $connection,
	) {
	}

	public function nextRfqNumber(int $siteId): string
	{
		return 'RFQ-'.$this->allocate($siteId, B2bSequence::KEY_RFQ);
	}

	public function nextInvoiceNumber(int $siteId): string
	{
		return 'B2B-INV-'.$this->allocate($siteId, B2bSequence::KEY_INVOICE);
	}

	private function allocate(int $siteId, string $sequenceKey): int
	{
		$q = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		// Step 6 of Global Lock Ordering Invariant: atomic INSERT ... ON CONFLICT DO UPDATE RETURNING.
		$val = $this->connection->fetchOne(
			sprintf(
				'INSERT INTO %s.ecommerce_b2b_sequences (site_id, sequence_key, next_value) VALUES (:siteId, :key, 1001) ON CONFLICT (site_id, sequence_key) DO UPDATE SET next_value = %s.ecommerce_b2b_sequences.next_value + 1 RETURNING next_value - 1',
				$q,
				$q,
			),
			['siteId' => $siteId, 'key' => $sequenceKey],
		);

		return (int) $val;
	}
}
