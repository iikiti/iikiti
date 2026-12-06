<?php

declare(strict_types=1);

namespace iikiti\Extension\Embeds\Embed\Provider;

use iikiti\CMS\Url\UriHelper;
use iikiti\CMS\Web\BlockEditor\Embed\EmbedProviderInterface;

/**
 * Vimeo URLs -> embed iframe.
 */
final class VimeoProvider implements EmbedProviderInterface
{
	public function supports(string $url): bool
	{
		return null !== $this->extractId($url);
	}

	public function render(string $url, array $options = []): string
	{
		$id = $this->extractId($url);
		if (null === $id) {
			return '';
		}
		$ratio = (string) ($options['aspectRatio'] ?? '16:9');

		return '<div class="iikiti-embed iikiti-embed--video" data-aspect-ratio="'.
			htmlspecialchars($ratio, ENT_QUOTES).'">'.
			'<iframe src="https://player.vimeo.com/video/'.rawurlencode($id).
			'" class="iikiti-embed__iframe" allowfullscreen loading="lazy" '.
			'referrerpolicy="no-referrer" title="Vimeo video"></iframe>'.
			'</div>';
	}

	private function extractId(string $url): ?string
	{
		$parsed = UriHelper::parseAbsoluteAuthorityUrl($url, ['http', 'https']);
		if (null === $parsed) {
			return null;
		}

		$host = strtolower((string) $parsed->getAsciiHost());
		if (!in_array($host, ['vimeo.com', 'www.vimeo.com'], true)) {
			return null;
		}

		$segments = array_values(array_filter(explode('/', $parsed->getPath()), static fn (string $s): bool => '' !== $s));
		if (isset($segments[0]) && 1 === preg_match('/^\d+$/', $segments[0])) {
			return $segments[0];
		}
		if (isset($segments[0], $segments[1]) && 1 === preg_match('/^[0-9a-f]+$/i', $segments[0]) && 1 === preg_match('/^\d+$/', $segments[1])) {
			return $segments[1];
		}

		return null;
	}
}
