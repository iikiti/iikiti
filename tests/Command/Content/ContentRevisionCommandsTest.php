<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Command\Content;

use iikiti\CMS\Command\Content\ContentRevisionCommandSupport;
use iikiti\CMS\Command\Content\RevisionsDiffCommand;
use iikiti\CMS\Command\Content\RevisionsListCommand;
use iikiti\CMS\Command\Content\RevisionsPruneCommand;
use iikiti\CMS\Command\Content\RevisionsRestoreCommand;
use iikiti\CMS\Command\Content\RevisionsShowCommand;
use iikiti\CMS\Command\Content\SearchReplaceCommand;
use iikiti\CMS\Content\Revision\RevisionPruneTaskProvider;
use iikiti\CMS\Repository\ContentRevisionRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ContentRevisionCommandsTest extends TestCase
{
	public function testPruneCommandUsesDryRunAndDefaultRetentionGuard(): void
	{
		$repo = $this->createStub(ContentRevisionRepository::class);
		$repo->method('pruneAutosaves')->willReturn(4);

		$disabledTester = new CommandTester(new RevisionsPruneCommand($repo, null));
		self::assertSame(Command::SUCCESS, $disabledTester->execute([]));
		self::assertStringContainsString('autosave retention is disabled', (string) preg_replace('/\s+/', ' ', $disabledTester->getDisplay()));

		$dryRunTester = new CommandTester(new RevisionsPruneCommand($repo, 30));
		self::assertSame(Command::SUCCESS, $dryRunTester->execute(['--dry-run' => true]));
		self::assertStringContainsString('Would prune 4 autosave revision(s)', $dryRunTester->getDisplay());
	}

	public function testParseOlderThanAcceptsDaysAndHours(): void
	{
		$days = ContentRevisionCommandSupport::parseOlderThan('90d');
		$hours = ContentRevisionCommandSupport::parseOlderThan('24h');
		self::assertLessThan(new \DateTimeImmutable('now', new \DateTimeZone('UTC')), $days);
		self::assertLessThan(new \DateTimeImmutable('now', new \DateTimeZone('UTC')), $hours);

		$this->expectException(\InvalidArgumentException::class);
		ContentRevisionCommandSupport::parseOlderThan('bogus');
	}

	public function testPruneTaskProviderValidatesOptionsAndBuildsMessage(): void
	{
		$provider = new RevisionPruneTaskProvider();
		self::assertSame('content_revision_prune', $provider->getKey());
		self::assertFalse($provider->allowsOverlap());
		self::assertSame(['retentionDays' => 60], $provider->validateOptions(['retentionDays' => 60]));
		$messages = [...$provider->createMessages(['retentionDays' => 60], 2)];
		self::assertCount(1, $messages);
		self::assertSame('content_revision_prune', $messages[0]->type);

		$this->expectException(\InvalidArgumentException::class);
		$provider->validateOptions(['retentionDays' => 0]);
	}

	public function testAllSixCommandsDefineExpectedNames(): void
	{
		self::assertSame('iikiti:content:revisions:list', (new \ReflectionClass(RevisionsListCommand::class))->getAttributes()[0]->newInstance()->name);
		self::assertSame('iikiti:content:revisions:show', (new \ReflectionClass(RevisionsShowCommand::class))->getAttributes()[0]->newInstance()->name);
		self::assertSame('iikiti:content:revisions:diff', (new \ReflectionClass(RevisionsDiffCommand::class))->getAttributes()[0]->newInstance()->name);
		self::assertSame('iikiti:content:revisions:restore', (new \ReflectionClass(RevisionsRestoreCommand::class))->getAttributes()[0]->newInstance()->name);
		self::assertSame('iikiti:content:search-replace', (new \ReflectionClass(SearchReplaceCommand::class))->getAttributes()[0]->newInstance()->name);
		self::assertSame('iikiti:content:revisions:prune', (new \ReflectionClass(RevisionsPruneCommand::class))->getAttributes()[0]->newInstance()->name);
	}
}
