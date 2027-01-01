<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Transport\Builtin;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Service\CommunicationsSecretStore;
use iikiti\Extension\Communications\Service\CommunicationsSettings;
use iikiti\Extension\Communications\Transport\AbstractEmailTransportProvider;
use iikiti\Extension\Communications\Transport\EmailTransportFieldDescriptor;
use iikiti\Extension\Communications\Transport\EmailTransportProviderDescriptor;
use iikiti\Extension\Communications\Transport\EmailTransportSendResult;
use iikiti\Extension\Communications\Transport\SmtpConnectionConfig;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\Mailer\Transport\Smtp\Auth\CramMd5Authenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\LoginAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\PlainAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Email;

/**
 * Built-in generic SMTP / ESMTP relay provider.
 * Intentionally non-final so third-party SMTP preset providers can decorate or extend it directly.
 */
class SmtpTransportProvider extends AbstractEmailTransportProvider
{
	public const string KEY = 'smtp';

	public function __construct(
		private readonly CommunicationsSecretStore $secretStore,
		private readonly CommunicationsSettings $settings,
	) {
	}

	public function getKey(): string
	{
		return self::KEY;
	}

	public function getLabel(): string
	{
		return 'Generic SMTP';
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
			description: 'Send email through any SMTP/ESMTP server with custom host, port, encryption, and authentication.',
			pluginSlug: null,
			authType: 'smtp',
			supportsWebhooks: false,
			configFields: [
				new EmailTransportFieldDescriptor('host', 'SMTP Host', 'text', required: true, help: 'Hostname or IP address (e.g., smtp.example.com).'),
				new EmailTransportFieldDescriptor('port', 'Port', 'number', required: true, default: 587),
				new EmailTransportFieldDescriptor('encryption', 'Encryption', 'select', required: true, default: 'starttls', options: [
					['value' => 'starttls', 'label' => 'STARTTLS (recommended, port 587)'],
					['value' => 'smtps', 'label' => 'SMTPS / Implicit TLS (port 465)'],
					['value' => 'none', 'label' => 'None (unencrypted)'],
				]),
				new EmailTransportFieldDescriptor('authMode', 'Authentication Mode', 'select', required: true, default: 'auto', options: [
					['value' => 'auto', 'label' => 'Auto-negotiate'],
					['value' => 'login', 'label' => 'LOGIN'],
					['value' => 'plain', 'label' => 'PLAIN'],
					['value' => 'cram-md5', 'label' => 'CRAM-MD5'],
					['value' => 'none', 'label' => 'None (unauthenticated relay)'],
				]),
				new EmailTransportFieldDescriptor('username', 'Username', 'text', required: false),
				new EmailTransportFieldDescriptor('localDomain', 'EHLO Local Domain', 'text', required: false, help: 'Optional hostname sent in EHLO/HELO.'),
			],
			secretFields: [
				new EmailTransportFieldDescriptor('smtpPassword', 'SMTP Password', 'password', required: false, secret: true),
			],
		);
	}

	public function getSecretKeys(): array
	{
		return [
			'smtpPassword' => CommunicationsSecretStore::KEY_SMTP_PASSWORD,
		];
	}

	public function validateConfig(array $config): void
	{
		$this->validateSmtpConfig($this->configFromTransportArray($config, null));
	}

	public function validateSmtpConfig(SmtpConnectionConfig $config): void
	{
		$this->validateAndResolvePublicIp($config);
	}

	private function validateAndResolvePublicIp(SmtpConnectionConfig $config): ?string
	{
		$host = trim($config->host);
		if ('' === $host || !UriHelper::isValidHost($host)) {
			throw new \InvalidArgumentException('Invalid SMTP host.');
		}
		if ($config->port < 1 || $config->port > 65535) {
			throw new \InvalidArgumentException('SMTP port must be between 1 and 65535.');
		}
		if (!in_array($config->encryption, ['starttls', 'smtps', 'none'], true)) {
			throw new \InvalidArgumentException(sprintf('Unsupported SMTP encryption mode "%s".', $config->encryption));
		}
		if (!in_array($config->authMode, ['auto', 'login', 'plain', 'cram-md5', 'none'], true)) {
			throw new \InvalidArgumentException(sprintf('Unsupported SMTP auth mode "%s".', $config->authMode));
		}
		if (null !== $config->localDomain && '' !== trim($config->localDomain) && !UriHelper::isValidHost(trim($config->localDomain))) {
			throw new \InvalidArgumentException('Invalid SMTP localDomain hostname.');
		}

		if (!$this->settings->allowPrivateSmtpHosts()) {
			return $this->assertHostIsPublic($host);
		}

		return null;
	}

	public function send(Email $email, EmailTransport $transport): EmailTransportSendResult
	{
		$password = $this->secretStore->getString($transport, CommunicationsSecretStore::KEY_SMTP_PASSWORD);
		$config = $this->configFromTransportArray($transport->getConfig(), $password);

		return $this->sendWithConfig($email, $config);
	}

	public function sendWithConfig(Email $email, SmtpConnectionConfig $config): EmailTransportSendResult
	{
		$pinnedIp = $this->validateAndResolvePublicIp($config);
		$host = trim($config->host);

		$isImplicitTls = 'smtps' === $config->encryption;
		$authenticators = match ($config->authMode) {
			'login' => [new LoginAuthenticator()],
			'plain' => [new PlainAuthenticator()],
			'cram-md5' => [new CramMd5Authenticator()],
			'none' => [],
			default => null,
		};

		// Pin the validated public IP on SocketStream to prevent TOCTOU DNS rebinding,
		// while preserving original hostname in ssl.peer_name for SNI & cert verification.
		$stream = null;
		if (null !== $pinnedIp) {
			$stream = new SocketStream();
			$stream->setHost($pinnedIp);
			$stream->setPort($config->port);
			$stream->setTls($isImplicitTls);
			$stream->setStreamOptions([
				'ssl' => [
					'peer_name' => trim($host, '[]'),
					'verify_peer' => true,
					'verify_peer_name' => true,
				],
			]);
		}

		$transport = new EsmtpTransport(
			host: $pinnedIp ?? $host,
			port: $config->port,
			tls: $isImplicitTls,
			stream: $stream,
			authenticators: $authenticators,
		);
		if ('starttls' === $config->encryption) {
			$transport->setRequireTls(true);
		} elseif ('none' === $config->encryption) {
			// Explicitly disable opportunistic STARTTLS upgrade when unencrypted mode is chosen.
			$transport->setAutoTls(false);
		}
		if (null !== $config->localDomain && '' !== trim($config->localDomain)) {
			$transport->setLocalDomain(trim($config->localDomain));
		}
		if ('none' !== $config->authMode) {
			if (null !== $config->username && '' !== $config->username) {
				$transport->setUsername($config->username);
			}
			if (null !== $config->password) {
				$transport->setPassword($config->password);
			}
		}

		$sent = $transport->send($email);
		$messageId = null !== $sent ? $sent->getMessageId() : self::getMessageIdHeader($email);

		return new EmailTransportSendResult($messageId);
	}

	/**
	 * @param array<string, mixed> $config
	 */
	private function configFromTransportArray(array $config, #[\SensitiveParameter] ?string $password): SmtpConnectionConfig
	{
		$host = is_string($config['host'] ?? null) ? trim($config['host']) : '';
		$port = is_numeric($config['port'] ?? null) ? (int) $config['port'] : 587;

		// Preserve backward compatibility with legacy boolean `tls` config key.
		if (is_string($config['encryption'] ?? null) && '' !== $config['encryption']) {
			$encryption = strtolower(trim($config['encryption']));
		} elseif (array_key_exists('tls', $config)) {
			$encryption = (bool) $config['tls'] ? 'smtps' : 'starttls';
		} else {
			$encryption = 465 === $port ? 'smtps' : 'starttls';
		}

		$authMode = is_string($config['authMode'] ?? null) && '' !== $config['authMode'] ?
			strtolower(trim($config['authMode'])) :
			'auto';
		$username = is_string($config['username'] ?? null) && '' !== $config['username'] ? $config['username'] : null;
		$localDomain = is_string($config['localDomain'] ?? null) && '' !== trim($config['localDomain']) ? trim($config['localDomain']) : null;

		return new SmtpConnectionConfig(
			host: $host,
			port: $port,
			encryption: $encryption,
			authMode: $authMode,
			username: $username,
			password: $password,
			localDomain: $localDomain,
		);
	}

	private function assertHostIsPublic(string $host): ?string
	{
		if (self::isPrivateOrLoopbackHost($host)) {
			throw new \InvalidArgumentException('Private or loopback SMTP hosts are disallowed by application policy.');
		}
		$cleanHost = trim($host, '[]');
		if (false !== filter_var($cleanHost, FILTER_VALIDATE_IP)) {
			return null;
		}

		$resolvedIps = self::resolveHostIps($cleanHost);
		if ([] === $resolvedIps) {
			throw new \InvalidArgumentException('SMTP host could not be resolved.');
		}
		foreach ($resolvedIps as $ip) {
			if (self::isPrivateOrReservedIp($ip)) {
				throw new \InvalidArgumentException('SMTP host resolves to a private or reserved IP address.');
			}
		}

		return $resolvedIps[0];
	}

	public static function isPrivateOrLoopbackHost(string $host): bool
	{
		$lower = strtolower(trim($host, '[]'));
		if ('localhost' === $lower || str_ends_with($lower, '.localhost') || str_ends_with($lower, '.local') || str_ends_with($lower, '.internal')) {
			return true;
		}
		if (false !== filter_var($lower, FILTER_VALIDATE_IP)) {
			return self::isPrivateOrReservedIp($lower);
		}

		return false;
	}

	public static function isPrivateOrReservedIp(string $ip): bool
	{
		$normalized = strtolower(trim($ip, '[]'));
		$packed = @inet_pton($normalized);
		if (false === $packed) {
			return true;
		}

		// Extract embedded IPv4 from IPv4-mapped IPv6 (::ffff:0:0/96, including hex/expanded forms)
		// and NAT64 well-known prefix (64:ff9b::/96).
		if (16 === strlen($packed)) {
			$prefix12 = substr($packed, 0, 12);
			$ipv4MappedPrefix = "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff";
			$nat64Prefix = "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00";
			if ($prefix12 === $ipv4MappedPrefix || $prefix12 === $nat64Prefix) {
				$v4 = inet_ntop(substr($packed, 12, 4));
				if (false === $v4) {
					return true;
				}
				$normalized = $v4;
			}
		}

		if (false === filter_var($normalized, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
			return true;
		}

		return IpUtils::checkIp($normalized, ['100.64.0.0/10', '64:ff9b::/96', ...IpUtils::PRIVATE_SUBNETS]);
	}

	/**
	 * @return list<string>
	 */
	private static function resolveHostIps(string $host): array
	{
		$ips = [];
		$records = @dns_get_record($host, DNS_A | DNS_AAAA);
		if (is_array($records)) {
			foreach ($records as $record) {
				if (is_string($record['ip'] ?? null)) {
					$ips[] = $record['ip'];
				}
				if (is_string($record['ipv6'] ?? null)) {
					$ips[] = $record['ipv6'];
				}
			}
		}
		if ([] === $ips) {
			$v4 = @gethostbynamel($host);
			if (is_array($v4)) {
				$ips = $v4;
			}
		}

		return array_values(array_unique($ips));
	}
}
