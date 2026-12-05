<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\PHPStan;

use iikiti\CMS\Audit\AuditRecorder;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Validates literal $action arguments passed to AuditRecorder::record(),
 * recordTableAction(), and openEvent() against ^[a-z][a-z0-9_]{1,31}$.
 *
 * @implements Rule<MethodCall>
 */
final class AuditRecorderActionFormatRule implements Rule
{
	private const ACTION_REGEX = '/^[a-z][a-z0-9_]{1,31}$/D';

	/** @var array<string, int> methodName => positional index of */
	private const METHOD_ACTION_INDEX = [
		'record' => 1,
		'recordTableAction' => 1,
		'openEvent' => 0,
	];

	public function getNodeType(): string
	{
		return MethodCall::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$file = str_replace('\\', '/', $scope->getFile());
		if (str_contains($file, '/tests/')) {
			return [];
		}

		if (!$node->name instanceof Node\Identifier) {
			return [];
		}

		$methodName = $node->name->toString();
		if (!isset(self::METHOD_ACTION_INDEX[$methodName])) {
			return [];
		}

		$callerType = $scope->getType($node->var);
		if (!(new ObjectType(AuditRecorder::class))->isSuperTypeOf($callerType)->yes()) {
			return [];
		}

		$actionArg = null;
		foreach ($node->getArgs() as $index => $arg) {
			if (null !== $arg->name && 'action' === $arg->name->toString()) {
				$actionArg = $arg;
				break;
			}
			if (null === $arg->name && $index === self::METHOD_ACTION_INDEX[$methodName]) {
				$actionArg = $arg;
				break;
			}
		}

		if (null === $actionArg) {
			return [];
		}

		$argType = $scope->getType($actionArg->value);
		$errors = [];
		foreach ($argType->getConstantStrings() as $constantString) {
			$value = $constantString->getValue();
			if (1 !== preg_match(self::ACTION_REGEX, $value)) {
				$errors[] = RuleErrorBuilder::message(sprintf(
					'Audit action "%s" passed to AuditRecorder::%s() must match %s (lowercase alphanumeric with underscores, max 32 chars).',
					$value,
					$methodName,
					self::ACTION_REGEX,
				))->identifier('iikiti.audit.invalidActionFormat')->build();
			}
		}

		return $errors;
	}
}
