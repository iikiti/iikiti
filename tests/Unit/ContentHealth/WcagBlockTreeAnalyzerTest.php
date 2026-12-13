<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\ContentHealth;

use iikiti\Extension\ContentHealth\Service\WcagBlockTreeAnalyzer;
use PHPUnit\Framework\TestCase;

final class WcagBlockTreeAnalyzerTest extends TestCase
{
	public function testDetectsHeadingSkipMissingAltEmptyButtonAndMissingFormLabel(): void
	{
		$analyzer = new WcagBlockTreeAnalyzer();
		$tree = [
			'main' => [
				['id' => 'b1', 'type' => 'heading', 'content' => ['level' => 2, 'text' => 'Intro']],
				['id' => 'b2', 'type' => 'heading', 'content' => ['level' => 4, 'text' => 'Skipped']],
				['id' => 'b3', 'type' => 'image', 'content' => ['alt' => '', 'decorative' => false, 'source' => ['url' => '/a.jpg']]],
				['id' => 'b4', 'type' => 'image', 'content' => ['alt' => '', 'decorative' => true, 'source' => ['url' => '/b.jpg']]],
				['id' => 'b5', 'type' => 'button', 'content' => ['text' => '']],
				['id' => 'b6', 'type' => 'input', 'content' => ['label' => '', 'name' => 'email']],
				['id' => 'b7', 'type' => 'text', 'content' => ['content' => '<p><a href="/x"></a></p>']],
			],
		];

		$violations = $analyzer->analyze($tree);
		$codes = array_map(static fn ($v): string => $v->code, $violations);

		self::assertContains('wcag_heading_skip', $codes);
		self::assertContains('wcag_missing_alt', $codes);
		self::assertContains('wcag_empty_button', $codes);
		self::assertContains('wcag_missing_form_label', $codes);
		self::assertContains('wcag_empty_link', $codes);
		self::assertCount(5, $violations);
	}

	public function testPassesValidAccessibleTree(): void
	{
		$analyzer = new WcagBlockTreeAnalyzer();
		$tree = [
			'main' => [
				['id' => 'b1', 'type' => 'heading', 'content' => ['level' => 2, 'text' => 'Section']],
				['id' => 'b2', 'type' => 'heading', 'content' => ['level' => 3, 'text' => 'Subsection']],
				['id' => 'b3', 'type' => 'image', 'content' => ['alt' => '', 'decorative' => false, 'source' => ['defaultAlt' => 'DAM Alt']]],
				['id' => 'b4', 'type' => 'button', 'content' => ['text' => 'Submit']],
				['id' => 'b5', 'type' => 'input', 'content' => ['label' => 'Email', 'name' => 'email']],
			],
		];

		self::assertSame([], $analyzer->analyze($tree));
	}
}
