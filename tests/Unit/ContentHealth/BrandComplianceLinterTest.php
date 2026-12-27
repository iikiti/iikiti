<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\ContentHealth;

use iikiti\CMS\Content\Compliance\ContentTextSegment;
use iikiti\Extension\ContentHealth\Entity\ContentHealthGlossaryTerm;
use iikiti\Extension\ContentHealth\Entity\ContentHealthRegulatoryRule;
use iikiti\Extension\ContentHealth\Entity\ContentHealthStyleGuide;
use iikiti\Extension\ContentHealth\Service\BrandLint\GlossaryMatcher;
use iikiti\Extension\ContentHealth\Service\BrandLint\PageContentTextExtractor;
use iikiti\Extension\ContentHealth\Service\BrandLint\RegulatoryClaimChecker;
use iikiti\Extension\ContentHealth\Service\BrandLint\ToneHeuristicAnalyzer;
use PHPUnit\Framework\TestCase;

final class BrandComplianceLinterTest extends TestCase
{
	public function testGlossaryMatcherFlagsBannedAndCaseSensitiveTerms(): void
	{
		$banned = (new ContentHealthGlossaryTerm(1, 'leverage'))
			->setPreferredReplacement('use')
			->setRuleType(ContentHealthGlossaryTerm::RULE_BANNED)
			->setSeverity(ContentHealthGlossaryTerm::SEVERITY_WARNING);

		$brandCase = (new ContentHealthGlossaryTerm(1, 'iikiti CMS'))
			->setRuleType(ContentHealthGlossaryTerm::RULE_CASE_SENSITIVE)
			->setSeverity(ContentHealthGlossaryTerm::SEVERITY_ERROR);

		$matcher = new GlossaryMatcher();
		$findings = $matcher->analyze(
			[new ContentTextSegment('You can leverage iikiti cms today.', 'blk_1', 'content')],
			[$banned, $brandCase],
		);

		self::assertCount(2, $findings);
		self::assertSame('use', $findings[0]->suggestion);
		self::assertSame('error', $findings[1]->severity);
	}

	public function testRegulatoryClaimCheckerFlagsProhibitedAndMissingDisclaimer(): void
	{
		$prohibited = (new ContentHealthRegulatoryRule(1, 'No Cure Claims', ContentHealthRegulatoryRule::KIND_PROHIBITED_CLAIM))
			->setTriggerPhrases(['cures disease'])
			->setSeverity('error');

		$disclaimer = (new ContentHealthRegulatoryRule(1, 'Investment Disclaimer', ContentHealthRegulatoryRule::KIND_REQUIRED_DISCLAIMER))
			->setPathPrefix('/invest')
			->setTriggerPhrases(['returns'])
			->setRequiredDisclaimerText('Past performance does not guarantee future results.')
			->setSeverity('error');

		$checker = new RegulatoryClaimChecker();
		$segments = [new ContentTextSegment('This product cures disease and boosts returns.', 'blk_2', 'content')];

		$findings = $checker->analyze($segments, [$prohibited, $disclaimer], 'page', '/invest/funds', '');
		self::assertCount(2, $findings);
		self::assertStringStartsWith('reg_prohibited_', $findings[0]->code);
		self::assertStringStartsWith('reg_disclaimer_missing_', $findings[1]->code);
		self::assertSame('Past performance does not guarantee future results.', $findings[1]->suggestion);

		// When disclaimer text is present, only the prohibited claim remains.
		$segments[] = new ContentTextSegment('Past performance does not guarantee future results.', 'blk_3', 'content');
		$after = $checker->analyze($segments, [$prohibited, $disclaimer], 'page', '/invest/funds', '');
		self::assertCount(1, $after);
	}

	public function testToneHeuristicAnalyzerDetectsLongSentenceAndAllCaps(): void
	{
		$guide = (new ContentHealthStyleGuide(1))
			->setMaxSentenceWords(10)
			->setDisallowAllCaps(true);

		$analyzer = new ToneHeuristicAnalyzer();
		$findings = $analyzer->analyze(
			[new ContentTextSegment('This is a VERY long sentence that definitely contains more than ten words right here.', 'blk_1', 'content')],
			$guide,
		);

		$codes = array_map(static fn ($f): string => $f->code, $findings);
		self::assertContains('tone_long_sentence', $codes);
		self::assertContains('tone_all_caps', $codes);
	}

	public function testPageContentTextExtractorHashIsDeterministic(): void
	{
		$extractor = new PageContentTextExtractor();
		$tree = ['main' => [['id' => 'blk_1', 'type' => 'text', 'content' => ['content' => '<p>Hello <strong>world</strong>!</p>'], 'children' => []]]];
		$s1 = $extractor->extractFromTree($tree, 'Title');
		$s2 = $extractor->extractFromTree($tree, 'Title');

		self::assertSame($extractor->computeContentHash($s1), $extractor->computeContentHash($s2));
		self::assertSame('Hello world!', $s1[1]->text);
	}

