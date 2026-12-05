<?php

declare(strict_types=1);

namespace iikiti\CMS\Consent;

use iikiti\CMS\Entity\Object\Site;
use Symfony\Component\HttpFoundation\Request;

/**
 * Default passthrough embed gate when no CMP plugin is active.
 */
final class NullEmbedConsentGate implements EmbedConsentGateInterface
{
	public function wrapEmbedHtml(
		string $html,
		string $providerKey,
		string $sourceUrl,
		?Site $site = null,
		?Request $request = null,
		array $metadata = [],
	): string {
		return $html;
	}
}
