<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\ContentHealth;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Consent\ConsentBaselineSnapshot;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\ContentHealth\Entity\ContentHealthConsentDriftIssue;
use iikiti\Extension\ContentHealth\Service\ConsentDrift\CspDriftCorrelator;
use iikiti\Extension\ContentHealth\Service\ConsentDrift\LivePageConsentDriftScanner;
use iikiti\Extension\ContentHealth\Service\InternalLinkChecker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class ConsentDriftScannerTest extends TestCase
{
	public function testBaselineSnapshotMatchingAndMerge(): void
	{
		$a = new ConsentBaselineSnapshot(
			cookiePatterns: ['_ga*', 'iikiti_session'],
			storageKeyPatterns: [['storage' => 'localStorage', 'pattern' => 'theme_*']],
			allowedOrigins: ['youtube.com', '*.cdn.example.com'],
		);
		$b = new ConsentBaselineSnapshot(
			cookiePatterns: ['consent_state'],
			allowedOrigins: ['fonts.googleapis.com'],
		);
		$merged = $a->merge($b);

		self::assertTrue($merged->matchesCookie('_ga_12345'));
		self::assertTrue($merged->matchesCookie('consent_state'));
		self::assertFalse($merged->matchesCookie('_fbp'));

		self::assertTrue($merged->matchesStorageKey('localStorage', 'theme_mode'));
		self::assertFalse($merged->matchesStorageKey('sessionStorage', 'theme_mode'));

		self::assertTrue($merged->matchesOrigin('https://www.youtube.com/embed/abc'));
		self::assertTrue($merged->matchesOrigin('https://assets.cdn.example.com/app.js'));
		self::assertTrue($merged->matchesOrigin('https://fonts.googleapis.com/css2'));
		self::assertFalse($merged->matchesOrigin('https://evil-tracker.example.net'));
	}

	public function testLiveScannerDetectsSetCookieDomCssAndInlineJsAst(): void
	{
		$scanner = new LivePageConsentDriftScanner(
			$this->createStub(HttpKernelInterface::class),
			$this->createStub(TokenStorageInterface::class),
			new InternalLinkChecker(
				$this->createStub(EntityManagerInterface::class),
				new DatabaseTableNameResolver($this->createStub(Connection::class)),
			),
		);

		$baseline = new ConsentBaselineSnapshot(
			cookiePatterns: ['PHPSESSID'],
			storageKeyPatterns: [['storage' => 'localStorage', 'pattern' => 'allowed_key']],
			allowedOrigins: ['trusted.example.com'],
		);

		$html = <<<'HTML'
			<!doctype html>
			<html>
			<head>
				<script src="https://trusted.example.com/ok.js"></script>
				<script src="https://undeclared-script.test/app.js"></script>
				<style>@import url('https://undeclared-css.test/style.css');</style>
			</head>
			<body>
				<iframe src="https://undeclared-embed.test/widget"></iframe>
				<script>
					document.cookie = "_fbp=fb.1.123; path=/";
					localStorage.setItem('allowed_key', '1');
					localStorage.setItem('drift_key', '2');
					sessionStorage.setItem('sess_drift', '3');
					fetch('https://undeclared-fetch.test/collect');
					navigator.sendBeacon('https://undeclared-beacon.test/ping');
					const gtm = 'https://www.googletagmanager.com/gtm.js?id=GTM-XXXX';
				</script>
			</body>
			</html>
			HTML;

		$findings = $scanner->inspectResponse(
			'/landing',
			'site.example.com',
			['PHPSESSID=abc; HttpOnly', 'tracking_id=xyz; Path=/'],
			$html,
			$baseline,
		);

		$identifiers = array_column($findings, 'identifier');
		self::assertNotContains('PHPSESSID', $identifiers);
		self::assertNotContains('localStorage:allowed_key', $identifiers);
		self::assertNotContains('https://trusted.example.com', $identifiers);

		self::assertContains('tracking_id', $identifiers);
		self::assertContains('_fbp', $identifiers);
		self::assertContains('localStorage:drift_key', $identifiers);
		self::assertContains('sessionStorage:sess_drift', $identifiers);
		self::assertContains('https://undeclared-script.test', $identifiers);
		self::assertContains('https://undeclared-css.test', $identifiers);
		self::assertContains('https://undeclared-embed.test', $identifiers);
		self::assertContains('https://undeclared-fetch.test', $identifiers);
		self::assertContains('https://undeclared-beacon.test', $identifiers);
		self::assertContains('https://www.googletagmanager.com', $identifiers);
	}

	public function testCspDriftCorrelatorReturnsEmptyWhenAggregatorAbsent(): void
	{
		$correlator = new CspDriftCorrelator(null, null);
		$result = $correlator->correlateForSite(1, ConsentBaselineSnapshot::empty());

		self::assertSame(0, $result['reportsCorrelated']);
		self::assertSame([], $result['findings']);
	}

	public function testDriftIssueFingerprintIsDeterministic(): void
	{
		$fp1 = ContentHealthConsentDriftIssue::computeFingerprint(1, 'undeclared_cookie', '_ga', null);
		$fp2 = ContentHealthConsentDriftIssue::computeFingerprint(1, 'UNDECLARED_COOKIE', '_GA', '');
		$fp3 = ContentHealthConsentDriftIssue::computeFingerprint(2, 'undeclared_cookie', '_ga', null);

		self::assertSame($fp1, $fp2);
		self::assertNotSame($fp1, $fp3);
	}

	public function testPlaywrightSsrfGuardBlocksPrivateAndLoopbackIps(): void
	{
		self::assertFalse(\iikiti\Extension\ContentHealth\Service\ConsentDrift\PlaywrightConsentScanner::isPublicHost('localhost'));
		self::assertFalse(\iikiti\Extension\ContentHealth\Service\ConsentDrift\PlaywrightConsentScanner::isPublicHost('127.0.0.1'));
		self::assertFalse(\iikiti\Extension\ContentHealth\Service\ConsentDrift\PlaywrightConsentScanner::isPublicHost('169.254.169.254'));
		self::assertFalse(\iikiti\Extension\ContentHealth\Service\ConsentDrift\PlaywrightConsentScanner::isPublicHost('10.0.0.5'));
		self::assertFalse(\iikiti\Extension\ContentHealth\Service\ConsentDrift\PlaywrightConsentScanner::isPublicHost('100.64.0.1'));
		self::assertFalse(\iikiti\Extension\ContentHealth\Service\ConsentDrift\PlaywrightConsentScanner::isPublicHost('192.168.1.1'));
		self::assertFalse(\iikiti\Extension\ContentHealth\Service\ConsentDrift\PlaywrightConsentScanner::isPublicHost('::1'));
		self::assertFalse(\iikiti\Extension\ContentHealth\Service\ConsentDrift\PlaywrightConsentScanner::isPublicIp('fe80::1'));
		self::assertFalse(\iikiti\Extension\ContentHealth\Service\ConsentDrift\PlaywrightConsentScanner::isPublicIp('fc00::1'));
		self::assertFalse(\iikiti\Extension\ContentHealth\Service\ConsentDrift\PlaywrightConsentScanner::isPublicIp('fd12::1'));
		self::assertFalse(\iikiti\Extension\ContentHealth\Service\ConsentDrift\PlaywrightConsentScanner::isPublicIp('::ffff:127.0.0.1'));
		self::assertFalse(\iikiti\Extension\ContentHealth\Service\ConsentDrift\PlaywrightConsentScanner::isPublicIp('::ffff:169.254.169.254'));
		self::assertTrue(\iikiti\Extension\ContentHealth\Service\ConsentDrift\PlaywrightConsentScanner::isPublicIp('93.184.216.34'));
		self::assertTrue(\iikiti\Extension\ContentHealth\Service\ConsentDrift\PlaywrightConsentScanner::isPublicIp('2606:2800:220:1:248:1893:25c8:1946'));
	}
}
