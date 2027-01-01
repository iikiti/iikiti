<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Transport\Builtin;

use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Service\CommunicationsSettings;
use iikiti\Extension\Communications\Transport\AbstractEmailTransportProvider;
use iikiti\Extension\Communications\Transport\EmailTransportFieldDescriptor;
use iikiti\Extension\Communications\Transport\EmailTransportProviderDescriptor;
use iikiti\Extension\Communications\Transport\EmailTransportSendResult;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\SendmailTransport;
use Symfony\Component\Mime\Email;

/**
 * Built-in generic default server mail provider.
 * Supports delegating to MAILER_DSN or a strictly allowlisted local MTA (Postfix/Exim/Sendmail).
 */
final class SystemMailTransportProvider extends AbstractEmailTransportProvider
{
	public const string KEY = 'system';

	/** @var list<string> */
	public const array ALLOWED_SENDMAIL_BINARIES = [
		'/usr/sbin/sendmail -bs',
		'/usr/sbin/sendmail -t -i',
	];

	public function __construct(
		private readonly CommunicationsSettings $settings,
		#[Autowire('%env(default::MAILER_DSN)%')]
		#[\SensitiveParameter]
		private readonly ?string $fallbackDsn = null,
		#[Autowire('%kernel.environment%')]
		private readonly string $environment = 'prod',
	) {
	}

	public function getKey(): string
	{
		return self::KEY;
	}

	public function getLabel(): string
	{
		return 'Default Server Mail';
	}

	public function getPluginSlug(): ?string
	{
		return null;
	}

	public function getDescriptor(): EmailTransportProviderDescriptor
	{
		return new EmailTransportProviderDescriptor(
			key: self::KEY,
			label: $this->getLabel(),
			description: 'Uses the server\'s configured MAILER_DSN or local Postfix/Exim/Sendmail MTA.',
			pluginSlug: null,
			authType: 'system',
			supportsWebhooks: false,
			configFields: [
				new EmailTransportFieldDescriptor('mode', 'Delivery Mode', 'select', required: true, default: 'dsn', options: [
					['value' => 'dsn', 'label' => 'Configured MAILER_DSN'],
					['value' => 'sendmail', 'label' => 'Local sendmail / Postfix / Exim'],
					['value' => 'native', 'label' => 'PHP native://default'],
				]),
				new EmailTransportFieldDescriptor('sendmailBinary', 'Sendmail Command', 'select', required: false, default: '/usr/sbin/sendmail -bs', options: [
					['value' => '/usr/sbin/sendmail -bs', 'label' => '/usr/sbin/sendmail -bs (SMTP mode)'],
					['value' => '/usr/sbin/sendmail -t -i', 'label' => '/usr/sbin/sendmail -t -i (pipe mode)'],
				], help: 'Requires application setting allowLocalSendmail enabled by a Global Admin.'),
			],
		);
	}

	public function validateConfig(array $config): void
	{
		$mode = is_string($config['mode'] ?? null) ? strtolower(trim($config['mode'])) : 'dsn';
		if (!in_array($mode, ['dsn', 'sendmail', 'native'], true)) {
			throw new \InvalidArgumentException(sprintf('Unsupported system mail mode "%s".', $mode));
		}

		if ('sendmail' === $mode) {
			$binary = is_string($config['sendmailBinary'] ?? null) && '' !== $config['sendmailBinary'] ?
				$config['sendmailBinary'] :
				'/usr/sbin/sendmail -bs';
			if (!in_array($binary, self::ALLOWED_SENDMAIL_BINARIES, true)) {
				throw new \InvalidArgumentException('Disallowed sendmail binary command.');
			}
		}

		if (in_array($mode, ['sendmail', 'native'], true) && !$this->settings->allowLocalSendmail()) {
			throw new \InvalidArgumentException('Local sendmail/native delivery is disabled by application policy (allowLocalSendmail).');
		}
	}

	public function send(Email $email, EmailTransport $transport): EmailTransportSendResult
	{
		$config = $transport->getConfig();
		$this->validateConfig($config);

		$mode = is_string($config['mode'] ?? null) ? strtolower(trim($config['mode'])) : 'dsn';
		$mailerTransport = match ($mode) {
			'sendmail' => new SendmailTransport(
				is_string($config['sendmailBinary'] ?? null) && '' !== $config['sendmailBinary'] ?
					$config['sendmailBinary'] :
					'/usr/sbin/sendmail -bs',
			),
			'native' => Transport::fromDsn('native://default'),
			default => $this->buildDsnTransport(),
		};

		$sent = $mailerTransport->send($email);
		$messageId = null !== $sent ? $sent->getMessageId() : self::getMessageIdHeader($email);

		return new EmailTransportSendResult($messageId);
	}

	private function buildDsnTransport(): Transport\TransportInterface
	{
		$dsn = null !== $this->fallbackDsn ? trim($this->fallbackDsn) : '';
		if ('' === $dsn || ('prod' === $this->environment && str_starts_with($dsn, 'null://'))) {
			throw new \RuntimeException('Default server MAILER_DSN is not configured for production delivery.');
		}

		return Transport::fromDsn('' !== $dsn ? $dsn : 'null://null');
	}
}
