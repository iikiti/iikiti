<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting;

use iikiti\CMS\Plugin\PluginBundle;
use iikiti\Extension\GeoRouting\DependencyInjection\GeoResolverCompilerPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class GeoRoutingBundle extends PluginBundle
{
	public const string PLUGIN_SLUG = 'iikiti-geo-routing';

	public function build(ContainerBuilder $container): void
	{
		parent::build($container);
		$container->addCompilerPass(new GeoResolverCompilerPass());
	}
}
