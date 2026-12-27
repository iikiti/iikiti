<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Transfer;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ContentRelease;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\Object\Taxonomy;
use iikiti\CMS\Entity\Object\TaxonomyTerm;
use iikiti\CMS\Transfer\Identity\EntityKeyResolver;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Uid\Uuid;

/**
 * One-time bootstrap command for independently installed environments whose UUIDs
 * differ. Links Sites first (from `--map`), then natural-key DbObject types from
 * `--from-manifest` and optional explicit `--map` entries for types without natural
 * keys (Templates, Shells, DesignTokenSets). Dry-run by default.
 */
#[AsCommand(
	name: 'iikiti:identity:link',
	description: 'Link local object UUIDs to a source environment manifest (dry-run by default).',
)]
final class IdentityLinkCommand extends Command
{
	/** @var array<class-string, string> */
	private const NATURAL_KEY_FIELDS = [
		ContentTypeDefinition::class => 'slug',
		ReusableBlock::class => 'slug',
		Taxonomy::class => 'slug',
		TaxonomyTerm::class => 'path',
		ContentRelease::class => 'slug',
	];

	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly EntityKeyResolver $resolver,
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addOption('from-manifest', null, InputOption::VALUE_REQUIRED, 'Path to a directory containing manifest JSON/NDJSON files.')->
			addOption('map', null, InputOption::VALUE_REQUIRED, 'Optional JSON map file for sites and non-natural-key objects (Template, Shell, DesignTokenSet).')->
			addOption('apply', null, InputOption::VALUE_NONE, 'Apply UUID updates inside a single transaction (default is dry-run).');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$apply = (bool) $input->getOption('apply');
		$manifestOpt = $input->getOption('from-manifest');
		$mapOpt = $input->getOption('map');

		if ((!is_string($manifestOpt) || '' === trim($manifestOpt)) && (!is_string($mapOpt) || '' === trim($mapOpt))) {
			$io->error('Provide at least one of --from-manifest or --map.');

			return Command::FAILURE;
		}

		/** @var list<array{phase: string, type: string, key: string, localId: int, currentUuid: string, targetUuid: string}> $planned */
		$planned = [];
		$siteMapByAlias = [];

		try {
			if (is_string($mapOpt) && '' !== trim($mapOpt)) {
				$mapData = $this->readJsonFile($mapOpt);
				$this->planFromMap($mapData, $planned, $siteMapByAlias);
			}

			if (is_string($manifestOpt) && '' !== trim($manifestOpt)) {
				$manifestRecords = $this->readManifestRecords($manifestOpt);
				$this->planFromManifest($manifestRecords, $siteMapByAlias, $planned);
			}
		} catch (\Throwable $e) {
			$io->error($e->getMessage());

			return Command::FAILURE;
		}

		if ([] === $planned) {
			$io->success('No UUID links required.');

			return Command::SUCCESS;
		}

		// Check for duplicate target UUIDs inside the plan and conflicts in object_identity.
		$seenTargets = [];
		$conflicts = [];
		$targetUuids = [];
		foreach ($planned as $item) {
			if (isset($seenTargets[$item['targetUuid']]) && $seenTargets[$item['targetUuid']] !== $item['localId']) {
				$conflicts[] = sprintf('Target UUID %s is mapped to multiple local IDs (%d and %d).', $item['targetUuid'], $seenTargets[$item['targetUuid']], $item['localId']);
			}
			$seenTargets[$item['targetUuid']] = $item['localId'];
			$targetUuids[] = $item['targetUuid'];
		}

		$existingByUuid = $this->resolver->resolveObjectsByUuids($targetUuids);
		foreach ($planned as $item) {
			$holder = $existingByUuid[$item['targetUuid']] ?? null;
			if (null !== $holder && $holder['id'] !== $item['localId']) {
				$conflicts[] = sprintf('Target UUID %s already belongs to local object #%d (%s).', $item['targetUuid'], $holder['id'], $holder['type']);
			}
		}

		// Sites are always shown and applied first.
		usort($planned, static function (array $a, array $b): int {
			return ('site' === $a['phase'] ? 0 : 1) <=> ('site' === $b['phase'] ? 0 : 1);
		});

		$io->table(
			['Phase', 'Type', 'Key', 'Local ID', 'Current UUID', 'Target UUID'],
			array_map(static fn (array $r): array => [$r['phase'], $r['type'], $r['key'], (string) $r['localId'], $r['currentUuid'], $r['targetUuid']], $planned),
		);

		if ([] !== $conflicts) {
			foreach ($conflicts as $conflict) {
				$io->error($conflict);
			}

			return Command::FAILURE;
		}

		$toUpdate = array_values(array_filter($planned, static fn (array $r): bool => $r['currentUuid'] !== $r['targetUuid']));
		if (!$apply) {
			$io->note(sprintf('Dry-run: %d object(s) would be re-linked (%d already matched). Re-run with --apply to commit.', count($toUpdate), count($planned) - count($toUpdate)));

			return Command::SUCCESS;
		}

