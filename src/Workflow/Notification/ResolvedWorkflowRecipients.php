<?php

declare(strict_types=1);

namespace iikiti\CMS\Workflow\Notification;

use Symfony\Component\Mime\Address;

final readonly class ResolvedWorkflowRecipients
{
	/**
	 * @param list<Address> $addresses
	 * @param list<int>     $userIds
	 */
	public function __construct(
		public array $addresses,
		public bool $truncated,
		public int $totalMatched,
		public array $userIds = [],
	) {
	}
}
