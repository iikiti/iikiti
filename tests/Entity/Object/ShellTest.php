<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Entity\Object;

use Doctrine\Common\Collections\ArrayCollection;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Shell;
use PHPUnit\Framework\TestCase;

final class ShellTest extends TestCase
{
	private function shell(): Shell
	{
		$shell = new Shell();
		(new \ReflectionClass(DbObject::class))->getProperty('properties')->setValue($shell, new ArrayCollection());

		return $shell;
	}

	public function testDefaultsAreEnabledWithNoRulesOrBlocks(): void
	{
		$shell = $this->shell();

		self::assertSame('', $shell->getRole());
		self::assertSame(0, $shell->getPriority());
		self::assertTrue($shell->isEnabled());
		self::assertSame([], $shell->getDisplayRules());
		self::assertSame([], $shell->getBlocks());
	}

	public function testRoleIsNormalisedAndPersisted(): void
	{
		$shell = $this->shell();
		$shell->setRole('header');
		$shell->setPriority(5);
		$shell->setEnabled(false);

		self::assertSame('header', $shell->getRole());
		self::assertSame(5, $shell->getPriority());
		self::assertFalse($shell->isEnabled());
	}

	public function testRejectsUnknownRole(): void
	{
		$this->expectException(\InvalidArgumentException::class);

		$this->shell()->setRole('sidebar-typo');
	}

	public function testDisplayRulesRoundTrip(): void
	{
		$shell = $this->shell();
		$rules = [['rule' => 'site', 'config' => ['site_id' => 1]]];
		$shell->setDisplayRules($rules);

		self::assertSame($rules, $shell->getDisplayRules());
	}
}
