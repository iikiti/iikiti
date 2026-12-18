<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\EditorialComments;

use iikiti\CMS\Content\Publishing\PrePublishCheckViolation;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Registry\ApplicationRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EditorialComments\Publishing\EditorialCommentsPrePublishCheck;
use iikiti\Extension\EditorialComments\Repository\EditorialCommentThreadRepository;
use iikiti\Extension\EditorialComments\Service\EditorialCommentsSettings;
use PHPUnit\Framework\TestCase;

final class EditorialCommentsPrePublishCheckTest extends TestCase
{
	public function testSkipsCronScheduledTransitionAndWarnPolicy(): void
	{
		$site = new Site();
		new \ReflectionProperty($site, 'id')->setValue($site, 3);
		$page = new Page();
		new \ReflectionProperty($page, 'id')->setValue($page, 42);

		$checker = $this->activeChecker();
		$threads = self::createStub(EditorialCommentThreadRepository::class);
		$threads->method('countOpenForTarget')->willReturn(2);

		$check = new EditorialCommentsPrePublishCheck($checker, new EditorialCommentsSettings(), $threads);

		self::assertSame([], $check->check($page, $site, new User(), 'publish_scheduled'));
		self::assertSame([], $check->check($page, $site, new User(), 'approve'));
	}

	public function testBlocksWhenPolicyIsBlockAndOpenThreadsExist(): void
	{
		$site = new Site();
		new \ReflectionProperty($site, 'id')->setValue($site, 3);
		$site->getConfiguration()->setPluginConfiguration('iikiti-editorial-comments', [
			'unresolvedPublishPolicy' => 'block',
		]);

		$page = new Page();
		new \ReflectionProperty($page, 'id')->setValue($page, 42);

		$checker = $this->activeChecker();
		$threads = self::createStub(EditorialCommentThreadRepository::class);
		$threads->method('countOpenForTarget')->willReturn(2);

		$check = new EditorialCommentsPrePublishCheck($checker, new EditorialCommentsSettings(), $threads);
		$violations = $check->check($page, $site, new User(), 'approve');

		self::assertCount(1, $violations);
		self::assertSame(PrePublishCheckViolation::SEVERITY_ERROR, $violations[0]->severity);
		self::assertTrue($violations[0]->isBlocking());
		self::assertSame('editorial_comments.unresolved_threads', $violations[0]->code);
	}

	private function activeChecker(): PluginActivationChecker
	{
		$registry = new PluginRegistry();
		$registry->add(PluginManifest::fromArray([
			'name' => 'Editorial Comments',
			'slug' => 'iikiti-editorial-comments',
			'namespace' => 'iikiti\\Extension\\EditorialComments',
			'bundle_class' => 'iikiti\\Extension\\EditorialComments\\EditorialCommentsBundle',
			'version' => '1.0.0',
			'iikiti_version' => '^1.0',
			'activation_mode' => 'default_on',
			'scope' => 'site',
			'primary_category' => 'content.collaboration',
		]));

		return new PluginActivationChecker(
			$registry,
			self::createStub(SiteRegistry::class),
			self::createStub(ApplicationRegistry::class),
		);
	}
}
