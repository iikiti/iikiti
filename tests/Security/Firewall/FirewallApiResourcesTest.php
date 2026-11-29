<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Security\Firewall;

use iikiti\CMS\Entity\Object\FirewallTrustedAutomation;
use iikiti\CMS\Security\Firewall\Bot\FirewallAutomationKeyring;
use iikiti\CMS\Security\Firewall\Bot\FirewallAutomationSecretCipher;
use iikiti\CMS\Security\Firewall\Admin\FirewallSiteScope;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\State\Mapper\FirewallTrustedAutomationMapper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Covers the API-facing guarantees that must hold regardless of transport: secrets are never
 * returned, and site-scoped requests are rejected for any site other than the request-host site.
 */
final class FirewallApiResourcesTest extends TestCase
{
	private const SECRET = 'supersecret-webhook-key-value';

	protected function setUp(): void
	{
		parent::setUp();
		$this->clearCurrentSite();
	}

	protected function tearDown(): void
	{
		$this->clearCurrentSite();
		parent::tearDown();
	}

	public function testStoredHmacSecretIsMaskedAndCiphertextNeverLeaks(): void
	{
		$cipher = new FirewallAutomationSecretCipher('test-kernel-secret');
		$automation = $this->automation('hmac');
		$automation->setSecretMaterial($cipher->encryptHmacSecret(self::SECRET));

		$resource = (new FirewallTrustedAutomationMapper())->toResource($automation);

		self::assertNull($resource->secret, 'The plaintext/write-only secret must never be returned.');
		self::assertTrue($resource->hasSecret, 'Output should report that a secret is stored.');
		self::assertStringNotContainsString(self::SECRET, json_encode($resource, JSON_THROW_ON_ERROR));
		self::assertStringNotContainsString((string) $automation->getSecretMaterial(), json_encode($resource, JSON_THROW_ON_ERROR), 'Stored ciphertext must not be exposed.');
	}

	public function testAutomationWithoutSecretReportsNoSecret(): void
	{
		$resource = (new FirewallTrustedAutomationMapper())->toResource($this->automation('cidr'));

		self::assertFalse($resource->hasSecret);
		self::assertNull($resource->secret);
	}

	public function testHeaderSecretIsStoredAsHashNotPlaintext(): void
	{
		$cipher = new FirewallAutomationSecretCipher('test-kernel-secret');
		$hash = $cipher->hashHeaderSecret(self::SECRET);

		self::assertNotSame(self::SECRET, $hash);
		self::assertStringNotContainsString(self::SECRET, $hash);
		self::assertSame($hash, $cipher->hashHeaderSecret(self::SECRET), 'The header digest must be deterministic for comparison.');
	}

	public function testHmacSecretRoundTripsOnlyThroughDecryption(): void
	{
		$cipher = new FirewallAutomationSecretCipher('test-kernel-secret');
		$encrypted = $cipher->encryptHmacSecret(self::SECRET);

		self::assertStringNotContainsString(self::SECRET, $encrypted);
		self::assertSame(self::SECRET, $cipher->decryptHmacSecret($encrypted));
		self::assertNull((new FirewallAutomationSecretCipher('other-secret'))->decryptHmacSecret($encrypted), 'A different application secret must not open the material.');
	}

	public function testHmacSecretUsesVersionedKeyringAndSupportsRotationFromLegacySecretbox(): void
	{
		$keyV1 = base64_encode(str_repeat('a', 32));
		$keyV2 = base64_encode(str_repeat('b', 32));

		$legacyCipher = new FirewallAutomationSecretCipher('legacy-app-secret');
		$legacyEncrypted = $legacyCipher->encryptHmacSecret(self::SECRET);
		self::assertNull($legacyCipher->activeKeyId($legacyEncrypted));

		$keyringV1 = new FirewallAutomationKeyring(['k1' => $keyV1], 'k1');
		$cipherV1 = new FirewallAutomationSecretCipher('legacy-app-secret', $keyringV1, true);
		self::assertSame(self::SECRET, $cipherV1->decryptHmacSecret($legacyEncrypted));

		$keyringEncrypted = $cipherV1->encryptHmacSecret(self::SECRET);
		self::assertStringStartsWith('v2.', $keyringEncrypted);
		self::assertSame('k1', $cipherV1->activeKeyId($keyringEncrypted));
		self::assertSame(self::SECRET, $cipherV1->decryptHmacSecret($keyringEncrypted));

		$keyringV2 = new FirewallAutomationKeyring(['k1' => $keyV1, 'k2' => $keyV2], 'k2');
		$cipherV2 = new FirewallAutomationSecretCipher('legacy-app-secret', $keyringV2, false);
		self::assertSame(self::SECRET, $cipherV2->decryptHmacSecret($keyringEncrypted));
		self::assertNull($cipherV2->decryptHmacSecret($legacyEncrypted), 'Legacy ciphertexts must be rejected when allowLegacyCiphertext is false.');
		self::assertSame('k2', $cipherV2->activeKeyId($cipherV2->encryptHmacSecret(self::SECRET)));
	}

	public function testSiteScopeRejectsSiteIdOtherThanRequestHost(): void
	{
		SiteRegistry::pushSite($this->site(7));

		$this->expectException(NotFoundHttpException::class);
		FirewallSiteScope::assertCurrent(['siteId' => '99']);
	}

	public function testSiteScopeAcceptsMatchingRequestHostSite(): void
	{
		SiteRegistry::pushSite($this->site(7));

		self::assertSame(7, (int) FirewallSiteScope::assertCurrent(['siteId' => '7'])->getId());
	}

	public function testSiteScopeRejectsMissingSiteIdVariable(): void
	{
		SiteRegistry::pushSite($this->site(7));

		$this->expectException(NotFoundHttpException::class);
		FirewallSiteScope::assertCurrent([]);
	}

	private function automation(string $authMode): FirewallTrustedAutomation
	{
		$automation = new FirewallTrustedAutomation();
		$automation->setName('Deploy webhook');
		$automation->setHandle('deploy-webhook');
		$automation->setCategory('custom_automation');
		$automation->setAuthMode($authMode);
		$automation->setCidrs([]);
		$automation->setAllowedPaths(['/api/hooks']);

		return $automation;
	}

	private function site(int $id): Site
	{
		$site = $this->createStub(Site::class);
		$site->method('getId')->willReturn($id);

		return $site;
	}

	private function clearCurrentSite(): void
	{
		(new \ReflectionProperty(SiteRegistry::class, 'siteStack'))->setValue(null, new \SplStack());
	}
}
