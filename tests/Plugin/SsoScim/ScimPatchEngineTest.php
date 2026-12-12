<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\SsoScim;

use iikiti\Extension\SsoScim\Exception\ScimException;
use iikiti\Extension\SsoScim\Protocol\ScimPatchEngine;
use PHPUnit\Framework\TestCase;

final class ScimPatchEngineTest extends TestCase
{
	public function testHandlesEntraAndOktaUserPatchQuirks(): void
	{
		$engine = new ScimPatchEngine();
		$state = [
			'userName' => 'alice@example.com',
			'active' => true,
			'emails' => [['value' => 'old@example.com', 'type' => 'work', 'primary' => true]],
			'roles' => [],
		];

		$patched = $engine->applyUserPatch($state, [
			'schemas' => [ScimPatchEngine::PATCH_SCHEMA],
			'Operations' => [
				['op' => 'Replace', 'value' => ['active' => 'False']],
				['op' => 'replace', 'path' => 'emails[type eq "work"].value', 'value' => 'new@example.com'],
				['op' => 'add', 'path' => 'roles[primary eq "True"].value', 'value' => 'cms-editor'],
			],
		]);

		self::assertFalse($patched['active']);
		self::assertSame('new@example.com', $patched['emails'][0]['value']);
		self::assertSame('cms-editor', $patched['roles'][0]['value']);
	}

	public function testRejectsPasswordMutation(): void
	{
		$engine = new ScimPatchEngine();
		$this->expectException(ScimException::class);
		$engine->applyUserPatch([], [
			'Operations' => [
				['op' => 'replace', 'path' => 'password', 'value' => 'hunter2'],
			],
		]);
	}

	public function testGroupMemberFilteredRemove(): void
	{
		$engine = new ScimPatchEngine();
		$patched = $engine->applyGroupPatch(
			['displayName' => 'Eng', 'members' => ['u-1', 'u-2']],
			['Operations' => [['op' => 'remove', 'path' => 'members[value eq "u-1"]']]],
		);

		self::assertSame(['u-2'], $patched['members']);
	}
}
