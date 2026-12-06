<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Forbids calling legacy parse_url() in src/ and plugins/.
 * Use PHP 8.5 Uri\Rfc3986\Uri, Uri\WhatWg\Url, or iikiti\CMS\Url\UriHelper instead.
 *
 * @implements Rule<FuncCall>
 */
final class NoParseUrlRule implements Rule
{
	public function getNodeType(): string
	{
		return FuncCall::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$file = str_replace('\\', '/', $scope->getFile());
		if (!str_contains($file, '/src/') && !str_contains($file, '/plugins/')) {
			return [];
		}

		if (!$node->name instanceof Node\Name) {
			return [];
		}

		if ('parse_url' !== strtolower($node->name->toString())) {
			return [];
		}

		return [
			RuleErrorBuilder::message(
				'Legacy parse_url() is prohibited in src/ and plugins/. Use PHP 8.5 Uri\\WhatWg\\Url, Uri\\Rfc3986\\Uri, or iikiti\\CMS\\Url\\UriHelper instead.'
			)->identifier('iikiti.url.noParseUrl')->build(),
		];
	}
}
