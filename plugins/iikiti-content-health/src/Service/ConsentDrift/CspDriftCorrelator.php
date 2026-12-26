<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Service\ConsentDrift;

use iikiti\CMS\Consent\ConsentBaselineSnapshot;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\ContentHealth\Entity\ContentHealthConsentDriftIssue;
use iikiti\Extension\CspReporting\Service\CspViolationAggregator;

/**
 * Correlates aggregated browser CSP violation telemetry from `iikiti-csp-reporting`
 * against the site's consent baseline, enforcing anti-spoofing minimum hit
 * thresholds and per-scan caps on CSP-only drift issues.
 */
final readonly class CspDriftCorrelator
{
	public function __construct(
		private ?CspViolationAggregator $cspAggregator = null,
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	/**
	 * @return array{
	 *     reportsCorrelated: int,
	 *     findings: list<array{
	 *         findingType: string,
	 *         identifier: string,
	 *         origin: string,
	 *         paths: list<string>,
	 *         signal: string,
	 *         hitCount: int
	 *     }>
	 * }
	 */
	public function correlateForSite(
		int $siteId,
		ConsentBaselineSnapshot $baseline,
		int $windowDays = 7,
		int $minHits = 3,
		int $maxNewOrigins = 50,
		int $minUniqueIps = 2,
	): array {
		if (null === $this->cspAggregator) {
			return ['reportsCorrelated' => 0, 'findings' => []];
		}

		if (null !== $this->activationChecker && !$this->activationChecker->isActive('iikiti-csp-reporting')) {
			return ['reportsCorrelated' => 0, 'findings' => []];
		}

		$aggregated = $this->cspAggregator->aggregateOriginsForSite(
			$siteId,
			max(1, $windowDays),
			max(1, $minHits),
			max(1, min(200, $maxNewOrigins * 2)),
		);

		$totalHits = 0;
		$findings = [];
		$byOrigin = [];

		foreach ($aggregated as $row) {
			$origin = strtolower(trim($row['blockedOrigin']));
			if ('' === $origin || in_array($origin, ['inline', 'eval', 'data', 'self'], true)) {
				continue;
			}
			// Anti-spoofing: reject single-IP forged report bursts.
			if ($row['uniqueIps'] < $minUniqueIps) {
				continue;
			}
			if ($baseline->matchesOrigin($origin)) {
				continue;
			}

			$totalHits += $row['hitCount'];
			if (!isset($byOrigin[$origin])) {
				$byOrigin[$origin] = [
					'findingType' => ContentHealthConsentDriftIssue::TYPE_CSP_VIOLATION_DRIFT,
					'identifier' => $origin,
					'origin' => $origin,
					'paths' => $row['samplePaths'],
					'signal' => 'csp_telemetry',
					'hitCount' => $row['hitCount'],
				];
			} else {
				$byOrigin[$origin]['hitCount'] += $row['hitCount'];
				$byOrigin[$origin]['paths'] = array_slice(
					array_values(array_unique([...$byOrigin[$origin]['paths'], ...$row['samplePaths']])),
					0,
					20,
				);
			}
		}

		$findings = array_slice(array_values($byOrigin), 0, max(1, $maxNewOrigins));

		return [
			'reportsCorrelated' => $totalHits,
			'findings' => $findings,
		];
	}
}
