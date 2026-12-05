<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\PHPStan;

use iikiti\CMS\Audit\AuditLogger;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Forbids injecting or calling AuditLogger outside src/Audit/.
 *
 * @implements Rule<Node\Name>
 */
final class NoDirectAuditLoggerRule implements Rule
{
	public function getNodeType(): string
	{
		return Node\Name::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$file = str_replace('\\', '/', $scope->getFile());
		if (str_contains($file, '/src/Audit/') || str_contains($file, '/tests/')) {
			return [];
		}

		$resolved = $scope->resolveName($node);
		if (AuditLogger::class !== $resolved) {
			return [];
		}

		return [
			RuleErrorBuilder::message(sprintf(
				'Direct use of %s is prohibited outside src/Audit/. Inject iikiti\\CMS\\Audit\\AuditRecorder instead.',
				AuditLogger::class,
			))->identifier('iikiti.audit.noDirectAuditLogger')->build(),
		];
	}
}
