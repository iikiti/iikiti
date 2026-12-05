<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Audit;

use iikiti\CMS\Audit\AuditLogExporter;
use PHPUnit\Framework\TestCase;

final class AuditLogExporterTest extends TestCase
{
	public function testNeutralizesCsvFormulaPrefixes(): void
	{
		self::assertSame("'=CMD|' /C calc'!A0", AuditLogExporter::neutralizeCsvCell("=CMD|' /C calc'!A0"));
		self::assertSame("'+1+1", AuditLogExporter::neutralizeCsvCell('+1+1'));
		self::assertSame("'-2+3", AuditLogExporter::neutralizeCsvCell('-2+3'));
		self::assertSame("'@SUM(A1:A2)", AuditLogExporter::neutralizeCsvCell('@SUM(A1:A2)'));
		self::assertSame("'|id", AuditLogExporter::neutralizeCsvCell('|id'));
		self::assertSame("'  =HYPERLINK()", AuditLogExporter::neutralizeCsvCell('  =HYPERLINK()'));
		self::assertSame("'\t1+1", AuditLogExporter::neutralizeCsvCell("\t1+1"));
		self::assertSame('normal text', AuditLogExporter::neutralizeCsvCell('normal text'));
	}

	public function testSanitizesSensitiveQueryParamsOnRequestUri(): void
	{
		$uri = '/api/auth/sso/oidc/okta/callback?code=secret123&state=xyz&page=2';
		$sanitized = AuditLogExporter::sanitizeRequestUri($uri);

		self::assertNotNull($sanitized);
		self::assertStringContainsString('code=%5BREDACTED%5D', $sanitized);
		self::assertStringContainsString('state=%5BREDACTED%5D', $sanitized);
		self::assertStringContainsString('page=2', $sanitized);
		self::assertStringNotContainsString('secret123', $sanitized);
	}

	public function testRedactsNestedSecretKeysRecursively(): void
	{
		$redacted = AuditLogExporter::redactSensitiveData([
			'username' => 'alice',
			'client_secret' => 's3cr3t',
			'nested' => [
				'Authorization' => 'Bearer abc',
				'api_key' => 'key123',
				'safe' => 'ok',
			],
		]);

		self::assertSame('alice', $redacted['username']);
		self::assertSame('[REDACTED]', $redacted['client_secret']);
		self::assertIsArray($redacted['nested']);
		self::assertSame('[REDACTED]', $redacted['nested']['Authorization']);
		self::assertSame('[REDACTED]', $redacted['nested']['api_key']);
		self::assertSame('ok', $redacted['nested']['safe']);
	}
}
