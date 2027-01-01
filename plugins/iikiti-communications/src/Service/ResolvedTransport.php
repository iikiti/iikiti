<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Service;

use iikiti\Extension\Communications\Entity\EmailTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;

final class ResolvedTransport
{
	private ?EmailTransport $deliveredEntity = null;

	public function __construct(
		public readonly TransportInterface $transport,
		public readonly ?EmailTransport $entity = null,
	) {
	}

	public function markDelivered(EmailTransport $entity): void
	{
		$this->deliveredEntity = $entity;
	}

	public function resetDelivery(): void
	{
		$this->deliveredEntity = null;
	}

	public function getActualEntity(): ?EmailTransport
	{
		return $this->deliveredEntity ?? $this->entity;
	}
}
