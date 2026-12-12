<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\ContentOptimization;

use iikiti\CMS\Entity\Object\Page;
use iikiti\Extension\ContentOptimization\StructuredData\KnowledgeGraphBuilder;
use PHPUnit\Framework\TestCase;

final class KnowledgeGraphBuilderTest extends TestCase
{
	public function testBuildsPersonAndOrganizationWithSubsettingRules(): void
	{
		$builder = new KnowledgeGraphBuilder();

		$kgSettings = [
			'entityKind' => 'organization',
			'name' => 'Acme Corp',
			'legalName' => 'Acme Corporation LLC',
			'websiteSearchAction' => true,
			'searchUrlTemplate' => '/search?q={search_term_string}',
			'subsetRules' => [
				[
					'objectTypes' => ['page'],
					'taxonomyTerms' => [42],
					'entityKind' => 'person',
					'name' => 'Jane Founder',
					'jobTitle' => 'CEO',
				],
			],
		];

		// Default site entity (no matching term) -> Organization + WebSite SearchAction
		$page = new Page();
		$base = $builder->buildBaseGraph('https://acme.example/', 'Acme', $kgSettings, null, $page, [99]);
		self::assertSame('Organization', $base['nodes'][0]['@type']);
		self::assertSame('Acme Corporation LLC', $base['nodes'][0]['legalName']);
		self::assertSame('SearchAction', $base['nodes'][1]['potentialAction']['@type']);

		// Matching subset rule (page + term 42) -> Person override
		$subset = $builder->buildBaseGraph('https://acme.example/', 'Acme', $kgSettings, null, $page, [42]);
		self::assertSame('Person', $subset['nodes'][0]['@type']);
		self::assertSame('Jane Founder', $subset['nodes'][0]['name']);
		self::assertSame('CEO', $subset['nodes'][0]['jobTitle']);
		self::assertSame('https://acme.example/#person', $subset['entityId']);
	}
}
