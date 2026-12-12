<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Notifier\NotifierInterface;

/**
 * Forbids injecting or calling Symfony MailerInterface, TransportInterface, or
 * NotifierInterface outside src/Mail/ and plugins/iikiti-communications/.
 *
 * @implements Rule<Node\Name>
 */
final class NoDirectMailerUsageRule implements Rule
{
	private const array FORBIDDEN = [
		MailerInterface::class,
		TransportInterface::class,
		NotifierInterface::class,
	];

	public function getNodeType(): string
	{
		return Node\Name::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$file = str_replace('\\', '/', $scope->getFile());
		if (
			str_contains($file, '/src/Mail/') ||
			str_contains($file, '/plugins/iikiti-communications/') ||
			str_contains($file, '/tests/')
		) {
			return [];
		}

		$resolved = $scope->resolveName($node);
		if (!in_array($resolved, self::FORBIDDEN, true)) {
			return [];
		}

		return [
			RuleErrorBuilder::message(sprintf(
				'Direct use of %s is prohibited outside src/Mail/ and plugins/iikiti-communications/. Inject iikiti\\CMS\\Mail\\EmailSenderInterface instead.',
				$resolved,
			))->identifier('iikiti.mail.noDirectMailerUsage')->build(),
		];
	}
}
