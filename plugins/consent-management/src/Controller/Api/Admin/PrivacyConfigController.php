<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\ConsentManagement\Service\ConsentService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin('consent-management')]
#[IsGranted('ROLE_ADMIN')]
final class PrivacyConfigController extends AbstractController
{
	/** @var list<string> */
	private const ALLOWED_BLOCKING_MODES = ['strict', 'balanced', 'audit_only'];
	/** @var list<string> */
	private const ALLOWED_CONSENT_MODES = ['basic', 'advanced'];

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly ConsentService $consentService,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	#[Route('/api/admin/privacy/config', name: 'api_admin_privacy_config', methods: ['GET'])]
	public function get(): JsonResponse
	{
		$ctx = $this->consentService->resolveGroupContext($this->site());
		$cfg = $ctx['config'];

		return new JsonResponse(array_merge($cfg, [
			'config' => $cfg,
			'policyVersion' => $ctx['policyVersion'],
			'consentGroupId' => $ctx['groupId'],
			'warnings' => $this->validateDarkPatterns($cfg),
		]));
	}

	#[Route('/api/admin/privacy/config', name: 'api_admin_privacy_config_update', methods: ['PUT', 'POST'])]
	public function update(Request $request): JsonResponse
	{
		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return new JsonResponse(['error' => 'Invalid JSON body.'], JsonResponse::HTTP_BAD_REQUEST);
		}

		$sanitized = $this->sanitizeConfig($data);
		$site = $this->site();
		$configuration = $site->getConfiguration();
		$before = (array) $configuration->getPluginConfiguration('consent-management');
		$next = array_replace_recursive($before, $sanitized);
		$configuration->setPluginConfiguration('consent-management', $next);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: 'Updated consent management configuration',
			action: 'consent_config_updated',
			objectType: 'Site',
			objectId: $site->getId(),
			beforeState: $before,
			afterState: $next,
			siteId: (int) ($site->getId() ?? 0),
		);

		return new JsonResponse(array_merge($next, [
			'config' => $next,
			'warnings' => $this->validateDarkPatterns($next),
		]));
	}

	/**
	 * @param array<string,mixed> $raw
	 *
	 * @return array<string,mixed>
	 */
	private function sanitizeConfig(array $raw): array
	{
		$out = [];
		if (isset($raw['version']) && is_numeric($raw['version'])) {
			$out['version'] = max(1, (int) $raw['version']);
		}
		if (isset($raw['blocking_mode']) && is_string($raw['blocking_mode']) && in_array($raw['blocking_mode'], self::ALLOWED_BLOCKING_MODES, true)) {
			$out['blocking_mode'] = $raw['blocking_mode'];
		}
		if (isset($raw['consent_mode']) && is_string($raw['consent_mode']) && in_array($raw['consent_mode'], self::ALLOWED_CONSENT_MODES, true)) {
			$out['consent_mode'] = $raw['consent_mode'];
		}
		if (isset($raw['tcf_cmp_id']) && is_numeric($raw['tcf_cmp_id'])) {
			$out['tcf_cmp_id'] = max(0, (int) $raw['tcf_cmp_id']);
		}
		if (isset($raw['tcf_cmp_version']) && is_numeric($raw['tcf_cmp_version'])) {
			$out['tcf_cmp_version'] = max(1, (int) $raw['tcf_cmp_version']);
		}
		if (isset($raw['framework_override']) && is_string($raw['framework_override'])) {
			$out['framework_override'] = substr(trim($raw['framework_override']), 0, 32);
		}
		if (array_key_exists('leak_monitor_enabled', $raw)) {
			$out['leak_monitor_enabled'] = (bool) $raw['leak_monitor_enabled'];
		}
		if (isset($raw['leak_monitor_sample_rate']) && is_numeric($raw['leak_monitor_sample_rate'])) {
			$out['leak_monitor_sample_rate'] = max(0.0, min(0.25, (float) $raw['leak_monitor_sample_rate']));
		}
		if (array_key_exists('url_passthrough', $raw)) {
			$out['url_passthrough'] = (bool) $raw['url_passthrough'];
		}
		if (array_key_exists('ads_data_redaction', $raw)) {
			$out['ads_data_redaction'] = (bool) $raw['ads_data_redaction'];
		}
		if (array_key_exists('store_raw_ip', $raw)) {
			$out['store_raw_ip'] = (bool) $raw['store_raw_ip'];
		}
		if (isset($raw['banner']) && is_array($raw['banner'])) {
			$banner = [];
			foreach (['layout', 'title', 'description', 'acceptAllLabel', 'rejectAllLabel', 'customizeLabel', 'saveLabel', 'doNotSellLabel'] as $k) {
				if (isset($raw['banner'][$k]) && is_string($raw['banner'][$k])) {
					$banner[$k] = substr(trim($raw['banner'][$k]), 0, 500);
				}
			}
			if (isset($raw['banner']['privacyPolicyUrl']) && is_string($raw['banner']['privacyPolicyUrl'])) {
				$safeUrl = UriHelper::sanitizeWebUrl($raw['banner']['privacyPolicyUrl'], ['https'], allowRootRelative: true, maxLength: 512);
				if (null !== $safeUrl) {
					$banner['privacyPolicyUrl'] = $safeUrl;
				}
			}
			if ([] !== $banner) {
				$out['banner'] = $banner;
			}
		}

		return $out;
	}

	/**
	 * @param array<string,mixed> $config
	 *
	 * @return list<string>
	 */
	private function validateDarkPatterns(array $config): array
	{
		$warnings = [];
		$banner = is_array($config['banner'] ?? null) ? $config['banner'] : [];
		if (false === ($banner['showRejectAll'] ?? true)) {
			$warnings[] = 'Hiding the Reject All button violates equal-prominence requirements under EU GDPR, UK GDPR, Quebec Law 25, and CPRA.';
		}
		if (0 === (int) ($config['tcf_cmp_id'] ?? 0)) {
			$warnings[] = 'IAB TCF v2.2 string emission is disabled until a registered IAB Europe CMP ID (tcf_cmp_id > 0) is configured.';
		}

		return $warnings;
	}

	private function site(): Site
	{
		if (!SiteRegistry::hasCurrent()) {
			throw new NotFoundHttpException('No site.');
		}

		return SiteRegistry::getCurrent();
	}
}
