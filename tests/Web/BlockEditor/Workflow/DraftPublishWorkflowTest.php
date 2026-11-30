<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Web\BlockEditor\Workflow;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\TemplateRepository;
use iikiti\CMS\Web\BlockEditor\Workflow\DraftPublishWorkflow;
use iikiti\Extension\Forms\BlockEditor\FormBlockTreeValidator;
use PHPUnit\Framework\TestCase;

final class DraftPublishWorkflowTest extends TestCase
{
	private function template(int $id = 1): Template
	{
		$t = new Template();
		$t->setSiteId(1);
		$ref = (new \ReflectionClass(DbObject::class))->getProperty('properties');
		$ref->setValue($t, new ArrayCollection());
		$idProp = (new \ReflectionClass(DbObject::class))->getProperty('id');
		$idProp->setValue($t, $id);

		return $t;
	}

	private function workflow(Template $template): DraftPublishWorkflow
	{
		$repo = self::createStub(TemplateRepository::class);
		$repo->method('find')->willReturn($template);
		$em = self::createStub(EntityManagerInterface::class);
		$em->method('getRepository')->willReturn($repo);

		return new DraftPublishWorkflow($em, [new FormBlockTreeValidator()]);
	}

	private function user(): User
	{
		return self::createStub(User::class);
	}

	public function testSaveWritesDraftAndBumpsVersion(): void
	{
		$template = $this->template();
		$workflow = $this->workflow($template);

		$result = $workflow->save('template', 1, ['main' => [['type' => 'container', 'children' => [['type' => 'text']]]]], null, $this->user());

		self::assertTrue($result['ok']);
		self::assertSame(1, $result['version']);
		self::assertSame(['main' => [['type' => 'container', 'children' => [['type' => 'text']]]]], $template->getBlocksDraft());
		self::assertSame(1, $template->getDraftVersion());
	}

	public function testSaveRejectsInvalidFormHierarchy(): void
	{
		$workflow = $this->workflow($this->template());
		$tree = ['main' => [[
			'type' => 'container',
			'children' => [['type' => 'form', 'children' => [['type' => 'legend']]]],
		]]];

		$result = $workflow->save('template', 1, $tree, null, $this->user());

		self::assertFalse($result['ok']);
		self::assertSame('Form, fieldset, and legend blocks must follow the allowed form hierarchy.', $result['error'] ?? null);
		self::assertSame(['region' => 'main', 'index' => 0, 'type' => 'legend'], $result['violations'][0]);
	}

	public function testSaveConflictsOnStaleVersion(): void
	{
		$template = $this->template();
		$template->setProperty('draft_version', 3);
		$workflow = $this->workflow($template);

		$result = $workflow->save('template', 1, ['main' => []], '2', $this->user());

		self::assertFalse($result['ok']);
		self::assertTrue($result['conflict']);
		self::assertSame(3, $result['version']);
	}

	public function testSaveSucceedsWithMatchingVersion(): void
	{
		$template = $this->template();
		$template->setProperty('draft_version', 3);
		$workflow = $this->workflow($template);

		$result = $workflow->save('template', 1, ['main' => []], '3', $this->user());

		self::assertTrue($result['ok']);
		self::assertSame(4, $result['version']);
	}

	public function testPublishCopiesDraftToPublished(): void
	{
		$template = $this->template();
		$template->setProperty('draft_version', 4);
		$template->setProperty('blocks_draft', ['main' => [['type' => 'text']]]);
		$workflow = $this->workflow($template);

		$result = $workflow->publish('template', 1, $this->user());

		self::assertSame(['ok' => true, 'version' => 5], $result);
		self::assertSame(['main' => [['type' => 'text']]], $template->getBlocks());
		self::assertSame(5, $template->getDraftVersion());
	}
}
