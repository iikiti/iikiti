<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Service;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\EmbedConsentGateInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\HttpFoundation\Request;

/**
 * Wraps third-party embed HTML in a deterministic, inline-style-free consent
 * placeholder backed by a JSON-encoded inert <script type="application/json">
 * payload (preventing </template> breakout XSS).
 */
#[AsAlias(EmbedConsentGateInterface::class, public: true)]
final class ActiveEmbedConsentGate implements EmbedConsentGateInterface
{
	private int $instanceSeq = 0;

	public function __construct(
		private readonly PluginActivationChecker $activationChecker,
	) {
	}

	public function wrapEmbedHtml(
		string $html,
		string $providerKey,
		string $sourceUrl,
		?Site $site = null,
		?Request $request = null,
		array $metadata = [],
	): string {
		$resolvedSite = $site ?? (SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null);
		if (null === $resolvedSite || !$this->activationChecker->isActiveForSite('consent-management', $resolvedSite)) {
			return $html;
		}

		return $this->buildPlaceholderHtml($html, $providerKey, $sourceUrl, $metadata);
	}

	/**
	 * @param array<string,mixed> $metadata
	 */
	public function buildPlaceholderHtml(
		string $html,
		string $providerKey,
		string $sourceUrl,
		array $metadata = [],
	): string {
		++$this->instanceSeq;
		$cleanKey = preg_replace('/[^a-z0-9_-]/', '', strtolower($providerKey));
		$serviceKey = is_string($cleanKey) && '' !== $cleanKey ? $cleanKey : 'external_embed';
		$displayName = is_string($metadata['name'] ?? null) && '' !== $metadata['name'] ?
			$metadata['name'] :
			ucfirst($serviceKey);
		$templateId = 'iikiti-embed-'.substr(hash('sha256', $serviceKey.'|'.$sourceUrl), 0, 12).'-'.$this->instanceSeq;

		$safeService = htmlspecialchars($serviceKey, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$safeName = htmlspecialchars($displayName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$safeTemplateId = htmlspecialchars($templateId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$safeCategory = htmlspecialchars(ConsentCategory::EMBEDDED_MEDIA, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$encodedPayload = json_encode(
			$html,
			JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
		);

		return sprintf(
			'<div class="iikiti-consent-placeholder" data-consent-embed="1" data-consent-service="%s" data-consent-category="%s" data-consent-template-id="%s">'.
			'<p class="iikiti-consent-placeholder__text">External media from %s is blocked until you consent.</p>'.
			'<div class="iikiti-consent-placeholder__actions">'.
			'<button type="button" class="iikiti-consent-placeholder__btn iikiti-consent-placeholder__btn--once" data-consent-action="unlock-once">Load once</button>'.
			'<button type="button" class="iikiti-consent-placeholder__btn iikiti-consent-placeholder__btn--always" data-consent-action="unlock-always">Always allow %s</button>'.
			'</div>'.
			'<script type="application/json" id="%s" data-consent-embed-template="1">%s</script>'.
			'</div>',
			$safeService,
			$safeCategory,
			$safeTemplateId,
			$safeName,
			$safeName,
			$safeTemplateId,
			$encodedPayload,
		);
	}
}