		if ([] === $toUpdate) {
			$io->success('All matched objects already share the target UUIDs.');

			return Command::SUCCESS;
		}

		$identityTable = $this->tableNames->resolve('object_identity');
		$hasTrigger = $this->hasIdentityConsistencyTrigger();

		$this->connection->beginTransaction();
		try {
			if ($hasTrigger) {
				$this->connection->executeStatement(sprintf('ALTER TABLE %s DISABLE TRIGGER iikiti_identity_requires_row', $identityTable));
			}
			foreach ($toUpdate as $item) {
				$this->connection->executeStatement(
					sprintf('UPDATE %s SET uuid = :uuid WHERE id = :id', $identityTable),
					['uuid' => $item['targetUuid'], 'id' => $item['localId']],
				);
			}
			if ($hasTrigger) {
				$this->connection->executeStatement(sprintf('ALTER TABLE %s ENABLE TRIGGER iikiti_identity_requires_row', $identityTable));
			}
			$this->connection->commit();
		} catch (\Throwable $e) {
			if ($this->connection->isTransactionActive()) {
				$this->connection->rollBack();
			}
			$io->error('Failed to link UUIDs: '.$e->getMessage());

			return Command::FAILURE;
		}

		$this->auditRecorder?->record(
			sprintf('Linked %d local object UUID(s) to target manifest identities.', count($toUpdate)),
			'identity_link',
			'object_identity',
			null,
			null,
			['linked_count' => count($toUpdate)],
			['items' => array_map(static fn (array $r): array => ['id' => $r['localId'], 'type' => $r['type'], 'from' => $r['currentUuid'], 'to' => $r['targetUuid']], $toUpdate)],
			null,
			'system',
		);

		$io->success(sprintf('Linked %d object UUID(s).', count($toUpdate)));

