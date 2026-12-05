<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\PHPStan;

use iikiti\CMS\Entity\AuditLogEntry;
use PhpParser\Node;
use PhpParser\Node\Expr\New_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Forbids instantiating AuditLogEntry directly outside src/Audit/.
 *
 * @implements Rule<New_>
 */
final class NoDirectAuditLogEntryWriteRule implements Rule
{
	public function getNodeType(): string
	{
		return New_::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$file = str_replace('\\', '/', $scope->getFile());
		if (str_contains($file, '/src/Audit/') || str_contains($file, '/tests/')) {
			return [];
		}

		if (!$node->class instanceof Node\Name) {
			return [];
		}

		$resolved = $scope->resolveName($node->class);
		if (AuditLogEntry::class !== $resolved) {
			return [];
		}

		return [
			RuleErrorBuilder::message(sprintf(
				'Direct instantiation of %s is prohibited outside src/Audit/. Use iikiti\\CMS\\Audit\\AuditRecorder instead.',
				AuditLogEntry::class,
			))->identifier('iikiti.audit.noDirectAuditLogEntry')->build(),
		];
	}
}
