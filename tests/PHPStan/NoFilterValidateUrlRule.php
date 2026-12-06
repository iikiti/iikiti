<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr\ConstFetch;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Forbids using legacy FILTER_VALIDATE_URL in src/ and plugins/.
 * Use PHP 8.5 Uri\WhatWg\Url, Uri\Rfc3986\Uri, or iikiti\CMS\Url\UriHelper instead.
 *
 * @implements Rule<ConstFetch>
 */
final class NoFilterValidateUrlRule implements Rule
{
	public function getNodeType(): string
	{
		return ConstFetch::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$file = str_replace('\\', '/', $scope->getFile());
		if (!str_contains($file, '/src/') && !str_contains($file, '/plugins/')) {
			return [];
		}

		if ('FILTER_VALIDATE_URL' !== strtoupper($node->name->toString())) {
			return [];
		}

		return [
			RuleErrorBuilder::message(
				'Legacy FILTER_VALIDATE_URL is prohibited in src/ and plugins/. Use PHP 8.5 Uri\\WhatWg\\Url, Uri\\Rfc3986\\Uri, or iikiti\\CMS\\Url\\UriHelper instead.'
			)->identifier('iikiti.url.noFilterValidateUrl')->build(),
		];
	}
}
