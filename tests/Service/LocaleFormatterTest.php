<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Service;

use iikiti\CMS\Service\LocaleFormatter;
use iikiti\CMS\Value\LocaleTag;
use iikiti\CMS\Web\BlockEditor\Twig\LocaleFormatExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class LocaleFormatterTest extends TestCase
{
	public function testLocaleTagRightToLeftDetection(): void
	{
		self::assertTrue(LocaleTag::fromString('ar')->isRightToLeft());
		self::assertTrue(LocaleTag::fromString('ar-SA')->isRightToLeft());
		self::assertTrue(LocaleTag::fromString('he-IL')->isRightToLeft());
		self::assertTrue(LocaleTag::fromString('fa')->isRightToLeft());
		self::assertTrue(LocaleTag::fromString('ur-PK')->isRightToLeft());
		self::assertSame('rtl', LocaleTag::fromString('ar-EG')->getTextDirection());

		self::assertFalse(LocaleTag::fromString('en-US')->isRightToLeft());
		self::assertFalse(LocaleTag::fromString('fr-FR')->isRightToLeft());
		self::assertFalse(LocaleTag::fromString('und')->isRightToLeft());
		self::assertSame('ltr', LocaleTag::fromString('en-US')->getTextDirection());
	}

	public function testFormatListAndDirectionViaFormatterAndTwigExtension(): void
	{
		$stack = new RequestStack();
		$request = Request::create('/');
		$request->setLocale('en_US');
		$stack->push($request);

		$formatter = new LocaleFormatter($stack);
		$extension = new LocaleFormatExtension($formatter);

		self::assertSame('', $formatter->formatList([]));
		self::assertSame('apples', $formatter->formatList(['apples']));
		self::assertSame('apples, oranges, and pears', $formatter->formatList(['apples', 'oranges', 'pears']));
		self::assertSame('apples, oranges, or pears', $extension->formatList(['apples', 'oranges', 'pears'], 'or'));
		self::assertSame('Äpfel, Orangen und Birnen', $extension->formatList(['Äpfel', 'Orangen', 'Birnen'], 'and', 'wide', 'de-DE'));

		self::assertFalse($extension->isRightToLeft('en-US'));
		self::assertSame('ltr', $extension->getTextDirection('en-US'));
		self::assertTrue($extension->isRightToLeft('ar-SA'));
		self::assertSame('rtl', $extension->getTextDirection('ar-SA'));
	}
}
