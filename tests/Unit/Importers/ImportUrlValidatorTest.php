<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Importers;

use iikiti\Extension\Importers\Service\ImportUrlValidator;
use PHPUnit\Framework\TestCase;

final class ImportUrlValidatorTest extends TestCase
{
	public function testAllowsValidPublicHttpsUrl(): void
	{
		$validator = new ImportUrlValidator(requireHttps: true);

		self::assertSame('https://example.com/jsonapi/node/article', $validator->assertValid('https://example.com/jsonapi/node/article'));
	}

	public function testRejectsHttpWhenHttpsRequired(): void
	{
		$validator = new ImportUrlValidator(requireHttps: true);

		$this->expectException(\InvalidArgumentException::class);
		(void) $validator->assertValid('http://example.com/jsonapi/node/article');
	}

	public function testRejectsLocalhostAndPrivateIpLiterals(): void
	{
		$validator = new ImportUrlValidator(requireHttps: true);

		foreach ([
			'https://localhost/jsonapi',
			'https://127.0.0.1/media.png',
			'https://10.0.0.1/media.png',
			'https://169.254.169.254/latest/meta-data',
			'https://100.64.0.1/internal',
			'https://user:pass@example.com/secret',
			'https://example.com:8443/nonstandard',
		] as $bad) {
			try {
				(void) $validator->assertValid($bad);
				self::fail(sprintf('Expected "%s" to be rejected by ImportUrlValidator.', $bad));
			} catch (\InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
	}
}