		return Command::SUCCESS;
	}

	/**
	 * @param array<string,mixed>                                                                                          $mapData
	 * @param list<array{phase: string, type: string, key: string, localId: int, currentUuid: string, targetUuid: string}> $planned
	 * @param array<string, int>                                                                                           $siteMapByAlias
	 */
	private function planFromMap(array $mapData, array &$planned, array &$siteMapByAlias): void
	{
		// 1. Sites first.
		$sites = $mapData['sites'] ?? [];
		if (is_array($sites)) {
			foreach ($sites as $alias => $entry) {
				if (!is_array($entry)) {
					continue;
				}
				$localId = isset($entry['local_id']) && is_numeric($entry['local_id']) ? (int) $entry['local_id'] : 0;
				$targetUuid = isset($entry['target_uuid']) && is_string($entry['target_uuid']) ? strtolower(trim($entry['target_uuid'])) : '';
				if ($localId <= 0 || !Uuid::isValid($targetUuid)) {
					throw new \InvalidArgumentException(sprintf('Invalid site mapping entry for alias "%s".', (string) $alias));
				}
				$currentUuid = $this->fetchCurrentUuid($localId);
				if (null === $currentUuid) {
					throw new \InvalidArgumentException(sprintf('Local site #%d (alias "%s") does not exist.', $localId, (string) $alias));
				}
				$rowType = $this->connection->fetchOne(
					'SELECT type FROM '.$this->tableNames->resolve('object_lookup').' WHERE id = :id',
					['id' => $localId],
				);
				if (false !== $rowType && 'site' !== (string) $rowType) {
					throw new \InvalidArgumentException(sprintf('Local object #%d (alias "%s") has type "%s", expected "site".', $localId, (string) $alias, (string) $rowType));
				}
				$siteMapByAlias[(string) $alias] = $localId;
				$planned[] = [
					'phase' => 'site',
					'type' => 'site',
					'key' => (string) $alias,
					'localId' => $localId,
					'currentUuid' => $currentUuid,
					'targetUuid' => $targetUuid,
				];
			}
		}

		// 2. Explicit object mappings (Template, Shell, DesignTokenSet, etc.).
		$objects = $mapData['objects'] ?? [];
		if (is_array($objects)) {
			foreach ($objects as $entry) {
				if (!is_array($entry)) {
					continue;
				}
				$localId = isset($entry['local_id']) && is_numeric($entry['local_id']) ? (int) $entry['local_id'] : 0;
				$targetUuid = isset($entry['target_uuid']) && is_string($entry['target_uuid']) ? strtolower(trim($entry['target_uuid'])) : '';
				$type = isset($entry['type']) && is_string($entry['type']) ? $entry['type'] : 'object';
				$key = isset($entry['key']) && is_string($entry['key']) ? $entry['key'] : '#'.$localId;
				if ($localId <= 0 || !Uuid::isValid($targetUuid)) {
					throw new \InvalidArgumentException(sprintf('Invalid object mapping entry for "%s".', $key));
				}
				$currentUuid = $this->fetchCurrentUuid($localId);
				if (null === $currentUuid) {
					throw new \InvalidArgumentException(sprintf('Local object #%d (%s) does not exist.', $localId, $type));
				}
				$planned[] = [
					'phase' => 'object',
					'type' => $type,
					'key' => $key,
					'localId' => $localId,
					'currentUuid' => $currentUuid,
					'targetUuid' => $targetUuid,
				];
			}
		}
	}

	/**
	 * @param list<array<string,mixed>>                                                                                    $records
	 * @param array<string, int>                                                                                           $siteMapByAlias
	 * @param list<array{phase: string, type: string, key: string, localId: int, currentUuid: string, targetUuid: string}> $planned
	 */
	private function planFromManifest(array $records, array $siteMapByAlias, array &$planned): void
	{
		/** @var array<string, list<array{type: string, key: string, uuid: string, siteId: ?int}>> $grouped */
		$grouped = [];
		foreach ($records as $record) {
			$type = $record['type'] ?? null;
			$uuid = $record['uuid'] ?? null;
			if (!is_string($type) || !isset(self::NATURAL_KEY_FIELDS[$type]) || !is_string($uuid) || !Uuid::isValid($uuid)) {
				continue;
			}
			$fields = is_array($record['fields'] ?? null) ? $record['fields'] : [];
			$keyField = self::NATURAL_KEY_FIELDS[$type];
			$keyValue = $fields[$keyField] ?? null;
			if (!is_string($keyValue) || '' === trim($keyValue)) {
				continue;
			}
			$siteId = null;
			if (isset($record['siteAlias']) && is_string($record['siteAlias']) && isset($siteMapByAlias[$record['siteAlias']])) {
				$siteId = $siteMapByAlias[$record['siteAlias']];
			}
			$groupKey = $type.'|'.($siteId ?? 'global');
			$grouped[$groupKey][] = ['type' => $type, 'key' => trim($keyValue), 'uuid' => strtolower(trim($uuid)), 'siteId' => $siteId];
		}

		foreach ($grouped as $items) {
			$type = $items[0]['type'];
			$siteId = $items[0]['siteId'];
			$keys = array_values(array_unique(array_map(static fn (array $i): string => $i['key'], $items)));
			$resolved = $this->resolver->resolveNaturalKeys($type, $keys, $siteId);
			foreach ($items as $item) {
				$localId = $resolved[$item['key']] ?? null;
				if (null === $localId) {
					continue;
				}
				$currentUuid = $this->fetchCurrentUuid($localId);
				if (null === $currentUuid) {
					continue;
				}
				$planned[] = [
					'phase' => 'natural',
					'type' => $type,
					'key' => $item['key'],
					'localId' => $localId,
					'currentUuid' => $currentUuid,
					'targetUuid' => $item['uuid'],
				];
			}
		}
	}

	private function fetchCurrentUuid(int $objectId): ?string
	{
		$uuid = $this->connection->fetchOne(
			'SELECT uuid FROM '.$this->tableNames->resolve('object_identity').' WHERE id = :id',
			['id' => $objectId],
		);

		return is_string($uuid) ? strtolower($uuid) : null;
	}

	private function hasIdentityConsistencyTrigger(): bool
	{
		$schema = $this->tableNames->getSchema();
		$exists = $this->connection->fetchOne(
			'SELECT 1 FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = :schema AND c.relname = \'object_identity\' AND t.tgname = \'iikiti_identity_requires_row\' AND NOT t.tgisinternal',
			['schema' => '' !== $schema ? $schema : 'public'],
		);

		return false !== $exists;
	}

	/** @return array<string,mixed> */
	private function readJsonFile(string $path): array
	{
		if (!is_file($path) || !is_readable($path)) {
			throw new \InvalidArgumentException(sprintf('Map file "%s" is missing or unreadable.', $path));
		}
		$raw = file_get_contents($path);
		if (false === $raw) {
			throw new \RuntimeException(sprintf('Unable to read "%s".', $path));
		}
		$decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
		if (!is_array($decoded)) {
			throw new \InvalidArgumentException('Map file must decode to a JSON object.');
		}

		return $decoded;
	}

	/** @return list<array<string,mixed>> */
	private function readManifestRecords(string $dir): array
	{
		if (!is_dir($dir)) {
			throw new \InvalidArgumentException(sprintf('Manifest directory "%s" does not exist.', $dir));
		}
		$records = [];
		$entries = scandir($dir);
		if (false === $entries) {
			return [];
		}
		foreach ($entries as $entry) {
			if ('.' === $entry || '..' === $entry) {
				continue;
			}
			$path = $dir.'/'.$entry;
			if (!is_file($path)) {
				continue;
			}
			if (str_ends_with($entry, '.ndjson')) {
				$lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
				foreach (false !== $lines ? $lines : [] as $line) {
					$decoded = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
					if (is_array($decoded)) {
						$records[] = $decoded;
					}
				}
			} elseif (str_ends_with($entry, '.json')) {
				$decoded = $this->readJsonFile($path);
				if (isset($decoded['type'])) {
					$records[] = $decoded;
				}
			}
		}

		return $records;
	}
}
