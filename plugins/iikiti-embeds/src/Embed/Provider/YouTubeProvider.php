<?php

declare(strict_types=1);

namespace iikiti\Extension\Embeds\Embed\Provider;

use iikiti\CMS\Url\UriHelper;
use iikiti\CMS\Web\BlockEditor\Embed\EmbedProviderInterface;

/**
 * YouTube watch / short URLs -> embed iframe.
 */
final class YouTubeProvider implements EmbedProviderInterface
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
			'<iframe src="https://www.youtube.com/embed/'.rawurlencode($id).
			'" class="iikiti-embed__iframe" allowfullscreen loading="lazy" '.
			'referrerpolicy="no-referrer" title="YouTube video"></iframe>'.
			'</div>';
	}

	private function extractId(string $url): ?string
	{
		$parsed = UriHelper::parseAbsoluteAuthorityUrl($url, ['http', 'https']);
		if (null === $parsed) {
			return null;
		}

		$host = strtolower((string) $parsed->getAsciiHost());
		$segments = array_values(array_filter(explode('/', $parsed->getPath()), static fn (string $s): bool => '' !== $s));
		$candidate = null;

		if ('youtu.be' === $host) {
			$candidate = $segments[0] ?? null;
		} elseif (in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtube-nocookie.com', 'www.youtube-nocookie.com'], true)) {
			if (($segments[0] ?? null) === 'watch') {
				parse_str($parsed->getQuery() ?? '', $query);
				$candidate = is_string($query['v'] ?? null) ? $query['v'] : null;
			} elseif (in_array($segments[0] ?? null, ['embed', 'shorts', 'v'], true)) {
				$candidate = $segments[1] ?? null;
			}
		}

		return is_string($candidate) && 1 === preg_match('/^[A-Za-z0-9_-]{11}$/', $candidate) ? $candidate : null;
	}
}
