<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Pipeline;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\EcommerceLicensing\EcommerceLicensingBundle;
use iikiti\Extension\EcommerceLicensing\Service\LicenseLifecycleService;

final readonly class ExtendLicenseExpiryActionHandler implements PipelineActionHandlerInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private PluginActivationChecker $activationChecker,
		private LicenseLifecycleService $lifecycleService,
	) {
	}

	#[\Override]
	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		$siteId = $context->siteId;
		$licenseId = isset($context->inputs['license_id']) ? (int) $context->inputs['license_id'] : 0;
		$days = isset($context->inputs['days']) ? (int) $context->inputs['days'] : 0;

		$site = $siteId > 0 ? $this->entityManager->find(Site::class, $siteId) : null;
		if (!$site instanceof Site || $licenseId <= 0 || $days <= 0 || !$this->activationChecker->isActiveForSite(EcommerceLicensingBundle::PLUGIN_SLUG, $site)) {
			return PipelineNodeResult::stopSilently(['reason' => 'skipped_inactive_or_invalid']);
		}

		$license = $this->lifecycleService->extendExpiry($siteId, $licenseId, $days, 'system');

		return PipelineNodeResult::continue([
			'state' => $license->getState(),
			'expires_at' => $license->getExpiresAt()?->format(\DateTimeInterface::ATOM) ?? '',
		]);
	}
}
