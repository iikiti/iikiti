<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Protocol;

use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\Extension\SsoScim\Exception\ScimException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Computes canonical-JSON weak ETags (`W/"<32 hex>"`) for SCIM resources and
 * performs RFC 7232 weak ETag comparison for If-Match / If-None-Match.
 */
final readonly class ScimEtagCalculator
{
	public function __construct(
		private ?ProfilerTimer $timer = null,
	) {
	}

	/**
	 * @param array<string, mixed> $representation
	 */
	public function compute(array $representation): string
	{
		$calc = function () use ($representation): string {
			$stripped = $representation;
			if (isset($stripped['meta']) && \is_array($stripped['meta'])) {
				unset($stripped['meta']['version'], $stripped['meta']['lastModified']);
			}

			$normalized = $this->canonicalize($stripped);
			$json = json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

			return sprintf('W/"%s"', substr(hash('sha256', $json), 0, 32));
		};

		return null !== $this->timer ?
			$this->timer->measure('iikiti.scim.etag', $calc, 'scim') :
			$calc();
	}

	/**
	 * Checks whether an `If-Match` or `If-None-Match` header matches `$currentEtag`
	 * using RFC 7232 weak comparison.
	 */
	public function matchesHeader(string $headerValue, string $currentEtag): bool
	{
		$trimmed = trim($headerValue);
		if ('' === $trimmed) {
			throw new ScimException(Response::HTTP_BAD_REQUEST, 'Empty ETag precondition header.', 'invalidSyntax');
		}
		if ('*' === $trimmed) {
			return true;
		}

		$currentOpaque = $this->extractOpaqueTag($currentEtag);
		$tags = array_map('trim', explode(',', $trimmed));

		foreach ($tags as $tag) {
			$opaque = $this->extractOpaqueTag($tag);
			if (hash_equals($currentOpaque, $opaque)) {
				return true;
			}
		}

		return false;
	}

	private function extractOpaqueTag(string $tag): string
	{
		if (1 !== preg_match('/^(?:W\/)?"([^"]*)"$/', $tag, $m)) {
			throw new ScimException(Response::HTTP_BAD_REQUEST, sprintf('Malformed ETag value "%s".', $tag), 'invalidSyntax');
		}

		return $m[1];
	}

	private function canonicalize(mixed $value): mixed
	{
		if (!\is_array($value)) {
			return $value;
		}

		if (array_is_list($value)) {
			$items = array_map(fn (mixed $v): mixed => $this->canonicalize($v), $value);
			usort($items, static function (mixed $a, mixed $b): int {
				$ja = json_encode($a, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
				$jb = json_encode($b, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

				return strcmp((string) $ja, (string) $jb);
			});

			return $items;
		}

		ksort($value);
		foreach ($value as $k => $v) {
			$value[$k] = $this->canonicalize($v);
		}

		return $value;
	}
}
