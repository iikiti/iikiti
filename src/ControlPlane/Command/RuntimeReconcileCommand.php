<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Command;

use Doctrine\DBAL\Connection;
use iikiti\CMS\ControlPlane\Crypto\RuntimeKeyVault;
use iikiti\CMS\ControlPlane\Plugin\RuntimePluginReconciler;
use iikiti\CMS\ControlPlane\Settings\ProjectedSettingsRepository;
use iikiti\CMS\ControlPlane\Transport\NonceReplayGuard;
use iikiti\CMS\ControlPlane\Transport\RuntimeHttpClient;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Scheduled maintenance command for Site Runtimes: prunes expired nonce/receipt
 * records, sends a signed heartbeat, and pulls drifted settings projections from
 * the Control Plane (gracefully degrading when Control Plane is unreachable).
 */
#[AsCommand(
	name: 'iikiti:runtime:reconcile',
	description: 'Prune expired Control Plane nonces/receipts, send heartbeat, and pull settings projections.',
)]
final class RuntimeReconcileCommand extends Command
{
	public function __construct(
		private readonly NonceReplayGuard $nonceGuard,
		private readonly ?Connection $connection = null,
		private readonly ?DatabaseTableNameResolver $tableNames = null,
		private readonly ?RuntimeKeyVault $keyVault = null,
		private readonly ?RuntimeHttpClient $runtimeHttpClient = null,
		private readonly ?ProjectedSettingsRepository $projectedSettings = null,
		private readonly ?RuntimePluginReconciler $pluginReconciler = null,
	) {
		parent::__construct();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$pruned = $this->nonceGuard->pruneExpired();
		$heartbeatStatus = 'skipped';
		$settingsSynced = false;

		if (
			null !== $this->connection &&
			null !== $this->tableNames &&
			null !== $this->keyVault &&
			null !== $this->runtimeHttpClient
		) {
			$linkTable = $this->tableNames->resolve('runtime_control_plane_link');
			try {
				$link = $this->connection->fetchAssociative(sprintf('SELECT * FROM %s WHERE id = 1', $linkTable));
			} catch (\Throwable) {
				$link = false;
			}

			if (is_array($link)) {
				$keys = $this->keyVault->unseal((string) $link['runtime_private_keys_sealed']);
				$cpUrl = rtrim((string) $link['control_plane_url'], '/');
				$runtimeUuid = (string) $link['runtime_uuid'];
				try {
					$hb = $this->runtimeHttpClient->sendSigned(
						'POST',
						$cpUrl.'/_cp/control-plane/runtime/heartbeat',
						$runtimeUuid,
						'control_plane',
						'runtime',
						$keys['ed25519'],
						['pluginsHash' => $this->pluginReconciler?->computeInstalledPluginsHash()],
						enforceAllowList: false,
					);
					$heartbeatStatus = 200 === $hb['status'] ? 'ok' : ('http_'.$hb['status']);

					if (null !== $this->projectedSettings) {
						$proj = $this->runtimeHttpClient->sendSigned(
							'GET',
							$cpUrl.'/_cp/control-plane/runtime/settings-projection',
							$runtimeUuid,
							'control_plane',
							'runtime',
							$keys['ed25519'],
							null,
							enforceAllowList: false,
						);
						if (200 === $proj['status'] && is_array($proj['json'])) {
							$settingsSynced = $this->projectedSettings->applyProjection(
								(int) ($proj['json']['projectionVersion'] ?? 0),
								is_array($proj['json']['namespaces'] ?? null) ? $proj['json']['namespaces'] : [],
							);
						}
					}
				} catch (\Throwable) {
					$heartbeatStatus = 'unreachable';
				} finally {
					sodium_memzero($keys['ed25519']);
					sodium_memzero($keys['x25519']);
				}
			}
		}

		$io->success(sprintf(
			'Reconcile complete: pruned=%d, heartbeat=%s, settings_synced=%s.',
			$pruned,
			$heartbeatStatus,
			$settingsSynced ? 'yes' : 'no',
		));

		return Command::SUCCESS;
	}
}
