<?php

declare(strict_types=1);

namespace iikiti\CMS\DependencyInjection\Compiler;

use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\CMS\Query\Table\TableRegistry;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Compiles all `iikiti.query.table_provider` registrations once at container
 * build time and injects the resulting OPcache-friendly array into
 * {@see TableRegistry}, eliminating per-request registration overhead.
 */
final class TableRegistryCompilerPass implements CompilerPassInterface
{
	public function process(ContainerBuilder $container): void
	{
		if (!$container->hasDefinition(TableRegistry::class)) {
			return;
		}

		$entries = [];
		foreach (array_keys($container->findTaggedServiceIds('iikiti.query.table_provider')) as $serviceId) {
			$definition = $container->getDefinition($serviceId);
			$class = $definition->getClass() ?? $serviceId;
			if (!is_subclass_of($class, TableProviderInterface::class)) {
				continue;
			}

			foreach ($class::getTables() as $tableDefinition) {
				$entries[] = [
					'providerClass' => $class,
					'definition' => $tableDefinition,
				];
			}
		}

		$compiled = TableRegistry::compile($entries);
		$container->getDefinition(TableRegistry::class)->setArgument('$compiledData', $compiled);
	}
}
