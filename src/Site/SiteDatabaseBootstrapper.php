<?php

declare(strict_types=1);

namespace iikiti\CMS\Site;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use iikiti\CMS\ControlPlane\Entity\SiteDatabaseConfig;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Doctrine\SitePartitionManager;
use iikiti\CMS\Doctrine\SiteTableRegistry;
use iikiti\CMS\Runtime\RuntimeModeContext;
use iikiti\CMS\Secrets\SecretsKeyring;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Opens bounded, SSRF-guarded transient DBAL connections to per-site PostgreSQL
 * databases to test connectivity, bootstrap `site_{id}_*` schemas (with NO
 * `site_id` column), and tear down site tables on confirmed deletion.
 */
final class SiteDatabaseBootstrapper
{
	/** @var list<string> */
	private const array BLOCKED_CIDRS = [
		'127.0.0.0/8',
		'::1/128',
		'169.254.0.0/16',
		'fe80::/10',
		'10.0.0.0/8',
		'172.16.0.0/12',
		'192.168.0.0/16',
		'fc00::/7',
		'0.0.0.0/8',
	];

	/** @var (\Closure(string): list<string>)|null */
	private readonly ?\Closure $dnsResolver;

	/**
	 * @param (callable(string): list<string>)|null $dnsResolver
	 */
	public function __construct(
		private readonly RuntimeModeContext $runtimeMode,
		private readonly ObjectLookupViewBuilder $viewBuilder,
		private readonly SecretsKeyring $secretsKeyring,
		?callable $dnsResolver = null,
	) {
		$this->dnsResolver = null !== $dnsResolver ? \Closure::fromCallable($dnsResolver) : null;
	}

	/** @return array{keyId: ?string, encrypted: ?string} */
	public function encryptPassword(int $siteId, #[\SensitiveParameter] ?string $password): array
	{
		if (null === $password || '' === $password) {
			return ['keyId' => null, 'encrypted' => null];
		}

		$keyId = $this->secretsKeyring->getActiveKeyId();
		$encrypted = $this->secretsKeyring->wrap($password, self::associatedData($siteId));

		return ['keyId' => $keyId, 'encrypted' => $encrypted];
	}

	public function decryptPassword(SiteDatabaseConfig $config): ?string
	{
		$keyId = $config->getPasswordKeyId();
		$encrypted = $config->getPasswordEncrypted();
		if (null === $keyId || null === $encrypted || '' === $encrypted) {
			return null;
		}

		return $this->secretsKeyring->unwrap($keyId, $encrypted, self::associatedData($config->getSiteId()));
	}

	/**
	 * Validates that a target DB host resolves only to public IPs unless
	 * `CONTROL_PLANE_ALLOW_PRIVATE_NETWORK=true` AND the host appears in
	 * `CONTROL_PLANE_ALLOWED_DB_HOSTS`.
	 */
	public function assertHostAllowed(string $host): void
	{
		$normalized = strtolower(trim($host));
		if ('' === $normalized || str_contains($normalized, ' ') || str_contains($normalized, '/')) {
			throw new \InvalidArgumentException('Database host is invalid.');
		}

		$ips = $this->resolveIps($normalized);
		if ([] === $ips) {
			throw new \InvalidArgumentException(sprintf('Database host "%s" could not be resolved.', $normalized));
		}

		$allowPrivate = $this->runtimeMode->allowsPrivateNetwork()
			&& in_array($normalized, $this->runtimeMode->getAllowedDbHosts(), true);

		foreach ($ips as $ip) {
			if (IpUtils::checkIp($ip, self::BLOCKED_CIDRS) && !$allowPrivate) {
				throw new \InvalidArgumentException(sprintf(
					'Database host "%s" resolves to a restricted address (%s). Add it to CONTROL_PLANE_ALLOWED_DB_HOSTS and enable CONTROL_PLANE_ALLOW_PRIVATE_NETWORK only for trusted private networks.',
					$normalized,
					$ip,
				));
			}
		}
	}

	/**
	 * @return array{ok: bool, serverVersion: ?string, error: ?string}
	 */
	public function testConnection(SiteDatabaseConfig $config): array
	{
		$connection = null;
		try {
			$connection = $this->openConnection($config);
			$version = $connection->fetchOne('SELECT version()');

			return [
				'ok' => true,
				'serverVersion' => is_string($version) ? $version : null,
				'error' => null,
			];
		} catch (\Throwable $e) {
			return [
				'ok' => false,
				'serverVersion' => null,
				'error' => $e->getMessage(),
			];
		} finally {
			$connection?->close();
		}
	}

	public function bootstrapSiteSchema(int $siteId, SiteDatabaseConfig $config): void
	{
		if ($siteId <= 0) {
			throw new \InvalidArgumentException('Site ID must be a positive integer.');
		}

		$connection = $this->openConnection($config);
		try {
			$schema = $config->getSchemaName();
			if (1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $schema)) {
				throw new \InvalidArgumentException(sprintf('Invalid schema name "%s".', $schema));
			}
			$q = static fn (string $name): string => $connection->quoteSingleIdentifier($schema).'.'.$connection->quoteSingleIdentifier($name);

			$connection->executeStatement(sprintf('CREATE SCHEMA IF NOT EXISTS %s', $connection->quoteSingleIdentifier($schema)));

			$identityTable = SiteTableRegistry::formatSiteTableName('object_identity', $siteId);
			$objectsTable = SiteTableRegistry::formatSiteTableName('objects', $siteId);
			$propertiesTable = SiteTableRegistry::formatSiteTableName('object_properties', $siteId);
			$revisionsTable = SiteTableRegistry::formatSiteTableName('content_revisions', $siteId);

			$connection->executeStatement(sprintf(
				'CREATE TABLE IF NOT EXISTS %s (id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY, created_date TIMESTAMP NOT NULL, uuid UUID NOT NULL DEFAULT gen_random_uuid(), token VARCHAR(255) DEFAULT NULL, slug VARCHAR(255) DEFAULT NULL, asset_public_token VARCHAR(255) DEFAULT NULL, icon_set_id VARCHAR(255) DEFAULT NULL, icon_name VARCHAR(255) DEFAULT NULL, api_token_user_id BIGINT DEFAULT NULL, UNIQUE (id, created_date))',
				$q($identityTable),
			));
			$connection->executeStatement(sprintf(
				'CREATE TABLE IF NOT EXISTS %s (id BIGINT NOT NULL, created_date TIMESTAMP NOT NULL, type VARCHAR(100) NOT NULL, creator_id BIGINT DEFAULT NULL, modified_date TIMESTAMP DEFAULT NULL, status VARCHAR(32) DEFAULT NULL, PRIMARY KEY (id, created_date)) PARTITION BY RANGE (created_date)',
				$q($objectsTable),
			));
			$connection->executeStatement(sprintf(
				'CREATE TABLE IF NOT EXISTS %s (id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY, object_id BIGINT NOT NULL REFERENCES %s(id) ON DELETE CASCADE, name VARCHAR(255) NOT NULL, value JSONB DEFAULT NULL, creator_id BIGINT DEFAULT NULL, created_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP)',
				$q($propertiesTable),
				$q($identityTable),
			));
			$connection->executeStatement(sprintf(
				'CREATE INDEX IF NOT EXISTS %s ON %s (object_id, name)',
				$connection->quoteSingleIdentifier(sprintf('idx_%s_obj_name', $propertiesTable)),
				$q($propertiesTable),
			));
			$connection->executeStatement(sprintf(
				'CREATE TABLE IF NOT EXISTS %s (id BIGINT GENERATED BY DEFAULT AS IDENTITY, object_id BIGINT NOT NULL, created_date TIMESTAMP NOT NULL, revision_number INT NOT NULL, payload JSONB DEFAULT NULL, creator_id BIGINT DEFAULT NULL, PRIMARY KEY (id, created_date)) PARTITION BY RANGE (created_date)',
				$q($revisionsTable),
			));

			$resolver = new DatabaseTableNameResolver($connection, $schema);
			$partitionManager = new SitePartitionManager($connection, $resolver);
			$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
			$partitionManager->ensureSiteTableQuarterPartition('objects', $siteId, $now);
			$partitionManager->ensureSiteTableQuarterPartition('objects', $siteId, $now->modify('+3 months'));
			$partitionManager->ensureSiteTableQuarterPartition('content_revisions', $siteId, $now);
			$partitionManager->ensureSiteTableQuarterPartition('content_revisions', $siteId, $now->modify('+3 months'));

			$objectColumns = ['id', 'created_date', 'type', 'creator_id', 'modified_date', 'status'];
			foreach ($this->viewBuilder->buildSiteRefreshSql($connection, $schema, $siteId, $objectColumns, [], ['uuid']) as $sql) {
				$connection->executeStatement($sql);
			}
		} finally {
			$connection->close();
		}
	}

