<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Mail;

use iikiti\CMS\Mail\EmailSenderDescriptor;
use iikiti\CMS\Mail\EmailSenderRegistry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;

final class MailComplianceTest extends KernelTestCase
{
	public function testAllRegisteredSendersHaveValidKeysAndExistingTemplates(): void
	{
		self::bootKernel();
		$container = self::getContainer();

		/** @var EmailSenderRegistry $registry */
		$registry = $container->get(EmailSenderRegistry::class);
		/** @var Environment $twig */
		$twig = $container->get(Environment::class);

		$senders = $registry->all();
		self::assertNotEmpty($senders, 'Expected at least one registered email sender.');

		$loader = $twig->getLoader();
		foreach ($senders as $descriptor) {
			self::assertMatchesRegularExpression(EmailSenderDescriptor::KEY_PATTERN, $descriptor->key);
			self::assertTrue(
				$loader->exists($descriptor->defaultTextTemplate),
				sprintf('Missing defaultTextTemplate "%s" for sender "%s".', $descriptor->defaultTextTemplate, $descriptor->key),
			);
			if (null !== $descriptor->defaultHtmlTemplate) {
				self::assertTrue(
					$loader->exists($descriptor->defaultHtmlTemplate),
					sprintf('Missing defaultHtmlTemplate "%s" for sender "%s".', $descriptor->defaultHtmlTemplate, $descriptor->key),
				);
			}
			// Smoke-render with sampleContext to ensure templates compile cleanly.
			$rendered = $twig->render($descriptor->defaultTextTemplate, $descriptor->sampleContext);
			self::assertNotSame('', trim($rendered), sprintf('Empty rendered text for sender "%s".', $descriptor->key));
		}
	}
}
