<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\SsoScim;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ApplicationRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\Extension\SsoScim\Dto\ScimClientContext;
use iikiti\Extension\SsoScim\Entity\ScimClient;
use iikiti\Extension\SsoScim\Repository\ScimClientRepository;
use iikiti\Extension\SsoScim\Security\ScimClientAuthListener;
use iikiti\Extension\SsoScim\Security\ScimRateLimiter;
use iikiti\Extension\SsoScim\Security\ScimTokenGenerator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ScimClientAuthListenerTest extends TestCase
{
	public function testIgnoresNonScimPaths(): void
	{
		$listener = $this->makeListener(null);
		$event = $this->makeEvent(Request::create('/api/pages', 'GET'));
		$listener->onKernelRequest($event);

		self::assertNull($event->getResponse());
	}

	public function testRejectsMissingOrMalformedBearerToken(): void
	{
		$listener = $this->makeListener(null);

		$missing = $this->makeEvent(Request::create('/api/scim/v2/Users', 'GET'));
		$listener->onKernelRequest($missing);
		self::assertSame(401, $missing->getResponse()?->getStatusCode());

		$req = Request::create('/api/scim/v2/Users', 'GET');
		$req->headers->set('Authorization', 'Bearer wrongprefix_12345678901234567890');
		$wrongPrefix = $this->makeEvent($req);
		$listener->onKernelRequest($wrongPrefix);
		self::assertSame(401, $wrongPrefix->getResponse()?->getStatusCode());
	}

	public function testRejectsDisabledClient(): void
	{
		$gen = new ScimTokenGenerator();
		$tok = $gen->generate();
		$client = new ScimClient(0, 'Okta', $tok['hash'], $tok['prefix']);
		$client->setEnabled(false);

		$listener = $this->makeListener($client);
		$req = Request::create('/api/scim/v2/Users', 'GET');
		$req->headers->set('Authorization', 'Bearer '.$tok['plain']);
		$event = $this->makeEvent($req);
		$listener->onKernelRequest($event);

		self::assertSame(401, $event->getResponse()?->getStatusCode());
	}

	public function testAuthenticatesValidGlobalClientAndSetsContext(): void
	{
		$gen = new ScimTokenGenerator();
		$tok = $gen->generate();
		$client = new ScimClient(0, 'Okta Global', $tok['hash'], $tok['prefix']);
		$ref = new \ReflectionProperty(ScimClient::class, 'id');
		$ref->setValue($client, 42);

		$listener = $this->makeListener($client, pluginActive: true);
		$req = Request::create('/api/scim/v2/Users', 'GET');
		$req->headers->set('Authorization', 'Bearer '.$tok['plain']);
		$event = $this->makeEvent($req);
		$listener->onKernelRequest($event);

		self::assertNull($event->getResponse());
		$ctx = $req->attributes->get(ScimClientContext::REQUEST_ATTRIBUTE);
		self::assertInstanceOf(ScimClientContext::class, $ctx);
		self::assertSame(42, $ctx->clientId);
		self::assertTrue($ctx->isGlobal());
	}

	public function testRejectsWhenPluginDisabled(): void
	{
		$gen = new ScimTokenGenerator();
		$tok = $gen->generate();
		$client = new ScimClient(0, 'Okta Global', $tok['hash'], $tok['prefix']);
		$ref = new \ReflectionProperty(ScimClient::class, 'id');
		$ref->setValue($client, 43);

		$listener = $this->makeListener($client, pluginActive: false);
		$req = Request::create('/api/scim/v2/Users', 'GET');
		$req->headers->set('Authorization', 'Bearer '.$tok['plain']);
		$event = $this->makeEvent($req);
		$listener->onKernelRequest($event);

		self::assertSame(401, $event->getResponse()?->getStatusCode());
	}

	public function testRejectsXAuthTokenHeaderOnScimPath(): void
	{
		$gen = new ScimTokenGenerator();
		$tok = $gen->generate();
		$client = new ScimClient(0, 'Okta Global', $tok['hash'], $tok['prefix']);
		$ref = new \ReflectionProperty(ScimClient::class, 'id');
		$ref->setValue($client, 44);

		$listener = $this->makeListener($client, pluginActive: true);
		$req = Request::create('/api/scim/v2/Users', 'GET');
		$req->headers->set('Authorization', 'Bearer '.$tok['plain']);
		$req->headers->set('X-AUTH-TOKEN', 'v2_stray_token');
		$event = $this->makeEvent($req);
		$listener->onKernelRequest($event);

		self::assertSame(401, $event->getResponse()?->getStatusCode());
	}

	private function makeListener(?ScimClient $client, bool $pluginActive = true): ScimClientAuthListener
	{
		$repo = self::createStub(ScimClientRepository::class);
		$repo->method('findByActiveTokenHash')->willReturn($client);

		$registry = new PluginRegistry([
			'iikiti-sso-scim' => [
				'manifest' => [
					'name' => 'SCIM',
					'slug' => 'iikiti-sso-scim',
					'namespace' => 'iikiti\\Extension\\SsoScim',
					'bundle_class' => 'iikiti\\Extension\\SsoScim\\SsoScimBundle',
					'version' => '1.0.0',
					'iikiti_version' => '^1.0',
					'primary_category' => 'testing.fixture',
					'activation_mode' => $pluginActive ? 'default_on' : 'opt_in',
					'scope' => 'both',
				],
				'path' => '/tmp/scim',
			],
		]);
		$appRepo = self::createStub(ApplicationRepository::class);
		$appRepo->method('findOneBy')->willReturn(new Application());
		$checker = new PluginActivationChecker($registry, self::createStub(SiteRegistry::class), null, $appRepo);

		return new ScimClientAuthListener(
			clients: $repo,
			tokenGenerator: new ScimTokenGenerator(),
			rateLimiter: new ScimRateLimiter(new ArrayAdapter()),
			activationChecker: $checker,
			sites: self::createStub(SiteRepository::class),
			entityManager: self::createStub(EntityManagerInterface::class),
		);
	}

	private function makeEvent(Request $request): RequestEvent
	{
		return new RequestEvent(
			self::createStub(HttpKernelInterface::class),
			$request,
			HttpKernelInterface::MAIN_REQUEST,
		);
	}
}
