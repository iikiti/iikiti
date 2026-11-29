<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Content\Revision;

use iikiti\CMS\Content\Revision\Diff\BlockTreeDiffer;
use iikiti\CMS\Content\Revision\RevisionSnapshot;
use PHPUnit\Framework\TestCase;

final class BlockTreeDifferTest extends TestCase
{
	public function testDetectsAddedRemovedMovedAndNestedChangedBlocksWithPlainText(): void
	{
		$from = new RevisionSnapshot([
			'main' => [
				[
					'id' => 'c1',
					'type' => 'container',
					'children' => [
						['id' => 't1', 'type' => 'text', 'content' => ['content' => '<p>Hello <strong>world</strong></p>']],
						['id' => 't2', 'type' => 'text', 'content' => ['content' => 'Old']],
					],
				],
			],
		], ['title' => 'Before', 'seo' => ['index' => true]]);

		$to = new RevisionSnapshot([
			'main' => [
				[
					'id' => 'c1',
					'type' => 'container',
					'children' => [
						['id' => 't3', 'type' => 'heading', 'content' => ['text' => 'New']],
						['id' => 't1', 'type' => 'text', 'content' => ['content' => '<p>Hello <em>earth</em></p>']],
					],
				],
			],
		], ['title' => 'After', 'seo' => ['index' => false]]);

		$diff = (new BlockTreeDiffer())->diff($from, $to);

		self::assertFalse($diff->truncated);
		$kinds = array_map(static fn (array $b): string => $b['kind'].':'.$b['blockId'], $diff->blocks);
		self::assertContains('added:t3', $kinds);
		self::assertContains('moved:t1', $kinds);
		self::assertContains('changed:t1', $kinds);
		self::assertContains('removed:t2', $kinds);

		$changedT1 = array_values(array_filter($diff->blocks, static fn (array $b): bool => 'changed' === $b['kind'] && 't1' === $b['blockId']))[0];
		self::assertSame('content.content', $changedT1['path']);
		self::assertSame('Hello world', $changedT1['fromPlain']);
		self::assertSame('Hello earth', $changedT1['toPlain']);

		$settingsPaths = array_column($diff->settings, 'path');
		self::assertSame(['title', 'seo.index'], $settingsPaths);
	}

	public function testDiffsLocalizedValuesPerLocale(): void
	{
		$from = new RevisionSnapshot([
			'main' => [['id' => 'h1', 'type' => 'heading', 'content' => ['text' => ['$type' => 'localized', 'translations' => ['en-CA' => 'Colour', 'fr-CA' => 'Couleur']]]]],
		], []);
		$to = new RevisionSnapshot([
			'main' => [['id' => 'h1', 'type' => 'heading', 'content' => ['text' => ['$type' => 'localized', 'translations' => ['en-CA' => 'Color', 'fr-CA' => 'Couleur']]]]],
		], []);

		$diff = (new BlockTreeDiffer())->diff($from, $to);

		self::assertCount(1, $diff->blocks);
		self::assertSame('content.text.translations.en-CA', $diff->blocks[0]['path']);
	}

	public function testTruncatesAtMaxChanges(): void
	{
		$nodes = [];
		for ($i = 0; $i < BlockTreeDiffer::MAX_CHANGES + 50; ++$i) {
			$nodes[] = ['id' => 'b-'.$i, 'type' => 'text'];
		}

		$diff = (new BlockTreeDiffer())->diff(new RevisionSnapshot([], []), new RevisionSnapshot(['main' => $nodes], []));

		self::assertTrue($diff->truncated);
		self::assertSame(BlockTreeDiffer::MAX_CHANGES, $diff->totalChanges);
		self::assertCount(BlockTreeDiffer::MAX_CHANGES, $diff->blocks);
	}
}
