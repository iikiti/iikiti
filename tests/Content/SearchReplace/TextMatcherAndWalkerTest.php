<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Content\SearchReplace;

use iikiti\CMS\Content\Revision\RevisionSnapshot;
use iikiti\CMS\Content\SearchReplace\TextMatcher;
use iikiti\CMS\Content\SearchReplace\TextValueWalker;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeRegistry;
use iikiti\CMS\Web\BlockEditor\BlockType\CoreBlockTypeProvider;
use PHPUnit\Framework\TestCase;

final class TextMatcherAndWalkerTest extends TestCase
{
	public function testLiteralModeTreatsDollarBackrefsLiterallyAndHonorsWholeWord(): void
	{
		$matcher = new TextMatcher();
		$res = $matcher->replace('cat caterpillar cat', 'cat', '$1 dog', false, true, true);

		self::assertSame(2, $res['count']);
		self::assertSame('$1 dog caterpillar $1 dog', $res['text']);
	}

	public function testRegexModeRejectsExcessiveLengthAndCatastrophicBacktracking(): void
	{
		$matcher = new TextMatcher();

		try {
			$matcher->validate(str_repeat('a', TextMatcher::MAX_REGEX_LENGTH + 1), true);
			self::fail('Oversized regex should be rejected.');
		} catch (\InvalidArgumentException) {
			$this->addToAssertionCount(1);
		}

		$this->expectException(\InvalidArgumentException::class);
		$matcher->findMatches(str_repeat('a', 35).'!', '^([a-z]+)*$', true, true, false);
	}

	public function testRichtextReplaceTouchesOnlyTextNodesAndEscapesXssPayloads(): void
	{
		$registry = new BlockTypeRegistry([new CoreBlockTypeProvider()]);
		$walker = new TextValueWalker($registry, new TextMatcher());

		$snapshot = new RevisionSnapshot([
			'main' => [
				[
					'id' => 'rich-1',
					'type' => 'text',
					'content' => [
						'content' => '<p class="lead">Hello <a href="https://example.com/Hello">Hello</a> world</p>',
						'url' => 'https://example.com/Hello',
					],
				],
			],
		], ['title' => 'Hello site', 'customCss' => 'Hello { color: red; }']);

		$matches = $walker->scan($snapshot, 'Hello', false, true, false);
		self::assertCount(3, $matches);
		self::assertSame('blocks.main.rich-1.content.content', $matches[0]['fieldPath']);
		self::assertSame('settings.title', $matches[2]['fieldPath']);

		$applied = $walker->apply($snapshot, 'Hello', '<script>alert(1)</script>', false, true, false);
		self::assertSame(3, $applied['count']);

		$blocks = $applied['snapshot']->blocks;
		self::assertIsArray($blocks);
		$updatedHtml = $blocks['main'][0]['content']['content'];
		self::assertStringContainsString('<a href="https://example.com/Hello">', $updatedHtml, 'Attributes must never be modified.');
		self::assertStringNotContainsString('<script>alert(1)</script>', $updatedHtml, 'XSS payload must be entity-encoded.');
		self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $updatedHtml);
		self::assertSame('https://example.com/Hello', $blocks['main'][0]['content']['url']);
		self::assertSame('Hello { color: red; }', $applied['snapshot']->settings['customCss']);
	}

	public function testLocalizedValueHonorsLocaleFilterAndSelectedMatchIndices(): void
	{
		$registry = new BlockTypeRegistry([new CoreBlockTypeProvider()]);
		$walker = new TextValueWalker($registry, new TextMatcher());

		$snapshot = new RevisionSnapshot([
			'main' => [
				[
					'id' => 'h1',
					'type' => 'heading',
					'content' => [
						'text' => [
							'$type' => 'localized',
							'translations' => ['en-CA' => 'Foo one Foo two', 'fr-CA' => 'Foo trois'],
						],
					],
				],
			],
		], []);

		$enMatches = $walker->scan($snapshot, 'Foo', false, true, false, ['en-CA']);
		self::assertCount(2, $enMatches);

		$applied = $walker->apply(
			$snapshot,
			'Foo',
			'Bar',
			false,
			true,
			false,
			['en-CA'],
			['blocks.main.h1.content.text|en-CA' => [1]],
		);
		self::assertSame(1, $applied['count']);
		$blocks = $applied['snapshot']->blocks;
		self::assertIsArray($blocks);
		self::assertSame('Foo one Bar two', $blocks['main'][0]['content']['text']['translations']['en-CA']);
		self::assertSame('Foo trois', $blocks['main'][0]['content']['text']['translations']['fr-CA']);
	}
}
