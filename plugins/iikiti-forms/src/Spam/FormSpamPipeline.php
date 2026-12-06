<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Spam;

use iikiti\CMS\Forms\Spam\FormSpamContext;
use iikiti\CMS\Forms\Spam\FormSpamLayerDescriptorInterface;
use iikiti\CMS\Forms\Spam\FormSpamLayerInterface;
use iikiti\CMS\Forms\Spam\FormSpamLayerResult;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class FormSpamPipeline
{
	/** @var list<FormSpamLayerInterface> */
	private array $layers;

	/**
	 * @param iterable<FormSpamLayerInterface> $layers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.forms.spam_layer')]
		iterable $layers,
		private FormFirewallBridge $firewallBridge,
		private ?LoggerInterface $logger = null,
	) {
		$list = [];
		foreach ($layers as $layer) {
			$list[] = $layer;
		}
		usort($list, static fn (FormSpamLayerInterface $a, FormSpamLayerInterface $b): int => $b->getPriority() <=> $a->getPriority());
		$this->layers = $list;
	}

	/**
	 * @return list<array{key:string,priority:int,label:string,description:string,isRemote:bool,pluginSlug:?string,configured:bool}>
	 */
	public function describeLayers(int $siteId): array
	{
		$out = [];
		foreach ($this->layers as $layer) {
			if ($layer instanceof FormSpamLayerDescriptorInterface) {
				$out[] = [
					'key' => $layer->getKey(),
					'priority' => $layer->getPriority(),
					'label' => $layer->getLabel(),
					'description' => $layer->getDescription(),
					'isRemote' => $layer->isRemote(),
					'pluginSlug' => $layer->getPluginSlug(),
					'configured' => $layer->isConfiguredForSite($siteId),
				];
			} else {
				$out[] = [
					'key' => $layer->getKey(),
					'priority' => $layer->getPriority(),
					'label' => ucwords(str_replace('_', ' ', $layer->getKey())),
					'description' => '',
					'isRemote' => false,
					'pluginSlug' => null,
					'configured' => true,
				];
			}
		}

		return $out;
	}

	/**
	 * @return array{decision:'pass'|'flag_spam'|'reject',totalScore:int,signals:list<array<string,mixed>>,silentReject:bool,httpStatus:int,rejectionMessage:string}
	 */
	public function evaluate(FormSpamContext $context): array
	{
		$totalScore = 0;
		$signals = [];
		$totalStrikeWeight = 0;
		$primaryStrikeCode = '';
		$primaryStrikeDetail = '';
		$threshold = is_numeric($context->formSpamConfig['spamThreshold'] ?? null) ? (int) $context->formSpamConfig['spamThreshold'] : 50;
		$firewallEnabled = false !== ($context->formSpamConfig['firewallStrikesEnabled'] ?? true);

		foreach ($this->layers as $layer) {
			try {
				$result = $layer->evaluate($context);
			} catch (\Throwable $e) {
				$this->logger?->warning('Form spam layer threw an exception and failed open.', [
					'layer' => $layer->getKey(),
					'siteId' => $context->siteId,
					'formSlug' => $context->formSlug,
					'exception' => $e->getMessage(),
				]);
				$signals[] = [
					'layer' => $layer->getKey(),
					'action' => FormSpamLayerResult::ACTION_PASS,
					'score' => 0,
					'code' => 'layer_error',
					'detail' => 'Layer failed open due to runtime error.',
				];
				continue;
			}
			if (FormSpamLayerResult::ACTION_PASS !== $result->action || $result->score > 0) {
				$totalScore += $result->score;
				$signals[] = $result->toSignalArray();
			}
			if ($result->firewallStrikeWeight > 0) {
				$totalStrikeWeight += $result->firewallStrikeWeight;
				if ('' === $primaryStrikeCode) {
					$primaryStrikeCode = '' !== $result->code ? $result->code : $result->layer;
					$primaryStrikeDetail = '' !== $result->detail ? $result->detail : 'Form spam layer triggered.';
				}
			}
			if (FormSpamLayerResult::ACTION_REJECT === $result->action) {
				if ($firewallEnabled && $totalStrikeWeight > 0) {
					$this->firewallBridge->recordSpamStrike(
						$context->siteId,
						$context->clientIp,
						$primaryStrikeCode,
						$primaryStrikeDetail,
						$totalStrikeWeight,
						$context->request,
						$context->formSlug,
					);
				}

				return [
					'decision' => FormSpamLayerResult::ACTION_REJECT,
					'totalScore' => $totalScore,
					'signals' => $signals,
					'silentReject' => $result->silentReject,
					'httpStatus' => $result->httpStatus,
					'rejectionMessage' => '' !== $result->detail ? $result->detail : 'Submission rejected by spam protection.',
				];
			}
		}

		if ($firewallEnabled && $totalStrikeWeight > 0) {
			$this->firewallBridge->recordSpamStrike(
				$context->siteId,
				$context->clientIp,
				$primaryStrikeCode,
				$primaryStrikeDetail,
				$totalStrikeWeight,
				$context->request,
				$context->formSlug,
			);
		}

		$decision = $totalScore >= $threshold ? FormSpamLayerResult::ACTION_FLAG_SPAM : FormSpamLayerResult::ACTION_PASS;

		return [
			'decision' => $decision,
			'totalScore' => $totalScore,
			'signals' => $signals,
			'silentReject' => false,
			'httpStatus' => 200,
			'rejectionMessage' => '',
		];
	}
}
