<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Fragment;

use iikiti\CMS\Web\Fragment\FragmentContext;
use iikiti\CMS\Web\Fragment\FragmentProviderInterface;
use iikiti\CMS\Web\Fragment\FragmentResult;
use iikiti\Extension\ConsentManagement\Service\ConsentService;
use Twig\Environment;

/**
 * Renders the deterministic, edge-cache-safe consent banner container and
 * static site configuration block. Geo/GPC/user consent state resolves
 * client-side via GET /_privacy/bootstrap so anonymous HTML remains cacheable.
 */
final class ConsentBannerFragment implements FragmentProviderInterface
{
	public function __construct(
		private readonly Environment $twig,
		private readonly ?ConsentService $consentService = null,
	) {
	}

	public function getName(): string
	{
		return 'consent-management.banner';
	}

	public function render(FragmentContext $context): FragmentResult
	{
		$staticConfig = [
			'version' => 1,
			'bootstrapUrl' => '/_privacy/bootstrap',
			'consentUrl' => '/_privacy/consent',
			'syncTokenUrl' => '/_privacy/sync-token',
			'syncRedeemUrl' => '/_privacy/sync-redeem',
			'leakReportUrl' => '/_privacy/leak-report',
		];

		if (null !== $this->consentService && null !== $context->site) {
			$ctx = $this->consentService->resolveGroupContext($context->site);
			$staticConfig['version'] = $ctx['policyVersion'];
			$staticConfig['consentGroupId'] = $ctx['groupId'];
		}

		$configJson = json_encode(
			$staticConfig,
			JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
		);
		$html = $this->twig->render('@ConsentManagement/fragments/banner.html.twig', [
			'site' => $context->site,
			'locale' => $context->locale,
			'consentConfigJson' => $configJson,
		]);

		return new FragmentResult($html);
	}
}
