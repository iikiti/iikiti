<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Forms;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Forms\Spam\FormSpamContext;
use iikiti\CMS\Forms\Spam\FormSpamLayerResult;
use iikiti\Extension\Forms\Service\FormSubmissionTokenService;
use iikiti\Extension\Forms\Spam\FormSpamIdentifierService;
use iikiti\Extension\Forms\Spam\SpamIdentifierSpamLayer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class SpamIdentifierSpamLayerTest extends TestCase
{
	public function testFlagsSubmissionMatchingPreviousSpamEmail(): void
	{
		$connection = $this->createMock(Connection::class);
		$connection->expects(self::once())->
			method('fetchAllAssociative')->
			willReturn([
				['id' => 7, 'kind' => 'email', 'masked_hint' => 'sp***@example.com'],
			]);
		$connection->expects(self::once())->
			method('executeStatement')->
			willReturn(1);

		$service = $this->createService($connection);
		$layer = new SpamIdentifierSpamLayer($service);

		$ctx = new FormSpamContext(
			siteId: 1,
			formId: 5,
			formSlug: 'contact',
			formSpamConfig: ['knownSpammerCheckEnabled' => true],
			request: Request::create('/api/forms/submit/contact', 'POST'),
			normalizedPayload: ['email' => 'spammer@example.com', 'message' => 'Hello'],
			clientIp: '198.51.100.10',
			fieldsSchema: [['name' => 'email', 'type' => 'email']],
		);

		$result = $layer->evaluate($ctx);

		self::assertSame(FormSpamLayerResult::ACTION_FLAG_SPAM, $result->action);
		self::assertSame(60, $result->score);
		self::assertSame('known_spam_identifier', $result->code);
		self::assertStringContainsString('email', $result->detail);
	}

	public function testPassesWhenCheckDisabled(): void
	{
		$connection = $this->createMock(Connection::class);
		$connection->expects(self::never())->method('fetchAllAssociative');

		$layer = new SpamIdentifierSpamLayer($this->createService($connection));
		$ctx = new FormSpamContext(
			siteId: 1,
			formId: 5,
			formSlug: 'contact',
			formSpamConfig: ['knownSpammerCheckEnabled' => false],
			request: Request::create('/api/forms/submit/contact', 'POST'),
			normalizedPayload: ['email' => 'spammer@example.com'],
			clientIp: '198.51.100.10',
		);

		self::assertSame(FormSpamLayerResult::ACTION_PASS, $layer->evaluate($ctx)->action);
	}

	public function testRemoveForSubmissionOnlyPrunesIdentifiersLinkedToThatSubmission(): void
	{
		$connection = $this->createMock(Connection::class);
		$connection->expects(self::once())->
			method('fetchFirstColumn')->
			with(
				self::stringContains('RETURNING l.identifier_id'),
				['siteId' => 1, 'submissionId' => 42],
			)->
			willReturn([10, 11]);

		$connection->expects(self::once())->
			method('executeStatement')->
			with(
				self::stringContains('i.id IN (:ids)'),
				['siteId' => 1, 'source' => FormSpamIdentifierService::SOURCE_SUBMISSION, 'ids' => [10, 11]],
				self::anything(),
			)->
			willReturn(1);

		$service = $this->createService($connection);
		self::assertSame(1, $service->removeForSubmission(1, 42));
	}

	public function testAddManualRejectsInvalidSiteOrValue(): void
	{
		$service = $this->createService(self::createStub(Connection::class));

		$this->expectException(\InvalidArgumentException::class);
		$service->addManual(1, 'email', 'not-an-email');
	}

	private function createService(Connection $connection): FormSpamIdentifierService
	{
		$tableNames = new DatabaseTableNameResolver($connection, 'public');
		$tokens = new \ReflectionClass(FormSubmissionTokenService::class)->newInstanceWithoutConstructor();

		return new FormSpamIdentifierService(
			$connection,
			$tableNames,
			$tokens,
			static fn (int $siteId, string $kind, string $value): string => hash('sha256', $siteId.':'.$kind.':'.$value),
		);
	}
}
