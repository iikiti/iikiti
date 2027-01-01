<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Command;

use Doctrine\DBAL\Connection;
use iikiti\CMS\ControlPlane\Crypto\RuntimeKeyVault;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Runtime\RuntimeModeContext;
use iikiti\CMS\Url\UriHelper;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Enrolls this isolated Site Runtime with a Control Plane using a single-use
 * enrollment token (prefer `IIKITI_ENROLL_TOKEN` env var over `--token`),
 * optional `--cp-pub-key` pinning, and transactional link persistence.
 */
#[AsCommand(
	name: 'iikiti:runtime:enroll',
	description: 'Enroll this Site Runtime with the Control Plane.',
)]
final class RuntimeEnrollCommand extends Command
{
	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly RuntimeKeyVault $keyVault,
		private readonly HttpClientInterface $httpClient,
		private readonly ?RuntimeModeContext $runtimeMode = null,
		#[Autowire('%kernel.environment%')]
		private readonly string $environment = 'prod',
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addArgument('controlPlaneUrl', InputArgument::REQUIRED, 'Base URL of the Control Plane.')->
			addOption('token', null, InputOption::VALUE_REQUIRED, 'Single-use enrollment token (or set IIKITI_ENROLL_TOKEN).')->
			addOption('base-url', null, InputOption::VALUE_REQUIRED, 'Reachable origin URL of this Site Runtime.')->
			addOption('cp-pub-key', null, InputOption::VALUE_REQUIRED, 'Expected Control Plane Ed25519 public key (base64) for pinning.')->
			addOption('allow-private', null, InputOption::VALUE_NONE, 'Allow private/VPC Control Plane hosts.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$cpUrl = rtrim((string) $input->getArgument('controlPlaneUrl'), '/');
		$tokenOpt = (string) ($input->getOption('token') ?? '');
		$tokenEnvRaw = getenv('IIKITI_ENROLL_TOKEN');
		$tokenEnv = false !== $tokenEnvRaw ? $tokenEnvRaw : '';
		$token = '' !== $tokenOpt ? $tokenOpt : $tokenEnv;
		$baseUrl = rtrim((string) ($input->getOption('base-url') ?? ''), '/');
		$pinnedCpPubKey = trim((string) ($input->getOption('cp-pub-key') ?? ''));
		$allowPrivate = (bool) $input->getOption('allow-private');

		if ('' === $token || '' === $baseUrl) {
			$io->error('Enrollment token (--token or IIKITI_ENROLL_TOKEN) and --base-url are required.');

			return Command::FAILURE;
		}

		$allowedSchemes = 'prod' === strtolower($this->environment) ? ['https'] : ['http', 'https'];
		if (null === UriHelper::parseAbsoluteAuthorityUrl($cpUrl, $allowedSchemes, allowCredentials: false, allowQuery: false, allowFragment: false)) {
			$io->error('Control Plane URL must be a valid absolute origin URL (HTTPS required in prod).');

			return Command::FAILURE;
		}
		if (null === UriHelper::parseAbsoluteAuthorityUrl($baseUrl, $allowedSchemes, allowCredentials: false, allowQuery: false, allowFragment: false)) {
			$io->error('Site Runtime base URL must be a valid absolute origin URL (HTTPS required in prod).');

			return Command::FAILURE;
		}

		$signKp = sodium_crypto_sign_keypair();
		$signSk = sodium_crypto_sign_secretkey($signKp);
		$signPk = sodium_crypto_sign_publickey($signKp);
		$boxKp = sodium_crypto_box_keypair();
		$boxSk = sodium_crypto_box_secretkey($boxKp);
		$boxPk = sodium_crypto_box_publickey($boxKp);

		$signSkB64 = base64_encode($signSk);
		$signPkB64 = base64_encode($signPk);
		$boxSkB64 = base64_encode($boxSk);
		$boxPkB64 = base64_encode($boxPk);
		sodium_memzero($signSk);
		sodium_memzero($signKp);
		sodium_memzero($boxSk);
		sodium_memzero($boxKp);

		$sealedKeys = $this->keyVault->seal($signSkB64, $boxSkB64);
		sodium_memzero($signSkB64);
		sodium_memzero($boxSkB64);

		$client = $allowPrivate ? $this->httpClient : new NoPrivateNetworkHttpClient($this->httpClient);
		$response = $client->request('POST', $cpUrl.'/_cp/control-plane/enroll', [
			'json' => [
				'token' => $token,
				'baseUrl' => $baseUrl,
				'ed25519PublicKey' => $signPkB64,
				'x25519PublicKey' => $boxPkB64,
			],
			'max_redirects' => 0,
			'timeout' => 15.0,
		]);

		if (200 !== $response->getStatusCode() && 201 !== $response->getStatusCode()) {
			$io->error(sprintf('Enrollment failed with HTTP %d: %s', $response->getStatusCode(), $response->getContent(false)));

			return Command::FAILURE;
		}

		$data = json_decode($response->getContent(false), true, 16, JSON_THROW_ON_ERROR);
		if (!is_array($data) || !is_string($data['runtimeUuid'] ?? null) || !is_string($data['siteUuid'] ?? null)) {
			$io->error('Malformed enrollment response from Control Plane.');

			return Command::FAILURE;
		}

		$boundSiteUuid = $this->runtimeMode?->getBoundSiteUuid();
		if (null !== $boundSiteUuid && !hash_equals($boundSiteUuid, strtolower($data['siteUuid']))) {
			$io->error(sprintf('Enrollment rejected: Control Plane returned site UUID "%s" which does not match CONTROL_PLANE_SITE_UUID "%s".', $data['siteUuid'], $boundSiteUuid));

			return Command::FAILURE;
		}

		$cpKeys = is_array($data['controlPlanePublicKeys'] ?? null) ? $data['controlPlanePublicKeys'] : [];
		if ('' !== $pinnedCpPubKey && !in_array($pinnedCpPubKey, $cpKeys, true)) {
			$io->error('Enrollment rejected: Control Plane public keys do not match --cp-pub-key.');

			return Command::FAILURE;
		}

		$nowSql = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
		$linkTable = $this->tableNames->resolve('runtime_control_plane_link');
		$this->connection->transactional(function () use ($linkTable, $cpUrl, $cpKeys, $data, $signPkB64, $boxPkB64, $sealedKeys, $nowSql): void {
			$this->connection->executeStatement(sprintf('DELETE FROM %s', $linkTable));
			$this->connection->insert($linkTable, [
				'id' => 1,
				'control_plane_url' => $cpUrl,
				'control_plane_public_keys_json' => json_encode($cpKeys, JSON_THROW_ON_ERROR),
				'site_uuid' => $data['siteUuid'],
				'runtime_uuid' => $data['runtimeUuid'],
				'runtime_ed25519_public_key' => $signPkB64,
				'runtime_x25519_public_key' => $boxPkB64,
				'runtime_private_keys_sealed' => $sealedKeys,
				'plugin_policy_mode' => (string) ($data['pluginPolicyMode'] ?? 'managed'),
				'last_heartbeat_at' => $nowSql,
				'last_settings_version' => 0,
				'enrolled_at' => $nowSql,
			]);
		});

		$io->success(sprintf('Enrolled runtime "%s" for site UUID "%s".', $data['runtimeUuid'], $data['siteUuid']));

		return Command::SUCCESS;
	}
}
