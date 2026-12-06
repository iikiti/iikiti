<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Forms;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Forms\Spam\FormSpamFeedbackContext;
use iikiti\CMS\Forms\Spam\FormSpamFeedbackProviderInterface;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Entity\FormSubmission;
use iikiti\Extension\Forms\Message\DispatchSpamFeedback;
use iikiti\Extension\Forms\MessageHandler\DispatchSpamFeedbackHandler;
use iikiti\Extension\Forms\Repository\FormDefinitionRepository;
use iikiti\Extension\Forms\Repository\FormSubmissionRepository;
use iikiti\Extension\Forms\Spam\FormSpamConfigResolver;
use PHPUnit\Framework\TestCase;

final class FormSpamConfigResolverAndFeedbackTest extends TestCase
{
	public function testConfigResolverMergesSiteDefaultsAndFormOverrides(): void
	{
		$connection = self::createStub(Connection::class);
		$connection->method('fetchOne')->willReturn(json_encode([
			'spamThreshold' => 65,
			'blockedKeywords' => ['site-spam'],
			'allowedKeywords' => ['site-ok'],
		], JSON_THROW_ON_ERROR));

		$resolver = new FormSpamConfigResolver($connection, new DatabaseTableNameResolver($connection, 'public'));

		$resolved = $resolver->resolve(1, [
			'maxLinks' => 5,
			'blockedKeywords' => ['form-spam', 'SITE-SPAM'],
		]);

		self::assertSame(65, $resolved['spamThreshold']);
		self::assertSame(5, $resolved['maxLinks']);
		self::assertSame(['SITE-SPAM', 'form-spam'], $resolved['blockedKeywords']);
		self::assertSame(['site-ok'], $resolved['allowedKeywords']);
	}

	public function testFeedbackHandlerRoutesAndIsolatesProviderExceptions(): void
	{
		$submission = new FormSubmission(1, 10, 'contact', ['email' => 'a@example.com'])->
			setUserAgent('Mozilla/5.0')->
			setRefererUrl('https://example.com/contact');
		$ref = new \ReflectionProperty(FormSubmission::class, 'id');
		$ref->setValue($submission, 99);

		$subRepo = self::createStub(FormSubmissionRepository::class);
		$subRepo->method('findOneBy')->willReturn($submission);

		$formRepo = self::createStub(FormDefinitionRepository::class);
		$formRepo->method('find')->willReturn(new FormDefinition(1, 'contact', 'Contact'));

		$called = [];
		$throwingProvider = new class implements FormSpamFeedbackProviderInterface {
			public function getKey(): string
			{
				return 'broken';
			}

			public function reportSpam(FormSpamFeedbackContext $context): void
			{
				throw new \RuntimeException('boom');
			}

			public function reportHam(FormSpamFeedbackContext $context): void
			{
			}
		};

		$recordingProvider = new class($called) implements FormSpamFeedbackProviderInterface {
			/** @param array<string,mixed> $called */
			public function __construct(private array &$called)
			{
			}

			public function getKey(): string
			{
				return 'recorder';
			}

			public function reportSpam(FormSpamFeedbackContext $context): void
			{
				$this->called = [
					'type' => 'spam',
					'ua' => $context->userAgent,
					'ref' => $context->refererUrl,
				];
			}

			public function reportHam(FormSpamFeedbackContext $context): void
			{
				$this->called = ['type' => 'ham'];
			}
		};

		$handler = new DispatchSpamFeedbackHandler($subRepo, $formRepo, [$throwingProvider, $recordingProvider]);
		$handler(new DispatchSpamFeedback(1, 99, DispatchSpamFeedback::TYPE_SPAM));

		self::assertSame('spam', $called['type']);
		self::assertSame('Mozilla/5.0', $called['ua']);
		self::assertSame('https://example.com/contact', $called['ref']);
	}

	public function testFeedbackHandlerSkipsAnonymizedSubmissions(): void
	{
		$submission = new FormSubmission(1, 10, 'contact', ['anonymized' => true])->markAnonymized();
		$subRepo = self::createStub(FormSubmissionRepository::class);
		$subRepo->method('findOneBy')->willReturn($submission);
		$formRepo = self::createStub(FormDefinitionRepository::class);

		$provider = $this->createMock(FormSpamFeedbackProviderInterface::class);
		$provider->expects(self::never())->method('reportSpam');
		$provider->expects(self::never())->method('reportHam');

		$handler = new DispatchSpamFeedbackHandler($subRepo, $formRepo, [$provider]);
		$handler(new DispatchSpamFeedback(1, 99, DispatchSpamFeedback::TYPE_SPAM));
	}
}