	public function teardownSiteSchema(int $siteId, SiteDatabaseConfig $config): void
	{
		$connection = $this->openConnection($config);
		try {
			$resolver = new DatabaseTableNameResolver($connection, $config->getSchemaName());
			$partitionManager = new SitePartitionManager($connection, $resolver);
			$partitionManager->dropSiteTables($siteId, SiteTableRegistry::CORE_TABLES);
		} finally {
			$connection->close();
		}
	}

	private function openConnection(SiteDatabaseConfig $config): Connection
	{
		$this->assertHostAllowed($config->getHost());

		$params = [
			'driver' => 'pdo_pgsql',
			'host' => $config->getHost(),
			'port' => $config->getPort(),
			'dbname' => $config->getDatabaseName(),
			'user' => $config->getUsername(),
			'password' => $this->decryptPassword($config) ?? '',
			'sslmode' => $config->getSslMode(),
			'options' => "--statement_timeout=15000",
			'driverOptions' => [
				\PDO::ATTR_TIMEOUT => 5,
			],
		];

		return DriverManager::getConnection($params);
	}

	/** @return list<string> */
	private function resolveIps(string $host): array
	{
		$trimmed = trim($host, '[]');
		if (false !== filter_var($trimmed, \FILTER_VALIDATE_IP)) {
			return [$trimmed];
		}

		if (null !== $this->dnsResolver) {
			return ($this->dnsResolver)($trimmed);
		}

		$ips = [];
		$records = @dns_get_record($trimmed, \DNS_A | \DNS_AAAA);
		if (is_array($records)) {
			foreach ($records as $record) {
				if (isset($record['ip']) && is_string($record['ip'])) {
					$ips[] = $record['ip'];
				} elseif (isset($record['ipv6']) && is_string($record['ipv6'])) {
					$ips[] = $record['ipv6'];
				}
			}
		}

		return array_values(array_unique($ips));
	}

	private static function associatedData(int $siteId): string
	{
		return 'cp_site_database_config:site_id='.$siteId;
	}
}
