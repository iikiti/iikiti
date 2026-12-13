<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Connectors;

use iikiti\CMS\Connectors\ConnectorErrorSanitizer;
use PHPUnit\Framework\TestCase;

final class ConnectorErrorSanitizerTest extends TestCase
{
	public function testStripsSecretWebhookUrlsAndBearerTokens(): void
	{
		$slackErr = 'Idle timeout reached for "https://hooks.slack.com/services/T123/B456/SECRETTOKEN999".';
		$cleanSlack = ConnectorErrorSanitizer::sanitize($slackErr);
		self::assertStringNotContainsString('SECRETTOKEN999', $cleanSlack);
		self::assertStringNotContainsString('hooks.slack.com', $cleanSlack);
		self::assertStringContainsString('[redacted-url]', $cleanSlack);

		$teamsErr = 'HTTP 500 for https://prod.logic.azure.com/workflows/1?sig=SUPER_SECRET_SAS';
		$cleanTeams = ConnectorErrorSanitizer::sanitize($teamsErr);
		self::assertStringNotContainsString('SUPER_SECRET_SAS', $cleanTeams);

		$authErr = 'Upstream rejected Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.secret.sig';
		$cleanAuth = ConnectorErrorSanitizer::sanitize($authErr);
		self::assertStringNotContainsString('eyJhbGciOiJIUzI1NiJ9', $cleanAuth);
		self::assertStringContainsString('Bearer [redacted]', $cleanAuth);
	}
}
