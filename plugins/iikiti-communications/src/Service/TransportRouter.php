<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Service;

use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Repository\EmailTransportRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Bridge\Amazon\Transport\SesTransportFactory;
use Symfony\Component\Mailer\Bridge\Postmark\Transport\PostmarkTransportFactory;
use Symfony\Component\Mailer\Bridge\Resend\Transport\ResendTransportFactory;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\FailoverTransport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

final class TransportRouter implements ResetInterface
{
	/** @var array<string, ResolvedTransport> */
	private array $cache = [];

	private readonly HttpClientInterface $scopedClient;

	public function __construct(
		private readonly EmailTransportRepository $transportRepository,
		private readonly CommunicationsSecretStore $secretStore,
		private readonly CommunicationsSettings $settings,
		HttpClientInterface $httpClient,
		#[Autowire('%env(default::MAILER_DSN)%')]
		#[\SensitiveParameter]
		private readonly ?string $fallbackDsn = null,
	) {
		$this->scopedClient = $httpClient->withOptions([
			'timeout' => 10.0,
			'max_duration' => 20.0,
			'max_redirects' => 0,
		]);
	}

	public function resolve(int $siteId, EmailCategory $category): ResolvedTransport
	{
		$cacheKey = $siteId.':'.$category->value;
		if (isset($this->cache[$cacheKey])) {
			return $this->cache[$cacheKey];
		}

		$candidates = $this->findCandidates($siteId, $category->value);
		if ([] === $candidates && $siteId > 0) {
			$candidates = $this->findCandidates(0, $category->value);
		}

		if ([] === $candidates) {
			$dsn = (null !== $this->fallbackDsn && '' !== trim($this->fallbackDsn)) ? $this->fallbackDsn : 'null://null';

			return $this->cache[$cacheKey] = new ResolvedTransport(Transport::fromDsn($dsn), null);
		}

		$built = [];
		foreach (array_slice($candidates, 0, 2) as $entity) {
			$built[] = $this->buildTransport($entity);
		}

		$transport = count($built) > 1 ? new FailoverTransport($built) : $built[0];

		return $this->cache[$cacheKey] = new ResolvedTransport($transport, $candidates[0]);
	}

	public function buildTransport(EmailTransport $entity): TransportInterface
	{
		$config = $entity->getConfig();

		return match ($entity->getProvider()) {
			EmailTransport::PROVIDER_SES => $this->buildSes($entity, $config),
			EmailTransport::PROVIDER_POSTMARK => $this->buildPostmark($entity),
			EmailTransport::PROVIDER_RESEND => $this->buildResend($entity),
			EmailTransport::PROVIDER_SMTP => $this->buildSmtp($entity, $config),
			default => throw new \InvalidArgumentException(sprintf('Unsupported transport provider "%s".', $entity->getProvider())),
		};
	}

	public function reset(): void
	{
		$this->cache = [];
	}

	/**
	 * @return list<EmailTransport>
	 */
	private function findCandidates(int $siteId, string $category): array
	{
		$all = $this->transportRepository->findBy(
			['site' => $siteId, 'enabled' => true],
			['priority' => 'ASC'],
			null,
			null,
			['filterBySite' => false, 'filterByPublished' => false],
		);

		$matched = [];
		foreach ($all as $transport) {
			$cats = $transport->getCategories();
			if ([] === $cats || in_array($category, $cats, true)) {
				$matched[] = $transport;
			}
		}

		return $matched;
	}

