<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Transport;

use iikiti\Extension\Communications\Entity\EmailTransport;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;

/**
 * Adapts an EmailTransportProviderInterface into Symfony's AbstractTransport so
 * FailoverTransport works seamlessly without exposing TransportInterface to plugins.
 * Runs prepareMessage() on a cloned Email per candidate and reports the actual delivering entity.
 */
final class ProviderRelayTransport extends AbstractTransport
{
	/** @var (\Closure(EmailTransport): void)|null */
	private readonly ?\Closure $onDelivered;

	/**
	 * @param (callable(EmailTransport): void)|null $onDelivered
	 */
	public function __construct(
		private readonly EmailTransportProviderInterface $provider,
		private readonly EmailTransport $entity,
		?callable $onDelivered = null,
	) {
		parent::__construct();
		$this->onDelivered = null !== $onDelivered ? $onDelivered(...) : null;
	}

	public function __toString(): string
	{
		return sprintf('iikiti-relay://%s/%d', $this->provider->getKey(), (int) $this->entity->getId());
	}

	protected function doSend(SentMessage $message): void
	{
		$original = $message->getOriginalMessage();
		if (!$original instanceof Email) {
			throw new \InvalidArgumentException('ProviderRelayTransport requires a Symfony Mime Email instance.');
		}

		$outbound = clone $original;
		$this->provider->prepareMessage($outbound, $this->entity);

		$result = $this->provider->send($outbound, $this->entity);
		if (null !== $this->onDelivered) {
			($this->onDelivered)($this->entity);
		}
		if (null !== $result->providerMessageId && '' !== $result->providerMessageId) {
			$message->setMessageId($result->providerMessageId);
		}
	}
}
