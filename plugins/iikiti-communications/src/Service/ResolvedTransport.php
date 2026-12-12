<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Service;

use iikiti\Extension\Communications\Entity\EmailTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;

final readonly class ResolvedTransport
{
	public function __construct(
		public TransportInterface $transport,
		public ?EmailTransport $entity = null,
	) {
	}
}
