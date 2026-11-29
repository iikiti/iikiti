<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Web\BlockEditor\Workflow;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Revision\ContentTargetLock;
use iikiti\CMS\Content\Revision\RevisionNumberAllocator;
use iikiti\CMS\Content\Revision\RevisionRecorder;
use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Doctrine\SitePartitionManager;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\ContentRevisionRepository;
use iikiti\CMS\Web\BlockEditor\Workflow\RecordingSaveWorkflow;
use iikiti\CMS\Web\BlockEditor\Workflow\SaveWorkflowInterface;
use iikiti\CMS\Web\BlockEditor\Workflow\SaveWorkflowRegistry;
use PHPUnit\Framework\TestCase;

final class SaveWorkflowRegistryRecordingTest extends TestCase
{
	public function testEveryWorkflowIsWrappedSoPluginsCannotBypassHistory(): void
	{
		$core = $this->workflow('draft');
		$plugin = $this->workflow('plugin-review');
		$registry = new SaveWorkflowRegistry([$plugin, $core], ...$this->revisionServices());

		$default = $registry->default();
		self::assertInstanceOf(RecordingSaveWorkflow::class, $default);
		self::assertSame('draft', $default->getName());
		self::assertSame($default, $registry->default(), 'The decorator is created once per workflow.');

		$onlyPlugin = new SaveWorkflowRegistry([$plugin], ...$this->revisionServices());
		self::assertInstanceOf(RecordingSaveWorkflow::class, $onlyPlugin->default());
		self::assertSame('plugin-review', $onlyPlugin->default()->getName());
	}

	public function testWithoutRevisionServicesTheWorkflowIsReturnedUnchanged(): void
	{
		$core = $this->workflow('draft');

		self::assertSame($core, (new SaveWorkflowRegistry([$core]))->default());
	}

	public function testNonContentContextsDelegateStraightToTheInnerWorkflow(): void
	{
		$inner = $this->workflow('draft');
		$registry = new SaveWorkflowRegistry([$inner], ...$this->revisionServices());

		$result = $registry->default()->save('unknown-context', 5, [], null, $this->createStub(User::class));

		self::assertSame(['ok' => true, 'version' => 99, 'conflict' => false], $result);
	}

	private function workflow(string $name): SaveWorkflowInterface
	{
		return new class($name) implements SaveWorkflowInterface {
			public function __construct(private readonly string $name)
			{
			}

			public function getName(): string
			{
				return $this->name;
			}

			/** @return array{ok:bool, version:int, conflict:bool} */
			public function save(string $contextType, int $contextId, array $tree, ?string $ifMatchVersion, User $user): array
			{
				return ['ok' => true, 'version' => 99, 'conflict' => false];
			}

			public function publish(string $contextType, int $contextId, User $user): array
			{
				return ['ok' => true, 'version' => 99];
			}
		};
	}

	/** @return array{0:ContentTargetLock, 1:RevisionRecorder} */
	private function revisionServices(): array
	{
		$connection = $this->createStub(Connection::class);
		$names = new DatabaseTableNameResolver($connection);
		$entityManager = $this->createStub(EntityManagerInterface::class);
		$lock = new ContentTargetLock($entityManager, new RevisionTargetRegistry([]), new SitePartitionManager($connection, $names), $names);
		$recorder = new RevisionRecorder($entityManager, new RevisionNumberAllocator($connection, $names), $this->createStub(ContentRevisionRepository::class), 600);

		return [$lock, $recorder];
	}
}
