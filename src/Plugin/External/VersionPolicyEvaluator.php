<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\External;

use Composer\Semver\Comparator;
use Composer\Semver\VersionParser;
use iikiti\CMS\Plugin\External\Model\ExternalVersionPolicy;

/**
 * Evaluates SemVer tag/release candidates against an {@see ExternalVersionPolicy}
 * and reports the highest eligible candidate as well as any blocked newer major version.
 */
final class VersionPolicyEvaluator
{
	private readonly VersionParser $parser;

	public function __construct()
	{
		$this->parser = new VersionParser();
	}

	/**
	 * @param list<array{ref: string, version?: string|null, releaseNotes?: string|null}> $candidates
	 *
	 * @return array{selected: array{ref: string, version: string, normalized: string, releaseNotes: ?string}|null, blockedMajorVersion: ?string}
	 */
	public function selectCandidate(
		array $candidates,
		?string $currentVersion,
		ExternalVersionPolicy $policy,
		bool $allowPrerelease = false,
		?string $tagPrefix = null,
	): array {
		$parsedCurrent = null;
		$currentParts = null;
		if (null !== $currentVersion && '' !== trim($currentVersion)) {
			try {
				$parsedCurrent = $this->parser->normalize($currentVersion);
				$currentParts = $this->extractMajorMinor($parsedCurrent);
			} catch (\UnexpectedValueException) {
				$parsedCurrent = null;
			}
		}

		$prefix = null !== $tagPrefix ? trim($tagPrefix) : '';
		$eligible = [];
		$blockedMajor = null;

		foreach ($candidates as $candidate) {
			$ref = trim($candidate['ref']);
			if ('' === $ref) {
				continue;
			}

			$rawVersion = $candidate['version'] ?? null;
			if (null === $rawVersion || '' === trim($rawVersion)) {
				if ('' !== $prefix) {
					if (!str_starts_with($ref, $prefix)) {
						continue;
					}
					$rawVersion = substr($ref, strlen($prefix));
				} else {
					$rawVersion = ltrim($ref, 'vV');
				}
			} elseif ('' !== $prefix && !str_starts_with($ref, $prefix)) {
				continue;
			}

			try {
				$normalized = $this->parser->normalize($rawVersion);
			} catch (\UnexpectedValueException) {
				continue;
			}

			if (!$allowPrerelease && 'stable' !== VersionParser::parseStability($normalized)) {
				continue;
			}

			if (null !== $parsedCurrent && !Comparator::greaterThan($normalized, $parsedCurrent)) {
				continue;
			}

			$cleanVersion = ltrim($rawVersion, 'vV');
			$entry = [
				'ref' => $ref,
				'version' => '' !== $cleanVersion ? $cleanVersion : $normalized,
				'normalized' => $normalized,
				'releaseNotes' => $candidate['releaseNotes'] ?? null,
			];

			if (null === $parsedCurrent || null === $currentParts) {
				// Initial install: allow all policies except Pinned to pick the newest candidate.
				if (ExternalVersionPolicy::Pinned === $policy) {
					continue;
				}
				$eligible[] = $entry;
				continue;
			}

			if ($this->isAllowedByPolicy($currentParts, $normalized, $policy)) {
				$eligible[] = $entry;
				continue;
			}

			// Track the highest newer major version excluded by policy for UI/CLI visibility.
			$candidateParts = $this->extractMajorMinor($normalized);
			if (
				null !== $candidateParts &&
				$candidateParts['major'] > $currentParts['major'] &&
				(null === $blockedMajor || Comparator::greaterThan($normalized, $blockedMajor['normalized']))
			) {
				$blockedMajor = $entry;
			}
		}

		if ([] === $eligible) {
			return [
				'selected' => null,
				'blockedMajorVersion' => $blockedMajor['version'] ?? null,
			];
		}

		usort(
			$eligible,
			static fn (array $a, array $b): int => Comparator::greaterThan($a['normalized'], $b['normalized']) ? -1 : (Comparator::equalTo($a['normalized'], $b['normalized']) ? 0 : 1),
		);

		return [
			'selected' => $eligible[0],
			'blockedMajorVersion' => $blockedMajor['version'] ?? null,
		];
	}

	/**
	 * @param array{major: int, minor: int} $currentParts
	 */
	private function isAllowedByPolicy(array $currentParts, string $candidateNormalized, ExternalVersionPolicy $policy): bool
	{
		if (ExternalVersionPolicy::All === $policy) {
			return true;
		}
		if (ExternalVersionPolicy::Pinned === $policy) {
			return false;
		}

		$candidateParts = $this->extractMajorMinor($candidateNormalized);
		if (null === $candidateParts) {
			return false;
		}

		// Pre-1.0 versions (0.y.z): follow SemVer caret/tilde semantics so both
		// exclude_major and patch_only restrict updates to 0.y.*.
		if (0 === $currentParts['major']) {
			return 0 === $candidateParts['major'] && $candidateParts['minor'] === $currentParts['minor'];
		}

		return match ($policy) {
			ExternalVersionPolicy::ExcludeMajor => $candidateParts['major'] === $currentParts['major'],
			ExternalVersionPolicy::PatchOnly => $candidateParts['major'] === $currentParts['major'] && $candidateParts['minor'] === $currentParts['minor'],
		};
	}

	/**
	 * @return array{major: int, minor: int}|null
	 */
	private function extractMajorMinor(string $normalized): ?array
	{
		if (1 !== preg_match('/^(\d+)\.(\d+)\./', $normalized, $matches)) {
			return null;
		}

		return [
			'major' => (int) $matches[1],
			'minor' => (int) $matches[2],
		];
	}
}
