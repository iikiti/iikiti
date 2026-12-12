<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\SsoScim;

use iikiti\Extension\SsoScim\Exception\ScimException;
use iikiti\Extension\SsoScim\Protocol\ScimFilterParser;
use PHPUnit\Framework\TestCase;

final class ScimFilterParserTest extends TestCase
{
	public function testParsesAllowedUserFiltersAndEntraWorkEmailForm(): void
	{
		$parser = new ScimFilterParser();
		$result = $parser->parse(
			'userName eq "alice@example.com" and emails[type eq "work"].value eq "alice@example.com" and active eq true',
			ScimFilterParser::USER_ALLOWED_ATTRIBUTES,
		);

		self::assertCount(3, $result);
		self::assertSame(['attribute' => 'username', 'value' => 'alice@example.com'], $result[0]);
		self::assertSame(['attribute' => 'emails[type eq "work"].value', 'value' => 'alice@example.com'], $result[1]);
		self::assertSame(['attribute' => 'active', 'value' => true], $result[2]);
	}

	public function testRejectsDisallowedAttribute(): void
	{
		$parser = new ScimFilterParser();
		$this->expectException(ScimException::class);
		$parser->parse('password eq "secret"', ScimFilterParser::USER_ALLOWED_ATTRIBUTES);
	}

	public function testRejectsOverlongFilter(): void
	{
		$parser = new ScimFilterParser();
		$this->expectException(ScimException::class);
		$parser->parse('userName eq "'.str_repeat('a', 1025).'"', ScimFilterParser::USER_ALLOWED_ATTRIBUTES);
	}
}
