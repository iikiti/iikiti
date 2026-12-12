<?php

declare(strict_types=1);

namespace iikiti\CMS\Mail;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class EmailSenderRegistry
{
	/** @var array<string, EmailSenderDescriptor> */
	private array $descriptors = [];

	/**
	 * @param iterable<EmailSenderProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.mail.sender_provider')]
		iterable $providers = [],
	) {
		foreach ($providers as $provider) {
			foreach ($provider->getEmailSenders() as $descriptor) {
				if (isset($this->descriptors[$descriptor->key])) {
					throw new \LogicException(sprintf('Duplicate email sender key "%s" registered by "%s" (already registered by "%s").', $descriptor->key, $descriptor->ownerPlugin, $this->descriptors[$descriptor->key]->ownerPlugin));
				}
				$this->descriptors[$descriptor->key] = $descriptor;
			}
		}
	}

	public function get(string $key): EmailSenderDescriptor
	{
		if (!isset($this->descriptors[$key])) {
			throw new \InvalidArgumentException(sprintf('Unknown email sender key "%s".', $key));
		}

		return $this->descriptors[$key];
	}

	public function has(string $key): bool
	{
		return isset($this->descriptors[$key]);
	}

	/**
	 * @return list<EmailSenderDescriptor>
	 */
	public function all(): array
	{
		return array_values($this->descriptors);
	}
}
