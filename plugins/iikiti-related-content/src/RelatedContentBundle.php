<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent;

use iikiti\CMS\Plugin\PluginBundle;
use iikiti\Extension\RelatedContent\Contract\RelatedCandidateRankerInterface;
use iikiti\Extension\RelatedContent\Contract\RelatedItemPresenterInterface;
use iikiti\Extension\RelatedContent\Contract\RelatedItemsProviderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class RelatedContentBundle extends PluginBundle
{
	public const PLUGIN_SLUG = 'iikiti-related-content';

	#[\Override]
	public function build(ContainerBuilder $container): void
	{
		parent::build($container);

		$container->registerForAutoconfiguration(RelatedItemsProviderInterface::class)->
			addTag('iikiti.related_content.provider');
		$container->registerForAutoconfiguration(RelatedCandidateRankerInterface::class)->
			addTag('iikiti.related_content.ranker');
		$container->registerForAutoconfiguration(RelatedItemPresenterInterface::class)->
			addTag('iikiti.related_content.presenter');
	}
}
