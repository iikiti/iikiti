<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Batch\BatchAccessPolicy;
use iikiti\CMS\Batch\BatchManager;
use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\BatchMessageContext;
use iikiti\CMS\Batch\BatchMessageHandlerRegistry;
use iikiti\CMS\Content\SearchReplace\SearchReplaceBatchHandler;
use iikiti\CMS\Content\SearchReplace\SearchReplaceCandidateFinder;
use iikiti\CMS\Content\SearchReplace\SearchReplaceService;
use iikiti\CMS\Content\SearchReplace\SearchReplaceTargetApplier;
use iikiti\CMS\Content\SearchReplace\TextMatcher;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use iikiti\CMS\Tests\Support\ContainerServiceTrait;

/**
 * Verifies the PostgreSQL SQL prefilter (site scoping + global templates) and
 * that SearchReplaceBatchHandler enforces per-target authorization as the job creator.
 */
final class SearchReplaceIntegrationTest extends KernelTestCase
{
	use ContainerServiceTrait;

	private const SCHEMA = 'iikiti_iikiti';

	private EntityManagerInterface $entityManager;
	private Connection $connection;
	/** @var list<int> */
	private array $createdIds = [];

	protected function setUp(): void
	{
		self::bootKernel();
		$this->entityManager = self::getService(EntityManagerInterface::class);
		$this->connection = $this->entityManager->getConnection();
	}

	protected function tearDown(): void
	{
		if ($this->connection->isTransactionActive()) {
			$this->connection->rollBack();
		}
		foreach (array_reverse($this->createdIds) as $id) {
			$this->connection->executeStatement(sprintf('DELETE FROM %s.object_properties WHERE object_id = :id', self::SCHEMA), ['id' => $id]);
			$this->connection->executeStatement(sprintf('DELETE FROM %s.object_lookup WHERE id = :id', self::SCHEMA), ['id' => $id]);
		}
		(new \ReflectionProperty(SiteRegistry::class, 'initialized'))->setValue(null, false);
		(new \ReflectionProperty(SiteRegistry::class, 'populated'))->setValue(null, false);
		(new \ReflectionProperty(SiteRegistry::class, 'siteStack'))->setValue(null, new \SplStack());
		parent::tearDown();
	}

	public function testCandidatePrefilterScopesToCurrentSiteAndIncludesGlobalTemplates(): void
	{
		$needle = 'UniquePrefilterMarker_'.bin2hex(random_bytes(4));
		$site1 = $this->createTemplate(1, $needle);
		$global0 = $this->createTemplate(0, $needle);
		$site9 = $this->createTemplate(9, $needle);

		$finder = new SearchReplaceCandidateFinder($this->connection, new DatabaseTableNameResolver($this->connection, self::SCHEMA), new TextMatcher());
		$ids = array_column($finder->findCandidates(1, $needle, false), 'id');

		self::assertContains((int) $site1->getId(), $ids);
		self::assertContains((int) $global0->getId(), $ids);
		self::assertNotContains((int) $site9->getId(), $ids);
	}

	public function testBatchHandlerEnforcesCreatorPermissionsAndDoesNotModifyUnauthorizedTargets(): void
	{
		$user = new User();
		$user->setSiteId(0);
		$user->setCreatorId(0);
		$user->setCreatedDate(new \DateTimeImmutable());
		$user->setProperties(new ArrayCollection());
		$user->setProperty('username', 'sr-unpriv-'.bin2hex(random_bytes(4)));
		$this->entityManager->persist($user);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $user->getId();

		$template = $this->createTemplate(1, 'OriginalText');
		$id = (int) $template->getId();

		$stubConnection = $this->createStub(Connection::class);
		$stubConnection->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $n): string => '"'.$n.'"');
		$stubConnection->method('fetchOne')->willReturn((string) $user->getId());

		$handler = new SearchReplaceBatchHandler(
			self::getService(SearchReplaceTargetApplier::class),
			$this->entityManager,
			$stubConnection,
			new DatabaseTableNameResolver($stubConnection, self::SCHEMA),
		);
		$noopEm = $this->createStub(EntityManagerInterface::class);
		$noopEm->method('find')->willReturn(null);
		$batchManager = new BatchManager(
			$noopEm,
			new BatchMessageHandlerRegistry([]),
			$this->createStub(MessageBusInterface::class),
			new EventDispatcher(),
			new DatabaseTableNameResolver($stubConnection, self::SCHEMA),
			self::getService(SiteRegistry::class),
			$this->createStub(TokenStorageInterface::class),
			self::getService(BatchAccessPolicy::class),
		);
		$context = new BatchMessageContext('batch-1', 'item-1', 'key-1', $batchManager);
		$handler->handle(new BatchMessage('item-1', SearchReplaceService::BATCH_MESSAGE_TYPE, [
			'runId' => 'run-1',
			'siteId' => 1,
			'targetType' => 'template',
			'targetId' => $id,
			'basisHash' => str_repeat('0', 64),
			'search' => 'OriginalText',
			'replacement' => 'HackedText',
		], 'test', 'key-1'), $context);

		$this->entityManager->clear();
		$reloaded = $this->entityManager->find(Template::class, $id);
		self::assertSame('OriginalText', $reloaded?->getProperties()->get('blocks_draft')?->getValue()['main'][0]['content']['text']);
	}

	private function createTemplate(int $siteId, string $text): Template
	{
		$t = new Template();
		$t->setSiteId($siteId);
		$t->setCreatorId(0);
		$t->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$t->setProperties(new ArrayCollection());
		$t->setProperty('title', 'sr-test-'.bin2hex(random_bytes(3)));
		$t->setProperty('blocks_draft', ['main' => [['id' => 'h1', 'type' => 'heading', 'content' => ['text' => $text]]]]);
		$this->entityManager->persist($t);
		$this->entityManager->flush();
		$this->createdIds[] = (int) $t->getId();

		return $t;
	}
}
