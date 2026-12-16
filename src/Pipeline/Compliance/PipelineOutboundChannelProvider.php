<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Compliance;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Pipeline\Pipeline;
use iikiti\CMS\Entity\Pipeline\PipelineVersion;
use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\CMS\Pipeline\Registry\PipelineActionRegistry;

final readonly class PipelineOutboundChannelProvider implements OutboundChannelProviderInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private PipelineActionRegistry $actionRegistry,
	) {
	}

	public function getPluginSlug(): string
	{
		return 'core';
	}

	/**
	 * @return list<OutboundChannelDescriptor>
	 */
	public function getRegisteredChannels(?int $siteId = null): array
	{
		$criteria = ['enabled' => true];
		if (null !== $siteId) {
			$criteria['siteId'] = $siteId;
		}

		$pipelines = $this->entityManager->getRepository(Pipeline::class)->findBy($criteria);
		$versionIds = [];
		foreach ($pipelines as $pipeline) {
			if (null !== $pipeline->getCurrentVersionId()) {
				$versionIds[] = $pipeline->getCurrentVersionId();
			}
		}
		$versionsById = [];
		if ([] !== $versionIds) {
			foreach ($this->entityManager->getRepository(PipelineVersion::class)->findBy(['id' => array_values(array_unique($versionIds))]) as $v) {
				if (null !== $v->getId()) {
					$versionsById[$v->getId()] = $v;
				}
			}
		}

		$channels = [];

		foreach ($pipelines as $pipeline) {
			$versionId = $pipeline->getCurrentVersionId();
			if (null === $versionId) {
				continue;
			}
			$version = $versionsById[$versionId] ?? null;
			if (null === $version) {
				continue;
			}

			foreach ($version->getActionKeys() as $actionKey) {
				$descriptor = $this->actionRegistry->get($actionKey);
				if (null === $descriptor || !$descriptor->isOutboundChannel) {
					continue;
				}

				$channels[] = new OutboundChannelDescriptor(
					siteId: $pipeline->getSiteId(),
					channelType: $descriptor->outboundChannelType ?? OutboundChannelDescriptor::TYPE_INTEGRATION,
					pluginSlug: 'core',
					externalKey: sprintf('pipeline.%d.%s', (int) $pipeline->getId(), $actionKey),
					name: sprintf('%s (%s)', $pipeline->getName(), $descriptor->label),
					enabled: $pipeline->isEnabled(),
					adminUrl: sprintf('#/pipelines?id=%d', (int) $pipeline->getId()),
				);
			}
		}

		return $channels;
	}
}
