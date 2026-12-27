<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Service\BrandLint;

use iikiti\CMS\Content\Compliance\BrandVoiceGuardrailProviderInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\ContentHealth\Entity\ContentHealthGlossaryTerm;
use iikiti\Extension\ContentHealth\Entity\ContentHealthRegulatoryRule;
use iikiti\Extension\ContentHealth\Entity\ContentHealthStyleGuide;
use iikiti\Extension\ContentHealth\Service\ContentHealthSettings;

/**
 * Compiles a bounded (<= 2,500 chars) system-prompt guardrail block for
 * `iikiti-ai-authoring` and validates AI-generated candidate trees before apply.
 */
final readonly class SiteBrandVoiceGuardrailProvider implements BrandVoiceGuardrailProviderInterface
{
	private const MAX_GUARDRAIL_CHARS = 2500;
	private const MAX_GLOSSARY_TERMS = 40;
	private const MAX_PROHIBITED_CLAIMS = 20;
	private const MAX_DISCLAIMERS = 10;

	public function __construct(
		private PluginActivationChecker $activationChecker,
		private ContentHealthSettings $settings,
		private BrandComplianceLinterService $linter,
		private PiiDetector $piiDetector,
	) {
	}

	#[\Override]
	public function getPromptGuardrails(Site $site, ?string $locale = null, ?string $path = null): ?string
	{
		$siteId = (int) ($site->getId() ?? 0);
		if ($siteId <= 0 || !$this->activationChecker->isActiveForSite(ContentHealthSettings::PLUGIN_SLUG, $site)) {
			return null;
		}
		if ('off' === $this->settings->forSite($site)['brand_lint_mode']) {
			return null;
		}

		$normalizedLocale = ContentHealthStyleGuide::normalizeLocale($locale);
		$bundle = $this->linter->loadSiteRules($siteId);
		$guide = $this->linter->resolveStyleGuide($bundle['styleGuides'], $normalizedLocale);

		$lines = [];
		if (null !== $guide) {
			$lines[] = sprintf('Formality: %s.', $guide->getFormality());
			if ('' !== $guide->getTargetAudience()) {
				$lines[] = 'Audience: '.$guide->getTargetAudience();
			}
			if ('' !== $guide->getBrandVoiceSummary()) {
				$lines[] = 'Voice: '.$guide->getBrandVoiceSummary();
			}
			if ([] !== $guide->getToneTraits()) {
				$lines[] = 'Traits: '.implode(', ', $guide->getToneTraits());
			}
			if ([] !== $guide->getDosList()) {
				$lines[] = 'Do: '.implode('; ', $guide->getDosList());
			}
			if ([] !== $guide->getDontsList()) {
				$lines[] = "Don't: ".implode('; ', $guide->getDontsList());
			}
		}

		$termLines = [];
		foreach ($bundle['glossaryTerms'] as $term) {
			if (!$term->isEnabled() || ('' !== $term->getLocale() && $term->getLocale() !== $normalizedLocale)) {
				continue;
			}
			if (ContentHealthGlossaryTerm::RULE_PREFERRED === $term->getRuleType()) {
				continue;
			}
			$replacement = $term->getPreferredReplacement();
			$termLines[] = null !== $replacement ?
				sprintf('"%s" -> "%s"', $term->getPhrase(), $replacement) :
				sprintf('avoid "%s"', $term->getPhrase());
			if (count($termLines) >= self::MAX_GLOSSARY_TERMS) {
				break;
			}
		}
		if ([] !== $termLines) {
			$lines[] = 'Terminology rules: '.implode('; ', $termLines);
		}

		$prohibitedLines = [];
		$disclaimerLines = [];
		$normalizedPath = null !== $path && '' !== trim($path) ? '/'.ltrim(trim($path), '/') : null;
		foreach ($bundle['regulatoryRules'] as $rule) {
			if (!$rule->isEnabled() || ('' !== $rule->getLocale() && $rule->getLocale() !== $normalizedLocale)) {
				continue;
			}
			$prefix = $rule->getPathPrefix();
			if (null !== $prefix && (null === $normalizedPath || !str_starts_with($normalizedPath, $prefix))) {
				continue;
			}
			if (ContentHealthRegulatoryRule::KIND_PROHIBITED_CLAIM === $rule->getRuleKind() && count($prohibitedLines) < self::MAX_PROHIBITED_CLAIMS) {
				$prohibitedLines[] = sprintf('%s (%s)', $rule->getName(), implode(', ', array_slice($rule->getTriggerPhrases(), 0, 5)));
			} elseif (ContentHealthRegulatoryRule::KIND_REQUIRED_DISCLAIMER === $rule->getRuleKind() && count($disclaimerLines) < self::MAX_DISCLAIMERS) {
				$txt = $rule->getRequiredDisclaimerText();
				if (null !== $txt && '' !== $txt) {
					$disclaimerLines[] = sprintf('%s: "%s"', $rule->getName(), mb_substr($txt, 0, 180, 'UTF-8'));
				}
			}
		}

		if ([] !== $prohibitedLines) {
			$lines[] = 'Prohibited claims: '.implode('; ', $prohibitedLines);
		}
		if ([] !== $disclaimerLines) {
			$lines[] = 'Required disclaimers: '.implode('; ', $disclaimerLines);
		}

		if ([] === $lines) {
			return null;
		}

		$compiled = $this->piiDetector->redact(implode("\n", $lines), redactEmails: true, redactPhones: true);
		if (mb_strlen($compiled, 'UTF-8') > self::MAX_GUARDRAIL_CHARS) {
			$compiled = mb_substr($compiled, 0, self::MAX_GUARDRAIL_CHARS - 3, 'UTF-8').'...';
		}

		return $compiled;
	}

	#[\Override]
	public function lintCandidateTree(array $tree, Site $site, ?string $locale = null, ?string $path = null): array
	{
		if (!$this->activationChecker->isActiveForSite(ContentHealthSettings::PLUGIN_SLUG, $site)) {
			return [];
		}

		$report = $this->linter->lintTree($tree, $site, null, 'page', $locale, $path);

		return $report->toArray()['findings'];
	}
}
