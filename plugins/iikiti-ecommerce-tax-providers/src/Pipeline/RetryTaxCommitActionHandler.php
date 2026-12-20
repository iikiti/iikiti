<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\EcommerceTaxProviders\EcommerceTaxProvidersBundle;
use iikiti\Extension\EcommerceTaxProviders\Message\CommitTaxTransactionMessage;
use iikiti\Extension\EcommerceTaxProviders\Service\TaxProviderCredentialResolver;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class RetryTaxCommitActionHandler implements PipelineActionHandlerInterface
{
	public function __construct(
		private MessageBusInterface $messageBus,
		private TaxProviderCredentialResolver $credentialResolver,
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	#[\Override]
	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		// Always scope strictly to the pipeline's own site (never trust user-supplied site_id).
		$siteId = $context->siteId;
		$orderId = isset($context->inputs['order_id']) ? (int) $context->inputs['order_id'] : 0;
		$site = $this->credentialResolver->loadSite($siteId);
		if (null === $site || $orderId <= 0) {
			return PipelineNodeResult::stopSilently(['reason' => 'invalid_site_or_order_id']);
		}
		if (null !== $this->activationChecker && !$this->activationChecker->isActiveForSite(EcommerceTaxProvidersBundle::PLUGIN_SLUG, $site)) {
			return PipelineNodeResult::stopSilently(['reason' => 'plugin_inactive']);
		}

		$this->messageBus->dispatch(new CommitTaxTransactionMessage($siteId, $orderId));

		return PipelineNodeResult::continue(['queued' => true, 'order_id' => $orderId]);
	}
}
