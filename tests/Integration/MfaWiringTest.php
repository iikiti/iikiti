<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use iikiti\CMS\Authentication\Mail\MfaCodeMailerInterface;
use iikiti\CMS\Authentication\Mfa\MfaFactorProviderRegistry;
use iikiti\CMS\Authentication\Mfa\MfaWorkflowDefinitionResolver;
use iikiti\CMS\Security\AccessHandler;
use iikiti\CMS\Workflow\Definition\WorkflowInteractiveDefinitionResolver;
use iikiti\CMS\Workflow\StepProvider\MfaStepProvider;
use iikiti\CMS\Workflow\WorkflowFactoryInterface;
use iikiti\CMS\Workflow\WorkflowGraphFactoryInterface;
use iikiti\CMS\Workflow\WorkflowGraphStepFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * Verifies the multi-factor services and routes are wired into the kernel.
 */
final class MfaWiringTest extends KernelTestCase
{
	public function testMfaRoutesAreRegistered(): void
	{
		self::bootKernel();

		$router = self::getContainer()->get('router');
		self::assertInstanceOf(RouterInterface::class, $router);

		$routes = $router->getRouteCollection();
		$mfaRoute = $routes->get('mfa_challenge');
		self::assertNotNull($mfaRoute);
		self::assertSame('/api/auth/mfa/challenge', $mfaRoute->getPath());
		$multiStepRoute = $routes->get('multi_step_form');
		$multiStepDbRoute = $routes->get('multi_step_form_db');
		self::assertNotNull($multiStepRoute);
		self::assertNotNull($multiStepDbRoute);
		self::assertSame('/api/forms/{workflow}', $multiStepRoute->getPath());
		self::assertSame('/api/forms/db/{workflow}', $multiStepDbRoute->getPath());
		$loginRoute = $routes->get('api_auth_login');
		self::assertNotNull($loginRoute);
		self::assertSame('/api/auth/login', $loginRoute->getPath());
		self::assertSame(['POST'], $loginRoute->getMethods());
		self::assertSame('/api/auth/logout', $routes->get('html_logout')?->getPath());
		self::assertNotNull($routes->get('multi_step_form'));
		self::assertNotNull($routes->get('multi_step_form_db'));
	}

	public function testMfaServicesAreRegistered(): void
	{
		self::bootKernel();

		$container = self::getContainer();

		self::assertInstanceOf(MfaStepProvider::class, $container->get(MfaStepProvider::class));
		self::assertInstanceOf(MfaFactorProviderRegistry::class, $container->get(MfaFactorProviderRegistry::class));
		self::assertInstanceOf(MfaWorkflowDefinitionResolver::class, $container->get(MfaWorkflowDefinitionResolver::class));
		self::assertInstanceOf(WorkflowInteractiveDefinitionResolver::class, $container->get(WorkflowInteractiveDefinitionResolver::class));
		self::assertInstanceOf(WorkflowGraphStepFactory::class, $container->get(WorkflowGraphStepFactory::class));
		self::assertInstanceOf(AccessHandler::class, $container->get(AccessHandler::class));
		self::assertInstanceOf(WorkflowFactoryInterface::class, $container->get(WorkflowFactoryInterface::class));
		self::assertInstanceOf(WorkflowGraphFactoryInterface::class, $container->get(WorkflowGraphFactoryInterface::class));
		self::assertInstanceOf(MfaCodeMailerInterface::class, $container->get(MfaCodeMailerInterface::class));
	}
}
