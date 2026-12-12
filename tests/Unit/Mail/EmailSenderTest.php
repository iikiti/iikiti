<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Mail;

use iikiti\CMS\Mail\DefaultEmailSender;
use iikiti\CMS\Mail\EmailAttachment;
use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderDescriptor;
use iikiti\CMS\Mail\EmailSenderProviderInterface;
use iikiti\CMS\Mail\EmailSenderRegistry;
use iikiti\CMS\Mail\EmailSendResult;
use iikiti\CMS\Mail\OutboundEmail;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class EmailSenderTest extends TestCase
{
	public function testOutboundEmailRejectsEmptyRecipients(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		new OutboundEmail(
			senderKey: 'core.test',
			siteId: 1,
			recipients: [],
		);
	}

	public function testAttachmentRejectsOversizedBody(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		new EmailAttachment('big.bin', 'application/octet-stream', str_repeat('a', EmailAttachment::MAX_BYTES + 1));
	}

	public function testRegistryRejectsDuplicateKeys(): void
	{
		$descriptor = new EmailSenderDescriptor(
			key: 'test.dup',
			label: 'Dup',
			ownerPlugin: 'core',
			category: EmailCategory::System,
			critical: false,
			variables: [],
			defaultSubject: 'Test',
			defaultTextTemplate: 'test.txt.twig',
		);

		$provider = new class($descriptor) implements EmailSenderProviderInterface {
			public function __construct(private EmailSenderDescriptor $d)
			{
			}

			public function getEmailSenders(): array
			{
				return [$this->d, $this->d];
			}
		};

		$this->expectException(\LogicException::class);
		new EmailSenderRegistry([$provider]);
	}

	public function testDefaultEmailSenderRendersTwigAndSanitizesSubject(): void
	{
		$descriptor = new EmailSenderDescriptor(
			key: 'test.hello',
			label: 'Hello',
			ownerPlugin: 'core',
			category: EmailCategory::Transactional,
			critical: false,
			variables: ['name' => ['type' => 'string']],
			defaultSubject: "Hello {{ name }}\r\nInjected",
			defaultTextTemplate: 'hello.txt.twig',
		);

		$provider = new class($descriptor) implements EmailSenderProviderInterface {
			public function __construct(private EmailSenderDescriptor $d)
			{
			}

			public function getEmailSenders(): array
			{
				return [$this->d];
			}
		};

		$registry = new EmailSenderRegistry([$provider]);
		$twig = new Environment(new ArrayLoader([
			'hello.txt.twig' => 'Welcome, {{ name }}!',
		]));

		$captured = null;
		$mailer = $this->createMock(MailerInterface::class);
		$mailer->expects(self::once())->
			method('send')->
			willReturnCallback(static function (Email $email) use (&$captured): void {
				$captured = $email;
			});

		$sender = new DefaultEmailSender($mailer, $twig, $registry, 'no-reply@example.com');
		$result = $sender->send(new OutboundEmail(
			senderKey: 'test.hello',
			siteId: 1,
			recipients: [new Address('alice@example.com')],
			context: ['name' => 'Alice'],
		));

		self::assertSame(EmailSendResult::STATUS_SENT, $result->status);
		self::assertInstanceOf(Email::class, $captured);
		self::assertSame('Hello Alice Injected', $captured->getSubject());
		self::assertSame('Welcome, Alice!', $captured->getTextBody());
	}
}
