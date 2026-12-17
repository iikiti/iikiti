<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Mfa;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Authentication\MfaUserConfiguration;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SudoModeGuard;
use iikiti\Extension\MfaBackupCodes\Controller\BackupCodeManagementController;
use iikiti\Extension\MfaBackupCodes\Service\BackupCodeGenerator;
use iikiti\Extension\MfaEmail\Controller\EmailMfaManagementController;
use iikiti\Extension\MfaTotp\Controller\TotpManagementController;
use iikiti\Extension\MfaTotp\Strategy\TotpTokenStrategy;
use OTPHP\TOTP;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class MfaSelfServiceManagementTest extends TestCase
{
	private function createLimiter(): RateLimiterFactory
	{
		return new RateLimiterFactory([
			'id' => 'mfa_manage_test',
			'policy' => 'sliding_window',
			'limit' => 10,
			'interval' => '1 minute',
		], new InMemoryStorage());
	}

	private function createSecurity(User $user, bool $recentAuth = true): Security
	{
		$decision = new AccessDecision();
		$decision->isGranted = $recentAuth;
		$security = self::createStub(Security::class);
		$security->method('getUser')->willReturn($user);
		$security->method('isGranted')->willReturn(true);
		$security->method('getAccessDecision')->willReturn($decision);

		return $security;
	}

	private function createCsrf(bool $valid = true): CsrfTokenManagerInterface
	{
		$csrf = self::createStub(CsrfTokenManagerInterface::class);
		$csrf->method('getToken')->willReturn(new CsrfToken('mfa_manage', 'valid-token'));
		$csrf->method('isTokenValid')->willReturn($valid);

		return $csrf;
	}

	private function createActiveChecker(): PluginActivationChecker
	{
		$registry = new PluginRegistry();
		$registry->add(new PluginManifest('TOTP', 'iikiti-mfa-totp', 'iikiti\\Extension\\MfaTotp', 'iikiti\\Extension\\MfaTotp\\MfaTotpBundle', '1.0.0', '^1.0', activationMode: PluginManifest::ACTIVATION_DEFAULT_ON));
		$registry->add(new PluginManifest('Email', 'iikiti-mfa-email', 'iikiti\\Extension\\MfaEmail', 'iikiti\\Extension\\MfaEmail\\MfaEmailBundle', '1.0.0', '^1.0', activationMode: PluginManifest::ACTIVATION_DEFAULT_ON));
		$registry->add(new PluginManifest('Backup', 'iikiti-mfa-backup-codes', 'iikiti\\Extension\\MfaBackupCodes', 'iikiti\\Extension\\MfaBackupCodes\\MfaBackupCodesBundle', '1.0.0', '^1.0', activationMode: PluginManifest::ACTIVATION_DEFAULT_ON));

		return new PluginActivationChecker($registry, self::createStub(SiteRegistry::class));
	}

	private function createGate(Security $security): MfaAuthenticationGate
	{
		return new MfaAuthenticationGate($security, self::createStub(TokenStorageInterface::class));
	}

	public function testTotpEnrollStartConfirmAndDisableLifecycle(): void
	{
		$user = new User();
		$user->setProperty('emails', ['alice@example.com']);
		$security = $this->createSecurity($user, true);

		$em = $this->createMock(EntityManagerInterface::class);
		$em->expects(self::exactly(2))->method('flush');

		$audit = $this->createMock(AuditRecorder::class);
		$audit->expects(self::exactly(2))->method('record');

		$controller = new TotpManagementController(
			$security,
			$this->createGate($security),
			new SudoModeGuard($security),
			$this->createCsrf(true),
			$this->createActiveChecker(),
			new TotpTokenStrategy(),
			$em,
			$audit,
			$this->createLimiter(),
		);

		$session = new Session(new MockArraySessionStorage());
		$startReq = Request::create('/api/auth/mfa/totp/enroll/start', 'POST');
		$startReq->headers->set('X-CSRF-Token', 'valid-token');
		$startReq->setSession($session);

		$startRes = $controller->enrollStart($startReq);
		self::assertSame(200, $startRes->getStatusCode());
		$startData = json_decode((string) $startRes->getContent(), true);
		self::assertNotEmpty($startData['secret']);
		self::assertStringStartsWith('otpauth://totp/', $startData['provisioningUri']);

		$validCode = TOTP::createFromSecret($startData['secret'])->now();
		$confirmReq = Request::create('/api/auth/mfa/totp/enroll/confirm', 'POST', [], [], [], [], json_encode(['code' => $validCode], JSON_THROW_ON_ERROR));
		$confirmReq->headers->set('X-CSRF-Token', 'valid-token');
		$confirmReq->setSession($session);

		$confirmRes = $controller->enrollConfirm($confirmReq);
		self::assertSame(200, $confirmRes->getStatusCode());
		$prefs = $user->getMultifactorPreferences() ?? [];
		self::assertTrue($prefs[MfaUserConfiguration::KEY_ENABLED]);
		self::assertContains(MfaUserConfiguration::METHOD_TOTP, $prefs[MfaUserConfiguration::KEY_METHODS]);

		$disableReq = Request::create('/api/auth/mfa/totp', 'DELETE');
		$disableReq->headers->set('X-CSRF-Token', 'valid-token');
		$disableRes = $controller->disable($disableReq);
		self::assertSame(200, $disableRes->getStatusCode());
		$prefsAfter = $user->getMultifactorPreferences() ?? [];
		self::assertFalse($prefsAfter[MfaUserConfiguration::KEY_ENABLED]);
		self::assertArrayNotHasKey(MfaUserConfiguration::KEY_TOTP_SECRET, $prefsAfter);
	}

	public function testEmailMfaRequiresValidEmailAndEnforcesSudoMode(): void
	{
		$user = new User();
		$security = $this->createSecurity($user, false);

		$controller = new EmailMfaManagementController(
			$security,
			$this->createGate($security),
			new SudoModeGuard($security),
			$this->createCsrf(true),
			$this->createActiveChecker(),
			self::createStub(EntityManagerInterface::class),
			self::createStub(AuditRecorder::class),
			$this->createLimiter(),
		);

		$req = Request::create('/api/auth/mfa/email/enable', 'POST');
		$req->headers->set('X-CSRF-Token', 'valid-token');

		$this->expectException(AccessDeniedException::class);
		$controller->enable($req);
	}

	public function testBackupCodesRegenerateStoresHashesAndReturnsPlaintextOnce(): void
	{
		$user = new User();
		$user->setMultifactorPreferences([
			MfaUserConfiguration::KEY_ENABLED => true,
			MfaUserConfiguration::KEY_METHODS => [MfaUserConfiguration::METHOD_EMAIL],
		]);
		$security = $this->createSecurity($user, true);

		$em = $this->createMock(EntityManagerInterface::class);
		$em->expects(self::once())->method('flush');

		$controller = new BackupCodeManagementController(
			$security,
			$this->createGate($security),
			new SudoModeGuard($security),
			$this->createCsrf(true),
			$this->createActiveChecker(),
			new BackupCodeGenerator(['cost' => 4]),
			$em,
			self::createStub(AuditRecorder::class),
			$this->createLimiter(),
		);

		$req = Request::create('/api/auth/mfa/backup-codes/regenerate', 'POST');
		$req->headers->set('X-CSRF-Token', 'valid-token');

		$res = $controller->regenerate($req);
		self::assertSame(200, $res->getStatusCode());
		$data = json_decode((string) $res->getContent(), true);
		self::assertCount(10, $data['codes']);
		self::assertSame(10, $data['remainingCount']);

		$prefs = $user->getMultifactorPreferences() ?? [];
		self::assertCount(10, $prefs[MfaUserConfiguration::KEY_BACKUP_CODES]);
		self::assertTrue(password_verify($data['codes'][0], $prefs[MfaUserConfiguration::KEY_BACKUP_CODES][0]));
	}
}
