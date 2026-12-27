<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Command\Config;

use iikiti\CMS\Command\Config\ConfigDriftCheckCommand;
use iikiti\CMS\Command\Config\ConfigValidateCommand;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Transfer\ChangeSet\ChangeSetPlanner;
use iikiti\CMS\Transfer\ChangeSet\ConfigSyncStateStore;
use iikiti\CMS\Transfer\Config\ApplyContext;
use iikiti\CMS\Transfer\Config\CanonicalSerializer;
use iikiti\CMS\Transfer\Config\ConfigCodecInterface;
use iikiti\CMS\Transfer\Config\ConfigCodecRegistry;
use iikiti\CMS\Transfer\Config\ConfigItem;
use iikiti\CMS\Transfer\Config\ConfigManifestRepository;
use iikiti\CMS\Transfer\Config\ConfigRef;
use iikiti\CMS\Transfer\Config\ConfigScope;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ConfigCommandsTest extends TestCase
{
	private string $tmpDir;

	protected function setUp(): void
	{
		$this->tmpDir = sys_get_temp_dir().'/iikiti-cfg-cmd-'.bin2hex(random_bytes(4));
		mkdir($this->tmpDir.'/global/content_type', 0o775, true);
	}

	protected function tearDown(): void
	{
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($this->tmpDir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($iterator as $item) {
			$item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
		}
		@rmdir($this->tmpDir);
	}

	public function testValidateCommandPassesOffline(): void
	{
		$item = ConfigItem::fromPayload('content_type', '01950000-0000-7000-8000-000000000001', 'article', 'global', ['slug' => 'article']);
		file_put_contents($this->tmpDir.'/iikiti-config.yaml', CanonicalSerializer::dumpYaml(['version' => 1, 'managedTypes' => ['content_type' => 'git'], 'sites' => []]));
		file_put_contents($this->tmpDir.'/global/content_type/article.01950000.yaml', CanonicalSerializer::dumpYaml($item->toManifestArray()));

		$registry = new ConfigCodecRegistry([$this->stubCodec('content_type')]);
		$repo = new ConfigManifestRepository($registry);
		$tester = new CommandTester(new ConfigValidateCommand($repo, $registry));

		$exitCode = $tester->execute(['--dir' => $this->tmpDir]);
		self::assertSame(Command::SUCCESS, $exitCode);
		self::assertStringContainsString('Validated 1 GitOps config manifest(s).', $tester->getDisplay());
	}

	public function testDriftCheckReturnsExitCodeThreeOnDrift(): void
	{
		$item = ConfigItem::fromPayload('content_type', '01950000-0000-7000-8000-000000000001', 'article', 'global', ['slug' => 'article', 'label' => 'Git']);
		$dbObj = ConfigItem::fromPayload('content_type', '01950000-0000-7000-8000-000000000001', 'article', 'global', ['slug' => 'article', 'label' => 'EditedInProd']);

		file_put_contents($this->tmpDir.'/iikiti-config.yaml', CanonicalSerializer::dumpYaml(['version' => 1, 'managedTypes' => ['content_type' => 'git'], 'sites' => []]));
		file_put_contents($this->tmpDir.'/global/content_type/article.01950000.yaml', CanonicalSerializer::dumpYaml($item->toManifestArray()));

		$codec = $this->stubCodec('content_type', [$dbObj]);
		$registry = new ConfigCodecRegistry([$codec]);
		$repo = new ConfigManifestRepository($registry);

		$conn = self::createStub(\Doctrine\DBAL\Connection::class);
		$conn->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $s): string => $s);
		$conn->method('fetchAllAssociative')->willReturn([
			['type' => 'content_type', 'item_key' => '01950000-0000-7000-8000-000000000001', 'source_hash' => $item->hash, 'target_hash' => $item->hash],
		]);
		$stateStore = new ConfigSyncStateStore($conn, new \iikiti\CMS\Doctrine\DatabaseTableNameResolver($conn, 'public'));

		$tester = new CommandTester(new ConfigDriftCheckCommand($repo, $registry, $stateStore, new ChangeSetPlanner($registry)));
		$exitCode = $tester->execute(['--dir' => $this->tmpDir, '--format' => 'json']);

		self::assertSame(3, $exitCode);
		self::assertStringContainsString('"driftCount": 1', $tester->getDisplay());
	}

	/** @param list<ConfigItem> $items */
	private function stubCodec(string $type, array $items = []): ConfigCodecInterface
	{
		return new class($type, $items) implements ConfigCodecInterface {
			/** @param list<ConfigItem> $items */
			public function __construct(private readonly string $type, private readonly array $items)
			{
			}

			public function getType(): string
			{
				return $this->type;
			}

			public function getScope(): ConfigScope
			{
				return ConfigScope::GLOBAL;
			}

			public function isGitOpsEligible(): bool
			{
				return true;
			}

			public function list(?Site $site = null): iterable
			{
				return $this->items;
			}

			public function normalize(object $item): ConfigItem
			{
				assert($item instanceof ConfigItem);

				return $item;
			}

			public function findAndNormalize(ConfigRef $ref): ?ConfigItem
			{
				foreach ($this->items as $item) {
					if ($item->key === $ref->key) {
						return $item;
					}
				}

				return null;
			}

			public function dependencies(ConfigItem $item): array
			{
				return [];
			}

			public function validate(ConfigItem $item): array
			{
				return [];
			}

			public function apply(ConfigItem $item, ApplyContext $context): void
			{
			}

			public function delete(ConfigRef $ref, ApplyContext $context): void
			{
			}

			public function getJsonSchema(): array
			{
				return ['type' => 'object'];
			}
		};
	}
}
