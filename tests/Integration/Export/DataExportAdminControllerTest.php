<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Export;

use iikiti\CMS\Controller\Api\Admin\DataExportAdminController;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class DataExportAdminControllerTest extends KernelTestCase
{
	private DataExportAdminController $controller;
	private TokenStorageInterface $tokenStorage;

	protected function setUp(): void
	{
		self::bootKernel();
		$this->controller = self::getContainer()->get(DataExportAdminController::class);
		$this->tokenStorage = self::getContainer()->get(TokenStorageInterface::class);

		$site = new Site();
		new \ReflectionProperty(Site::class, 'id')->setValue($site, 1);
		new \ReflectionProperty(SiteRegistry::class, 'siteStack')->setValue(null, new \SplStack());
		new \ReflectionProperty(SiteRegistry::class, 'initialized')->setValue(null, true);
		SiteRegistry::pushSite($site);
	}

	protected function tearDown(): void
	{
		$this->tokenStorage->setToken(null);
		parent::tearDown();
	}

	/**
	 * @param list<string> $globalRoles
	 * @param list<string> $siteRoles
	 */
	private function actAs(int $userId, array $globalRoles, array $siteRoles): void
	{
		$user = new User();
		new \ReflectionProperty(User::class, 'id')->setValue($user, $userId);
		$user->setProperty('username', 'exp-test-'.$userId);

		$userRef = new \ReflectionClass(User::class);
		if ($userRef->hasMethod('setGlobalRoles')) {
			$user->setGlobalRoles($globalRoles);
		}
		$user->setProperty('roles', [0 => $globalRoles]);

		$allRoles = array_values(array_unique(array_merge($globalRoles, $siteRoles)));
		$token = new UsernamePasswordToken($user, 'main', $allRoles);
		$this->tokenStorage->setToken($token);
	}

	public function testSingleSiteAdminIsDeniedGlobalUsersDataset(): void
	{
		// Has ROLE_ADMIN on token (site-scoped) but NOT ROLE_SUPER_ADMIN/ROLE_SYSTEM globally.
		$this->actAs(90001, ['ROLE_USER'], ['ROLE_ADMIN']);

		$res = $this->controller->preview(Request::create(
			'/api/admin/exports/preview',
			'POST',
			server: ['CONTENT_TYPE' => 'application/json'],
			content: json_encode(['dataset' => 'users', 'mode' => 'all'], JSON_THROW_ON_ERROR),
		));

		self::assertSame(403, $res->getStatusCode());
	}

	public function testGlobalSuperAdminCanPreviewUsersWithCustomLimit(): void
	{
		$this->actAs(90002, ['ROLE_SUPER_ADMIN'], []);

		$res = $this->controller->preview(Request::create(
			'/api/admin/exports/preview',
			'POST',
			server: ['CONTENT_TYPE' => 'application/json'],
			content: json_encode(['dataset' => 'users', 'mode' => 'all', 'limit' => 2], JSON_THROW_ON_ERROR),
		));

		self::assertSame(200, $res->getStatusCode());
		$body = json_decode((string) $res->getContent(), true, flags: JSON_THROW_ON_ERROR);
		self::assertSame('users', $body['dataset']);
		self::assertLessThanOrEqual(2, count($body['sampleRows']));
	}

	public function testErrorResponsesForBadJsonUnknownDatasetAndInvalidCondition(): void
	{
		$this->actAs(90003, ['ROLE_SUPER_ADMIN'], []);

		$badJson = $this->controller->preview(Request::create(
			'/api/admin/exports/preview',
			'POST',
			server: ['CONTENT_TYPE' => 'application/json'],
			content: '{not-json',
		));
		self::assertSame(400, $badJson->getStatusCode());

		$unknown = $this->controller->preview(Request::create(
			'/api/admin/exports/preview',
			'POST',
			server: ['CONTENT_TYPE' => 'application/json'],
			content: json_encode(['dataset' => 'does_not_exist'], JSON_THROW_ON_ERROR),
		));
		self::assertSame(404, $unknown->getStatusCode());

		$invalidMode = $this->controller->download(Request::create(
			'/api/admin/exports/download',
			'POST',
			server: ['CONTENT_TYPE' => 'application/json'],
			content: json_encode(['dataset' => 'digital_assets', 'mode' => 'bogus'], JSON_THROW_ON_ERROR),
		));
		self::assertSame(422, $invalidMode->getStatusCode());
	}

	public function testDownloadReturnsSecurityHeadersAndJsonEnvelope(): void
	{
		$conn = self::getContainer()->get(\Doctrine\DBAL\Connection::class);
		$tables = self::getContainer()->get(\iikiti\CMS\Doctrine\DatabaseTableNameResolver::class);
		$existingUserId = $conn->fetchOne(sprintf("SELECT id FROM %s WHERE type = 'user' LIMIT 1", $tables->resolve('objects')));
		$this->actAs(false !== $existingUserId ? (int) $existingUserId : 90004, ['ROLE_SUPER_ADMIN'], []);

		$res = $this->controller->download(Request::create(
			'/api/admin/exports/download',
			'POST',
			server: ['CONTENT_TYPE' => 'application/json'],
			content: json_encode(['dataset' => 'digital_assets', 'format' => 'json', 'mode' => 'all'], JSON_THROW_ON_ERROR),
		));

		self::assertSame(200, $res->getStatusCode(), (string) $res->getContent());
		self::assertSame('application/json; charset=utf-8', $res->headers->get('Content-Type'));
		self::assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
		self::assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));

		ob_start();
		$res->sendContent();
		$decoded = json_decode((string) ob_get_clean(), true, flags: JSON_THROW_ON_ERROR);
		self::assertSame('digital_assets', $decoded['dataset']);
		self::assertIsArray($decoded['items']);
	}
}
