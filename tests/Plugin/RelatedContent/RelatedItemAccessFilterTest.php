<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\RelatedContent;

use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Security\SectionAccessEvaluator;
use iikiti\Extension\RelatedContent\Service\RelatedItemAccessFilter;
use PHPUnit\Framework\TestCase;

final class RelatedItemAccessFilterTest extends TestCase
{
	private function makePage(int $id): Page
	{
		$page = new Page();
		$ref = new \ReflectionProperty($page, 'id');
		$ref->setValue($page, $id);

		return $page;
	}

	public function testDenyListFiltersRestrictedPagesInSingleQuery(): void
	{
		$evaluator = $this->createMock(SectionAccessEvaluator::class);
		$evaluator->expects(self::once())->
			method('getPageAccessFilterForDql')->
			willReturn(['mode' => 'deny_list', 'ids' => [20]]);

		$filter = new RelatedItemAccessFilter($evaluator);
		$pages = [$this->makePage(10), $this->makePage(20), $this->makePage(30)];
		$visible = $filter->filter($pages, null, new Site());

		$ids = array_map(static fn ($o): int => (int) $o->getId(), $visible);
		self::assertSame([10, 30], $ids);
	}

	public function testAllowListKeepsOnlyPermittedPages(): void
	{
		$evaluator = $this->createMock(SectionAccessEvaluator::class);
		$evaluator->expects(self::once())->
			method('getPageAccessFilterForDql')->
			willReturn(['mode' => 'allow_list', 'ids' => [20]]);

		$filter = new RelatedItemAccessFilter($evaluator);
		$pages = [$this->makePage(10), $this->makePage(20), $this->makePage(30)];
		$visible = $filter->filter($pages, null, new Site());

		$ids = array_map(static fn ($o): int => (int) $o->getId(), $visible);
		self::assertSame([20], $ids);
	}

	public function testEmptyInputSkipsEvaluatorQueries(): void
	{
		$evaluator = $this->createMock(SectionAccessEvaluator::class);
		$evaluator->expects(self::never())->method('getPageAccessFilterForDql');

		$filter = new RelatedItemAccessFilter($evaluator);
		self::assertSame([], $filter->filter([], null, new Site()));
	}
}