	public function testCaseSensitiveMixedOccurrencesAndAlignedSuggestion(): void
	{
		$brandCase = (new ContentHealthGlossaryTerm(1, 'iikiti CMS'))
			->setRuleType(ContentHealthGlossaryTerm::RULE_CASE_SENSITIVE)
			->setSeverity(ContentHealthGlossaryTerm::SEVERITY_ERROR);

		$matcher = new GlossaryMatcher();
		$findings = $matcher->analyze(
			[new ContentTextSegment('iikiti CMS integrates with iikiti cms seamlessly.', 'blk_1', 'content')],
			[$brandCase],
		);

		self::assertCount(1, $findings);
		self::assertSame('iikiti cms', $findings[0]->matchedText);
		self::assertSame('iikiti CMS', $findings[0]->suggestion);
		self::assertStringContainsString('Use exact casing', $findings[0]->message);
	}

	public function testAdjacentBlockTagsDoNotConcatenateAndNumericRegionKeysDoNotCrash(): void
	{
		$extractor = new PageContentTextExtractor();
		$tree = [0 => [['id' => 'blk_1', 'type' => 'text', 'content' => ['content' => '<p>SSN</p><p>123-45-6789</p>'], 'children' => []]]];
		$segments = $extractor->extractFromTree($tree);

		self::assertCount(1, $segments);
		self::assertSame('0', $segments[0]->regionId);
		self::assertSame('SSN 123-45-6789', $segments[0]->text);
	}

	public function testRegulatoryPathPrefixEnforcesSegmentBoundaryAndIgnoresEmptyTriggers(): void
	{
		$rule = (new ContentHealthRegulatoryRule(1, 'Invest Rule', ContentHealthRegulatoryRule::KIND_PROHIBITED_CLAIM))
			->setPathPrefix('/invest')
			->setTriggerPhrases(['', '   ', 'guaranteed returns'])
			->setSeverity('error');

		$checker = new RegulatoryClaimChecker();
		$seg = [new ContentTextSegment('No guaranteed returns here.', 'blk_1', 'content')];

		self::assertCount(1, $checker->analyze($seg, [$rule], 'page', '/invest/funds'));
		self::assertCount(0, $checker->analyze($seg, [$rule], 'page', '/investigations'));
	}

	public function testSiteBrandVoiceGuardrailProviderRedactsPiiAndCapsLength(): void
	{
		$registry = new \iikiti\CMS\Plugin\PluginRegistry();
		$registry->add(new \iikiti\CMS\Plugin\PluginManifest(
			'Content Health',
			\iikiti\Extension\ContentHealth\Service\ContentHealthSettings::PLUGIN_SLUG,
			'iikiti\\Extension\\ContentHealth',
			'iikiti\\Extension\\ContentHealth\\ContentHealthBundle',
			'1.0.0',
			'^1.0',
			activationMode: \iikiti\CMS\Plugin\PluginManifest::ACTIVATION_DEFAULT_ON,
		));
		$activation = new \iikiti\CMS\Plugin\PluginActivationChecker($registry, self::createStub(\iikiti\CMS\Registry\SiteRegistry::class));

		$site = new \iikiti\CMS\Entity\Object\Site();
		$ref = new \ReflectionProperty($site, 'id');
		$ref->setValue($site, 5);

		$guide = (new ContentHealthStyleGuide(5))
			->setBrandVoiceSummary('Contact internal@example.com. '.str_repeat('Clear concise voice. ', 200));

		$em = self::createStub(\Doctrine\ORM\EntityManagerInterface::class);
		$guideRepo = self::createStub(\Doctrine\ORM\EntityRepository::class);
		$guideRepo->method('findBy')->willReturn([$guide]);
		$emptyRepo = self::createStub(\Doctrine\ORM\EntityRepository::class);
		$emptyRepo->method('findBy')->willReturn([]);
		$em->method('getRepository')->willReturnCallback(static fn (string $c) => ContentHealthStyleGuide::class === $c ? $guideRepo : $emptyRepo);

		$settings = new \iikiti\Extension\ContentHealth\Service\ContentHealthSettings();
		$pii = new \iikiti\Extension\ContentHealth\Service\BrandLint\PiiDetector();
		$linter = new \iikiti\Extension\ContentHealth\Service\BrandLint\BrandComplianceLinterService(
			$em,
			$settings,
			new PageContentTextExtractor(),
			$pii,
			new GlossaryMatcher(),
			new RegulatoryClaimChecker(),
			new ToneHeuristicAnalyzer(),
		);
		$provider = new \iikiti\Extension\ContentHealth\Service\BrandLint\SiteBrandVoiceGuardrailProvider($activation, $settings, $linter, $pii);

		$guardrails = $provider->getPromptGuardrails($site);
		self::assertNotNull($guardrails);
		self::assertStringNotContainsString('internal@example.com', $guardrails);
		self::assertStringContainsString('[REDACTED_EMAIL]', $guardrails);
		self::assertLessThanOrEqual(2500, mb_strlen($guardrails, 'UTF-8'));
	}
}
