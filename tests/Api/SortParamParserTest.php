<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Api;

use iikiti\CMS\Api\SortParamParser;
use PHPUnit\Framework\TestCase;

final class SortParamParserTest extends TestCase
{
	private const ALLOWLIST = [
		'id' => 'u.id',
		'username' => 'username_val',
		'lastLoginAt' => 'last_login_val',
		'createdDate' => 'u.created_date',
		'hits' => 'v.hit_count',
		'ip' => 'v.ip_address',
	];

	public function testReturnsDefaultAndTieBreakerWhenEmpty(): void
	{
		$result = SortParamParser::parse(
			null,
			self::ALLOWLIST,
			[['field' => 'createdDate', 'column' => 'u.created_date', 'direction' => 'DESC']],
			['field' => 'id', 'column' => 'u.id', 'direction' => 'ASC'],
		);

		self::assertSame([
			['field' => 'createdDate', 'column' => 'u.created_date', 'direction' => 'DESC'],
			['field' => 'id', 'column' => 'u.id', 'direction' => 'ASC'],
		], $result);
	}

	public function testParsesMultiColumnSortInOrder(): void
	{
		$result = SortParamParser::parse(
			'username:asc,lastLoginAt:desc',
			self::ALLOWLIST,
			[['field' => 'id', 'column' => 'u.id', 'direction' => 'ASC']],
			['field' => 'id', 'column' => 'u.id', 'direction' => 'ASC'],
		);

		self::assertSame([
			['field' => 'username', 'column' => 'username_val', 'direction' => 'ASC'],
			['field' => 'lastLoginAt', 'column' => 'last_login_val', 'direction' => 'DESC'],
			['field' => 'id', 'column' => 'u.id', 'direction' => 'ASC'],
		], $result);
	}

	public function testIgnoresUnknownFieldsMalformedDirectionsAndDuplicates(): void
	{
		$result = SortParamParser::parse(
			'DROP TABLE users:asc,username:sideways,username:desc,username:asc,id:desc',
			self::ALLOWLIST,
			[['field' => 'id', 'column' => 'u.id', 'direction' => 'ASC']],
			['field' => 'id', 'column' => 'u.id', 'direction' => 'ASC'],
		);

		self::assertSame([
			['field' => 'username', 'column' => 'username_val', 'direction' => 'DESC'],
			['field' => 'id', 'column' => 'u.id', 'direction' => 'DESC'],
		], $result);
	}

	public function testCapsMaximumColumns(): void
	{
		$result = SortParamParser::parse(
			'id:asc,username:asc,lastLoginAt:desc,createdDate:desc,hits:desc,ip:asc',
			self::ALLOWLIST,
			[['field' => 'id', 'column' => 'u.id', 'direction' => 'ASC']],
			null,
			3,
		);

		self::assertCount(3, $result);
		self::assertSame(['id', 'username', 'lastLoginAt'], array_column($result, 'field'));
	}
}
