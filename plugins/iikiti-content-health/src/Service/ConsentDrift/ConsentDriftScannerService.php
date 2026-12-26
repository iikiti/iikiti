<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Service\ConsentDrift;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Consent\ConsentBaselineResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\Extension\ContentHealth\Entity\ContentHealthConsentDriftIssue;
use iikiti\Extension\ContentHealth\Entity\ContentHealthConsentDriftScan;
use iikiti\Extension\ContentHealth\Service\ContentHealthSettings;
use Symfony\Component\Lock\LockFactory;

/**
 * Orchestrates 3-source consent & third-party script drift scans per site with
 * per-site locking, fingerprint deduplication, vendor matching, and auto-resolution.
 */
final readonly class ConsentDriftScannerService
{
	private const AUTO_RESOLVE_MISSED_SCANS = 2;

	/** @var array<string, string> */
	private const KNOWN_VENDORS = [
		'googletagmanager.com' => 'Google Tag Manager',
		'google-analytics.com' => 'Google Analytics',
		'doubleclick.net' => 'Google Ads',
		'googlesyndication.com' => 'Google AdSense',
		'connect.facebook.net' => 'Meta Pixel',
		'facebook.com' => 'Meta',
		'snap.licdn.com' => 'LinkedIn Insight Tag',
		'analytics.tiktok.com' => 'TikTok Pixel',
		'hotjar.com' => 'Hotjar',
		'clarity.ms' => 'Microsoft Clarity',
		'bat.bing.com' => 'Microsoft Advertising',
		'youtube.com' => 'YouTube',
		'youtube-nocookie.com' => 'YouTube (Privacy Enhanced)',
		'vimeo.com' => 'Vimeo',
		'platform.twitter.com' => 'X (Twitter)',
		'google.com' => 'Google',
		'gstatic.com' => 'Google Static',
		'fonts.googleapis.com' => 'Google Fonts',
		'_ga' => 'Google Analytics',
		'_gid' => 'Google Analytics',
		'_fbp' => 'Meta Pixel',
		'_fbc' => 'Meta Pixel',
		'_hjid' => 'Hotjar',
		'_clck' => 'Microsoft Clarity',
		'_clsk' => 'Microsoft Clarity',
	];

	public function __construct(
		private EntityManagerInterface $entityManager,
		private ConsentBaselineResolver $baselineResolver,
		private LivePageConsentDriftScanner $liveScanner,
		private CspDriftCorrelator $cspCorrelator,
		private ContentHealthSettings $settings,
		private LockFactory $lockFactory,
		private AuditRecorder $audit,
		private ?HeadlessConsentScannerInterface $headlessScanner = null,
	) {
	}

	public function runForSite(
		Site $site,
		string $triggerType = ContentHealthConsentDriftScan::TRIGGER_MANUAL,
		bool $forceHeadless = false,
	): ContentHealthConsentDriftScan {
		$siteId = (int) ($site->getId() ?? 0);
		$scan = new ContentHealthConsentDriftScan($siteId, $triggerType);
		$scan->setStatus(ContentHealthConsentDriftScan::STATUS_RUNNING);
		$scan->setStartedAt(new \DateTimeImmutable());
		$this->entityManager->persist($scan);
		$this->entityManager->flush();

		$lock = $this->lockFactory->createLock('content_health_consent_drift_'.$siteId, 300.0);
		if (!$lock->acquire()) {
			$scan->setStatus(ContentHealthConsentDriftScan::STATUS_FAILED);
			$scan->setErrorMessage('Another consent drift scan is already running for this site.');
			$scan->setCompletedAt(new \DateTimeImmutable());
			$this->entityManager->flush();

			return $scan;
		}

		try {
			$cfg = $this->settings->forSite($site);
			$baseline = $this->baselineResolver->resolveForSite($siteId);

			// Source 1: Built-in PHP live rendered-page scanner
			$liveResult = $this->liveScanner->scanSite($site, $baseline, $cfg['drift_max_pages']);
			$scan->setPagesScanned($liveResult['pagesScanned']);

			// Source 2: CSP violation telemetry correlator
			$cspResult = $this->cspCorrelator->correlateForSite(
				$siteId,
				$baseline,
				$cfg['drift_csp_window_days'],
				$cfg['drift_csp_min_hits'],
				$cfg['drift_csp_max_new_per_scan'],
			);
			$scan->setCspReportsCorrelated($cspResult['reportsCorrelated']);

			// Aggregate findings by fingerprint
			/** @var array<string, array{findingType: string, identifier: string, origin: ?string, signals: list<string>, paths: list<string>, cspHits: int}> $merged */
			$merged = [];

			foreach ($liveResult['findings'] as $f) {
				$fp = ContentHealthConsentDriftIssue::computeFingerprint($siteId, $f['findingType'], $f['identifier'], $f['origin']);
				if (!isset($merged[$fp])) {
					$merged[$fp] = [
						'findingType' => $f['findingType'],
						'identifier' => $f['identifier'],
						'origin' => $f['origin'],
						'signals' => [$f['signal']],
						'paths' => [$f['path']],
						'cspHits' => 0,
					];
				} else {
					$merged[$fp]['signals'][] = $f['signal'];
					$merged[$fp]['paths'][] = $f['path'];
				}
			}

			// Merge CSP telemetry: elevate matching origin findings or create csp_violation_drift issue.
			foreach ($cspResult['findings'] as $c) {
				$origin = $c['origin'];
				$matchedExisting = false;
				foreach ($merged as &$entry) {
					if (null !== $entry['origin'] && strtolower($entry['origin']) === $origin) {
						$entry['signals'][] = 'csp_telemetry';
						$entry['paths'] = [...$entry['paths'], ...$c['paths']];
						$entry['cspHits'] += $c['hitCount'];
						$matchedExisting = true;
					}
				}
				unset($entry);

				if (!$matchedExisting) {
					$fp = ContentHealthConsentDriftIssue::computeFingerprint($siteId, $c['findingType'], $c['identifier'], $origin);
					$merged[$fp] = [
						'findingType' => $c['findingType'],
						'identifier' => $c['identifier'],
						'origin' => $origin,
						'signals' => ['csp_telemetry'],
						'paths' => $c['paths'],
						'cspHits' => $c['hitCount'],
					];
				}
			}

			// Source 3: Optional headless Playwright runner
			if (($cfg['drift_headless_enabled'] || $forceHeadless) && null !== $this->headlessScanner && $this->headlessScanner->isAvailable()) {
				$headlessFindings = $this->headlessScanner->scanPaths($site, array_slice($liveResult['scannedPaths'], 0, 10));
				$scan->setHeadlessUsed(true);
				foreach ($headlessFindings as $hf) {
					if (ContentHealthConsentDriftIssue::TYPE_UNDECLARED_COOKIE === $hf['findingType'] && $baseline->matchesCookie($hf['identifier'])) {
						continue;
					}
					if (ContentHealthConsentDriftIssue::TYPE_UNDECLARED_STORAGE_KEY === $hf['findingType']) {
						[$st, $k] = array_pad(explode(':', $hf['identifier'], 2), 2, '');
						if ($baseline->matchesStorageKey($st, $k)) {
							continue;
						}
					}
					if (null !== $hf['origin'] && $baseline->matchesOrigin($hf['origin'])) {
						continue;
					}

					$fp = ContentHealthConsentDriftIssue::computeFingerprint($siteId, $hf['findingType'], $hf['identifier'], $hf['origin']);
					if (!isset($merged[$fp])) {
						$merged[$fp] = [
							'findingType' => $hf['findingType'],
							'identifier' => $hf['identifier'],
							'origin' => $hf['origin'],
							'signals' => [$hf['signal']],
							'paths' => [$hf['path']],
							'cspHits' => 0,
						];
					} else {
						$merged[$fp]['signals'][] = $hf['signal'];
						$merged[$fp]['paths'][] = $hf['path'];
					}
				}
			}

			$now = new \DateTimeImmutable();
			$repo = $this->entityManager->getRepository(ContentHealthConsentDriftIssue::class);
			/** @var list<ContentHealthConsentDriftIssue> $existingAll */
			$existingAll = $repo->findBy(['siteId' => $siteId]);
			$existingByFp = [];
			foreach ($existingAll as $issue) {
				$existingByFp[$issue->getFingerprint()] = $issue;
			}

			$opened = 0;
			$resolved = 0;

			foreach ($merged as $fp => $data) {
				$signals = array_values(array_unique($data['signals']));
				$paths = array_slice(array_values(array_unique($data['paths'])), 0, 20);
				$vendor = $this->matchKnownVendor($data['identifier'], $data['origin']);
				$severity = $this->classifySeverity($data['findingType'], $signals, $data['cspHits']);
				$hint = $this->buildRemediationHint($data['findingType'], $vendor);

				if (isset($existingByFp[$fp])) {
					$issue = $existingByFp[$fp];
					$issue->setLastDetectedAt($now);
					$issue->setMissedScans(0);
					$issue->setSourceSignals(array_values(array_unique([...$issue->getSourceSignals(), ...$signals])));
					$issue->setAffectedPaths($paths);
					$issue->setCspViolationCount(max($issue->getCspViolationCount(), $data['cspHits']));
					$issue->setSeverity($severity);
					if (null !== $vendor) {
						$issue->setMatchedKnownVendor($vendor);
					}
					if (ContentHealthConsentDriftIssue::STATUS_RESOLVED === $issue->getStatus()) {
						$issue->setStatus(ContentHealthConsentDriftIssue::STATUS_OPEN);
						$issue->setResolvedAt(null);
						++$opened;
					}
				} else {
					$issue = new ContentHealthConsentDriftIssue(
						$siteId,
						$fp,
						$data['findingType'],
						$data['identifier'],
						$data['origin'],
					);
					$issue->setSeverity($severity);
					$issue->setSourceSignals($signals);
					$issue->setAffectedPaths($paths);
					$issue->setCspViolationCount($data['cspHits']);
					$issue->setMatchedKnownVendor($vendor);
					$issue->setRemediationHint($hint);
					$this->entityManager->persist($issue);
					++$opened;
				}
			}

			// Auto-resolve previously open issues not seen for N consecutive scans.
			foreach ($existingByFp as $fp => $issue) {
				if (isset($merged[$fp])) {
					continue;
				}
				if (ContentHealthConsentDriftIssue::STATUS_OPEN !== $issue->getStatus()) {
					continue;
				}
				$missed = $issue->getMissedScans() + 1;
				$issue->setMissedScans($missed);
				if ($missed >= self::AUTO_RESOLVE_MISSED_SCANS) {
					$issue->setStatus(ContentHealthConsentDriftIssue::STATUS_RESOLVED);
					$issue->setResolvedAt($now);
					$issue->setResolutionNote('Auto-resolved after '.$missed.' clean scans.');
					++$resolved;
				}
			}

			$scan->setFindingsOpened($opened);
			$scan->setFindingsResolved($resolved);
			$scan->setStatus(ContentHealthConsentDriftScan::STATUS_COMPLETED);
			$scan->setCompletedAt($now);
			$this->entityManager->flush();

			$this->audit->record(
				summary: sprintf(
					'Consent drift scan completed (%d pages, %d opened, %d resolved)',
					$scan->getPagesScanned(),
					$opened,
					$resolved,
				),
				action: 'health_drift_scan',
				objectType: 'content_health_consent_drift_scan',
				objectId: $scan->getId(),
				siteId: $siteId,
				actorType: ContentHealthConsentDriftScan::TRIGGER_MANUAL === $triggerType ? 'user' : 'system',
			);
		} catch (\Throwable $e) {
			if ($this->entityManager->isOpen()) {
				$scan->setStatus(ContentHealthConsentDriftScan::STATUS_FAILED);
				$scan->setErrorMessage(mb_substr($e->getMessage(), 0, 1000));
				$scan->setCompletedAt(new \DateTimeImmutable());
				$this->entityManager->flush();
			}
		} finally {
			$lock->release();
		}

		return $scan;
	}

	private function matchKnownVendor(string $identifier, ?string $origin): ?string
	{
		$haystack = strtolower($identifier.' '.($origin ?? ''));
		foreach (self::KNOWN_VENDORS as $needle => $label) {
			if (str_contains($haystack, $needle)) {
				return $label;
			}
		}

		return null;
	}

	/**
	 * @param list<string> $signals
	 */
	private function classifySeverity(string $findingType, array $signals, int $cspHits): string
	{
		$multiSignal = count($signals) >= 2;
		if (ContentHealthConsentDriftIssue::TYPE_INLINE_TRACKER_LOADER === $findingType) {
			return ContentHealthConsentDriftIssue::SEVERITY_CRITICAL;
		}
		if ($multiSignal || $cspHits >= 25) {
			return ContentHealthConsentDriftIssue::SEVERITY_HIGH;
		}
		if (in_array($findingType, [
			ContentHealthConsentDriftIssue::TYPE_UNDECLARED_COOKIE,
			ContentHealthConsentDriftIssue::TYPE_UNDECLARED_SCRIPT_ORIGIN,
		], true)) {
			return ContentHealthConsentDriftIssue::SEVERITY_HIGH;
		}

		return ContentHealthConsentDriftIssue::SEVERITY_MEDIUM;
	}

	private function buildRemediationHint(string $findingType, ?string $vendor): string
	{
		$vendorPrefix = null !== $vendor ? sprintf('Detected likely vendor: %s. ', $vendor) : '';

		return match ($findingType) {
			ContentHealthConsentDriftIssue::TYPE_UNDECLARED_COOKIE => $vendorPrefix.'Declare this cookie in the owning plugin manifest (`privacy.cookies`) or in Consent Management Services, or add it to the Content Health allowlist if strictly necessary.',
			ContentHealthConsentDriftIssue::TYPE_UNDECLARED_STORAGE_KEY => $vendorPrefix.'Declare this browser storage key in `privacy.storage_keys` or Consent Management Services, or gate the script behind consent.',
			ContentHealthConsentDriftIssue::TYPE_UNDECLARED_SCRIPT_ORIGIN,
			ContentHealthConsentDriftIssue::TYPE_INLINE_TRACKER_LOADER => $vendorPrefix.'Register this script origin in Consent Management Services with the appropriate blocking mode, or remove the undeclared loader from templates/GTM/custom JS.',
			ContentHealthConsentDriftIssue::TYPE_UNDECLARED_EMBED_ORIGIN => $vendorPrefix.'Wrap this third-party embed using EmbedConsentGateInterface or declare its origin in Consent Management Services.',
			ContentHealthConsentDriftIssue::TYPE_CSP_VIOLATION_DRIFT => $vendorPrefix.'Runtime CSP violations indicate a dynamic script/origin (e.g., GTM or third-party widget). Either declare and consent-gate it, remove it, or allowlist it with justification.',
			default => $vendorPrefix.'Declare this external origin in Consent Management Services or add an approved exception to the Content Health allowlist.',
		};
	}
}
