<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\SsoOidc;

use iikiti\Extension\SsoOidc\Service\SamlClientService;
use PHPUnit\Framework\TestCase;

final class SamlAuthnContextExtractionTest extends TestCase
{
	public function testExtractsAuthnContextOnlyFromAssertionAndIgnoresCommentsAndAttributes(): void
	{
		$spoofedXml = <<<'XML'
				<samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion">
					<!-- https://refeds.org/profile/mfa -->
					<saml:Assertion>
						<saml:AuthnStatement>
							<saml:AuthnContext>
								<saml:AuthnContextClassRef>urn:oasis:names:tc:SAML:2.0:ac:classes:PasswordProtectedTransport</saml:AuthnContextClassRef>
							</saml:AuthnContext>
						</saml:AuthnStatement>
						<saml:AttributeStatement>
							<saml:Attribute Name="displayName">
								<saml:AttributeValue>https://refeds.org/profile/mfa</saml:AttributeValue>
							</saml:Attribute>
						</saml:AttributeStatement>
					</saml:Assertion>
				</samlp:Response>
			XML;

		$refs = SamlClientService::extractAssertionAuthnContextClassRefs($spoofedXml);
		self::assertSame(['urn:oasis:names:tc:SAML:2.0:ac:classes:PasswordProtectedTransport'], $refs);
		self::assertNotContains('https://refeds.org/profile/mfa', $refs);
	}
}
