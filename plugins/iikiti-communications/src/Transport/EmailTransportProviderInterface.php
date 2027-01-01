<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Transport;

use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Service\CommunicationsSecretStore;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Mime\Email;

/**
 * Modular SPI contract for email relay providers.
 * Third-party plugins implement this (or extend the generic Abstract* base classes)
 * without importing Symfony's MailerInterface or TransportInterface.
 */
#[AutoconfigureTag('iikiti.communications.transport_provider')]
interface EmailTransportProviderInterface
{
	public function getKey(): string;

	public function getLabel(): string;

	/**
	 * Returns the owning plugin slug, or null for built-in providers shipped inside iikiti-communications.
	 */
	public function getPluginSlug(): ?string;

	public function getDescriptor(): EmailTransportProviderDescriptor;

	/**
	 * Validates non-secret configuration fields before persisting an EmailTransport.
	 *
	 * @param array<string, mixed> $config
	 *
	 * @throws \InvalidArgumentException
	 */
	public function validateConfig(array $config): void;

	/**
	 * Maps allowed API input secret keys to CommunicationsSecretStore key constants.
	 *
	 * @return array<string, string>
	 */
	public function getSecretKeys(): array;

	public function hasRequiredCredentials(EmailTransport $transport, CommunicationsSecretStore $secretStore): bool;

	/**
	 * Allows providers to attach provider-specific outbound headers prior to serialization/send.
	 */
	public function prepareMessage(Email $email, EmailTransport $transport): void;

	public function send(Email $email, EmailTransport $transport): EmailTransportSendResult;
}
