<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\DependencyInjection;

use iikiti\CMS\Geo\GeoResolverInterface;
use iikiti\Extension\GeoRouting\Resolver\CompositeGeoResolver;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Deterministically aliases the core GeoResolverInterface contract to
 * CompositeGeoResolver regardless of bundle load order.
 */
final class GeoResolverCompilerPass implements CompilerPassInterface
{
	public function process(ContainerBuilder $container): void
	{
		if (!$container->hasDefinition(CompositeGeoResolver::class)) {
			return;
		}

		$container->setAlias(GeoResolverInterface::class, CompositeGeoResolver::class)->
			setPublic(false);
	}
}
