<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Controller\Api\UserProfileController;
use iikiti\CMS\Entity\Object\User;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class UserProfileControllerTest extends TestCase
{
	private function createLimiter(): RateLimiterFactory
	{
		return new RateLimiterFactory([
			'id' => 'user_profile_write_test',
			'policy' => 'sliding_window',
			'limit' => 15,
			'interval' => '1 minute',
		], new InMemoryStorage());
	}

	public function testMeReturnsAuthenticatedUserProfile(): void
	{
		$user = new User();
		$user->setProperty('emails', ['alice@example.com']);
		$user->setPreferredLocale('en-US');
		$user->setTimeZone('America/New_York');

		$security = self::createStub(Security::class);
		$security->method('getUser')->willReturn($user);

		$controller = new UserProfileController(
			self::createStub(EntityManagerInterface::class),
			$security,
			self::createStub(AuditRecorder::class),
			$this->createLimiter(),
		);

		$response = $controller->me();

		self::assertSame(200, $response->getStatusCode());
		self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
		$data = json_decode((string) $response->getContent(), true);
		self::assertSame(['alice@example.com'], $data['emails']);
		self::assertSame('en-US', $data['locale']);
		self::assertSame('America/New_York', $data['timeZone']);
	}

	public function testUpdateProfileUpdatesAllowedFieldsAndAudits(): void
	{
		$user = new User();
		$user->setProperty('emails', ['old@example.com']);

		$security = self::createStub(Security::class);
		$security->method('getUser')->willReturn($user);

		$em = $this->createMock(EntityManagerInterface::class);
		$em->expects(self::once())->method('flush');

		$audit = $this->createMock(AuditRecorder::class);
		$audit->expects(self::once())->method('record');

		$controller = new UserProfileController($em, $security, $audit, $this->createLimiter());

		$response = $controller->updateProfile(Request::create(
			'/api/user/profile',
			'PATCH',
			[],
			[],
			[],
			[],
			json_encode(['email' => 'new@example.com', 'locale' => 'fr-CA', 'timeZone' => 'UTC'], JSON_THROW_ON_ERROR),
		));

		self::assertSame(200, $response->getStatusCode());
		self::assertSame(['new@example.com'], $user->getEmails());
		self::assertSame('fr-CA', $user->getPreferredLocale()?->getTag());
		self::assertSame('UTC', $user->getTimeZone()?->getId());
	}

	public function testUpdateProfileRejectsPrivilegeEscalationFields(): void
	{
		$user = new User();
		$security = self::createStub(Security::class);
		$security->method('getUser')->willReturn($user);

		$em = $this->createMock(EntityManagerInterface::class);
		$em->expects(self::never())->method('flush');

		$controller = new UserProfileController(
			$em,
			$security,
			self::createStub(AuditRecorder::class),
			$this->createLimiter(),
		);

		$response = $controller->updateProfile(Request::create(
			'/api/user/profile',
			'PATCH',
			[],
			[],
			[],
			[],
			json_encode(['roles' => ['ROLE_SUPER_ADMIN']], JSON_THROW_ON_ERROR),
		));

		self::assertSame(403, $response->getStatusCode());
	}

	public function testUpdateProfileRejectsInvalidEmail(): void
	{
		$user = new User();
		$security = self::createStub(Security::class);
		$security->method('getUser')->willReturn($user);

		$controller = new UserProfileController(
			self::createStub(EntityManagerInterface::class),
			$security,
			self::createStub(AuditRecorder::class),
			$this->createLimiter(),
		);

		$response = $controller->updateProfile(Request::create(
			'/api/user/profile',
			'PATCH',
			[],
			[],
			[],
			[],
			json_encode(['email' => 'not-an-email'], JSON_THROW_ON_ERROR),
		));

		self::assertSame(422, $response->getStatusCode());
	}
}
