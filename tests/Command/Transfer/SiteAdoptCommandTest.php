<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Command\Transfer;

use iikiti\CMS\Command\Transfer\SiteAdoptCommand;
use iikiti\CMS\Transfer\Extraction\SiteAdoptionService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class SiteAdoptCommandTest extends TestCase
{
	public function testInitKeyGeneratesKeypairWithoutBundle(): void
	{
		$tester = new CommandTester(new SiteAdoptCommand(new SiteAdoptionService()));
		$exitCode = $tester->execute(['--init-key' => true]);

		self::assertSame(Command::SUCCESS, $exitCode);
		self::assertStringContainsString('RECIPIENT_PUBLIC_KEY=', $tester->getDisplay());
		self::assertStringContainsString('RECIPIENT_PRIVATE_KEY=', $tester->getDisplay());
	}

	public function testFailsClosedWhenRecipientKeysMissing(): void
	{
		putenv('RECIPIENT_PUBLIC_KEY');
		putenv('RECIPIENT_PRIVATE_KEY');
		unset($_ENV['RECIPIENT_PUBLIC_KEY'], $_ENV['RECIPIENT_PRIVATE_KEY']);

		$tester = new CommandTester(new SiteAdoptCommand(new SiteAdoptionService()));
		$exitCode = $tester->execute([
			'bundle' => '/tmp/nonexistent.bundle',
			'--source-key' => 'abc',
		]);

		self::assertSame(Command::FAILURE, $exitCode);
		self::assertStringContainsString('RECIPIENT_PUBLIC_KEY', $tester->getDisplay());
	}
}
