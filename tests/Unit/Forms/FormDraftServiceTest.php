<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Forms;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Entity\FormDraft;
use iikiti\Extension\Forms\Repository\FormDraftRepository;
use iikiti\Extension\Forms\Service\FormDraftService;
use iikiti\Extension\Forms\Service\FormSubmissionTokenService;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;

final class FormDraftServiceTest extends TestCase
{
	public function testSaveDraftFailsClosedWhenDisabled(): void
	{
		$form = new FormDefinition(1, 'app', 'Application');
		$em = $this->createStub(EntityManagerInterface::class);
		$secrets = new \ReflectionClass(SecretsApi::class)->newInstanceWithoutConstructor();
		$tokens = new FormSubmissionTokenService(
			$secrets,
			$em,
			$this->createStub(CacheItemPoolInterface::class),
		);
		$draftRepo = new \ReflectionClass(FormDraftRepository::class)->newInstanceWithoutConstructor();
		$service = new FormDraftService(
			$em,
			$draftRepo,
			$tokens,
			$this->createStub(AuditRecorder::class),
		);

		$this->expectException(\DomainException::class);
		$service->saveDraft($form, ['name' => 'Test']);
	}

	public function testCompleteDraftRotatesTokenHashSoItCannotBeReplayed(): void
	{
		$draft = new FormDraft(1, 10, str_repeat('a', 64), ['name' => 'Test'], new \DateTimeImmutable('+7 days'));
		$originalHash = $draft->getTokenHash();

		$draft->markCompleted(99, str_repeat('b', 64));

		self::assertSame(FormDraft::STATUS_COMPLETED, $draft->getStatus());
		self::assertSame(99, $draft->getCompletedSubmissionId());
		self::assertNotSame($originalHash, $draft->getTokenHash());
		self::assertNull($draft->getPipelineState());
	}

	public function testSanitizePayloadRecursivelyStripsPasswordAndPaymentFieldsInsideRepeaters(): void
	{
		$form = new FormDefinition(1, 'app', 'Application');
		$form->setFieldsSchema([
			['name' => 'title', 'type' => 'text'],
			['name' => 'pw', 'type' => 'password'],
			['name' => 'fee', 'type' => 'payment'],
			[
				'name' => 'members',
				'type' => 'repeater',
				'fields' => [
					['name' => 'member_name', 'type' => 'text'],
					['name' => 'member_pw', 'type' => 'password'],
				],
			],
		]);

		$em = $this->createStub(EntityManagerInterface::class);
		$secrets = new \ReflectionClass(SecretsApi::class)->newInstanceWithoutConstructor();
		$tokens = new FormSubmissionTokenService($secrets, $em, $this->createStub(CacheItemPoolInterface::class));
		$service = new FormDraftService($em, new \ReflectionClass(FormDraftRepository::class)->newInstanceWithoutConstructor(), $tokens, $this->createStub(AuditRecorder::class));

		$method = new \ReflectionMethod($service, 'sanitizePayload');
		$cleaned = $method->invoke($service, $form, [
			'title' => 'Team',
			'pw' => 'top-secret',
			'fee' => ['amountMinor' => 500],
			'_internal' => 'nope',
			'members' => [
				['member_name' => 'Alice', 'member_pw' => 'hunter2'],
			],
		]);

		self::assertSame([
			'title' => 'Team',
			'members' => [
				['member_name' => 'Alice'],
			],
		], $cleaned);
	}
}
