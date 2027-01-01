<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Transport;

use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Transport\Builtin\SmtpTransportProvider;
use Symfony\Component\Mime\Email;

/**
 * Reusable base class for SMTP-backed preset providers.
 * Delegates validation, SSRF protection, TLS/auth configuration, and sending
 * directly to SmtpTransportProvider without importing TransportInterface.
 */
abstract class AbstractSmtpPresetTransportProvider extends AbstractEmailTransportProvider
{
	public function __construct(
		protected readonly SmtpTransportProvider $smtpProvider,
	) {
	}

	abstract protected function buildSmtpConfig(EmailTransport $transport): SmtpConnectionConfig;

	/**
	 * @param array<string, mixed> $config
	 */
	abstract protected function buildSmtpConfigFromArray(array $config): SmtpConnectionConfig;

	public function validateConfig(array $config): void
	{
		$this->smtpProvider->validateSmtpConfig($this->buildSmtpConfigFromArray($config));
	}

	public function send(Email $email, EmailTransport $transport): EmailTransportSendResult
	{
		return $this->smtpProvider->sendWithConfig($email, $this->buildSmtpConfig($transport));
	}
}
