<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Forms;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Repository\FormRevisionRepository;
use iikiti\Extension\Forms\Service\FormConcurrencyService;
use iikiti\Extension\Forms\Service\FormConditionEvaluator;
use iikiti\Extension\Forms\Service\FormConfirmationResolver;
use iikiti\Extension\Forms\Service\FormRevisionService;
use PHPUnit\Framework\TestCase;

final class FormRevisionAndConcurrencyUnitTest extends TestCase
{
	public function testEtagAndIfMatchParsing(): void
	{
		$form = new FormDefinition(1, 'contact', 'Contact Us');
		self::assertSame('W/"form-0-v1-e0"', $form->computeEtag());

		$form->incrementVersion()->incrementContentEpoch();
		self::assertSame(2, $form->getVersion());
		self::assertSame(1, $form->getContentEpoch());
		self::assertSame('W/"form-0-v2-e1"', $form->computeEtag());

		self::assertSame(2, FormConcurrencyService::parseIfMatchVersion($form->computeEtag()));
		self::assertSame(9, FormConcurrencyService::parseIfMatchVersion('9'));
		self::assertNull(FormConcurrencyService::parseIfMatchVersion('invalid'));
	}

	public function testStructuredFormDiffDetectsMetadataFieldsAndConfigChanges(): void
	{
		$connection = self::createStub(Connection::class);
		$tableNames = new DatabaseTableNameResolver($connection);
		$service = new FormRevisionService(
			self::createStub(EntityManagerInterface::class),
			$connection,
			$tableNames,
			self::createStub(FormRevisionRepository::class),
			new FormConfirmationResolver($connection, $tableNames, new FormConditionEvaluator()),
			self::createStub(AuditRecorder::class),
		);

		$from = [
			'title' => 'Old Title',
			'status' => 'active',
			'fieldsSchema' => [
				['id' => 'f1', 'label' => 'Name', 'type' => 'text'],
				['id' => 'f2', 'label' => 'Email', 'type' => 'email'],
			],
			'spamConfig' => ['spamThreshold' => 50],
		];
		$to = [
			'title' => 'New Title',
			'status' => 'active',
			'fieldsSchema' => [
				['id' => 'f2', 'label' => 'Work Email', 'type' => 'email'],
				['id' => 'f1', 'label' => 'Name', 'type' => 'text'],
				['id' => 'f3', 'label' => 'Message', 'type' => 'textarea'],
			],
			'spamConfig' => ['spamThreshold' => 75],
		];

		$diff = $service->diff($from, $to);
		self::assertArrayHasKey('title', $diff['metadata']);
		self::assertCount(1, $diff['fields']['added']);
		self::assertSame('f3', $diff['fields']['added'][0]['id']);
		self::assertCount(1, $diff['fields']['modified']);
		self::assertSame('f2', $diff['fields']['modified'][0]['id']);
		self::assertTrue($diff['fields']['reordered']);
		self::assertArrayHasKey('spamConfig', $diff['configs']);
	}
}