	/**
	 * @param array<string, mixed> $config
	 */
	private function buildSes(EmailTransport $entity, array $config): TransportInterface
	{
		$accessKey = $this->secretStore->getString($entity, CommunicationsSecretStore::KEY_AWS_ACCESS_KEY_ID) ??
			throw new \RuntimeException('Missing SES access key secret.');
		$secretKey = $this->secretStore->getString($entity, CommunicationsSecretStore::KEY_AWS_SECRET_ACCESS_KEY) ??
			throw new \RuntimeException('Missing SES secret key.');
		$region = is_string($config['region'] ?? null) && '' !== $config['region'] ? trim($config['region']) : 'us-east-1';
		if (1 !== preg_match('/^[a-z]{2}(-[a-z]+)+-\d$/', $region)) {
			throw new \InvalidArgumentException(sprintf('Invalid AWS SES region "%s".', $region));
		}

		$factory = new SesTransportFactory(null, $this->scopedClient);

		return $factory->create(new Dsn('ses+api', 'default', $accessKey, $secretKey, null, ['region' => $region]));
	}

	private function buildPostmark(EmailTransport $entity): TransportInterface
	{
		$apiKey = $this->secretStore->getString($entity, CommunicationsSecretStore::KEY_API_KEY) ??
			throw new \RuntimeException('Missing Postmark API key secret.');

		$factory = new PostmarkTransportFactory(null, $this->scopedClient);

		return $factory->create(new Dsn('postmark+api', 'default', $apiKey));
	}

	private function buildResend(EmailTransport $entity): TransportInterface
	{
		$apiKey = $this->secretStore->getString($entity, CommunicationsSecretStore::KEY_API_KEY) ??
			throw new \RuntimeException('Missing Resend API key secret.');

		$factory = new ResendTransportFactory(null, $this->scopedClient);

		return $factory->create(new Dsn('resend+api', 'default', $apiKey));
	}

	/**
	 * @param array<string, mixed> $config
	 */
	private function buildSmtp(EmailTransport $entity, array $config): TransportInterface
	{
		$host = is_string($config['host'] ?? null) ? trim($config['host']) : '';
		if ('' === $host || !UriHelper::isValidHost($host)) {
			throw new \InvalidArgumentException('Invalid SMTP host.');
		}
		if (!$this->settings->allowPrivateSmtpHosts()) {
			if (self::isPrivateOrLoopbackHost($host)) {
				throw new \InvalidArgumentException('Private or loopback SMTP hosts are disallowed by application policy.');
			}
			$cleanHost = trim($host, '[]');
			if (false === filter_var($cleanHost, FILTER_VALIDATE_IP)) {
				$resolvedIps = self::resolveHostIps($cleanHost);
				if ([] === $resolvedIps) {
					throw new \InvalidArgumentException('SMTP host could not be resolved.');
				}
				foreach ($resolvedIps as $ip) {
					if (self::isPrivateOrReservedIp($ip)) {
						throw new \InvalidArgumentException('SMTP host resolves to a private or reserved IP address.');
					}
				}
			}
		}

		$port = is_int($config['port'] ?? null) ? $config['port'] : 587;
		$tls = (bool) ($config['tls'] ?? (465 === $port));
		$transport = new EsmtpTransport($host, $port, $tls);

		$username = is_string($config['username'] ?? null) ? $config['username'] : null;
		$password = $this->secretStore->getString($entity, CommunicationsSecretStore::KEY_SMTP_PASSWORD);
		if (null !== $username && '' !== $username) {
			$transport->setUsername($username);
		}
		if (null !== $password) {
			$transport->setPassword($password);
		}

		return $transport;
	}

	private static function isPrivateOrLoopbackHost(string $host): bool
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

	private static function isPrivateOrReservedIp(string $ip): bool
	{
		$normalized = strtolower(trim($ip, '[]'));
		if (str_starts_with($normalized, '::ffff:')) {
			$mapped = substr($normalized, 7);
			if (false !== filter_var($mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
				$normalized = $mapped;
			}
		}
		if (false === filter_var($normalized, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
			return true;
		}

		return \Symfony\Component\HttpFoundation\IpUtils::checkIp($normalized, ['100.64.0.0/10', ...\Symfony\Component\HttpFoundation\IpUtils::PRIVATE_SUBNETS]);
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
