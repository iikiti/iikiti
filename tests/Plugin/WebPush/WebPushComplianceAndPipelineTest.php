<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\WebPush;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\ServiceWorker\CoreServiceWorkerCspDirectiveContributor;
use iikiti\Extension\WebPush\Audit\WebPushAuditActionProvider;
use iikiti\Extension\WebPush\Consent\WebPushConsentDeclarationProvider;
use iikiti\Extension\WebPush\Pipeline\SendWebPushNotificationActionHandler;
use iikiti\Extension\WebPush\Pipeline\WebPushPipelineActionProvider;
use iikiti\Extension\WebPush\Pipeline\WebPushPipelineContextLinkProvider;
use iikiti\Extension\WebPush\Pipeline\WebPushPipelineTriggerProvider;
use iikiti\Extension\WebPush\Security\WebPushCspDirectiveContributor;
use PHPUnit\Framework\TestCase;

final class WebPushComplianceAndPipelineTest extends TestCase
{
	public function testConsentDeclarationCoversMarketingFunctionalAndStorage(): void
	{
		$provider = new WebPushConsentDeclarationProvider();
		$declaration = $provider->getConsentDeclarations();

		self::assertSame('iikiti-web-push', $provider->getPluginSlug());
		self::assertCount(2, $declaration->services);
		self::assertCount(1, $declaration->storageKeys);
		self::assertSame(ConsentCategory::MARKETING, $declaration->services[0]->category);
		self::assertSame(ConsentCategory::FUNCTIONAL, $declaration->services[1]->category);
		self::assertSame('iikiti_web_push_prompt_state', $declaration->storageKeys[0]->keyPattern);
	}

	public function testAuditActionsMatchNamingConstraint(): void
	{
		$provider = new WebPushAuditActionProvider();
		$actions = $provider->getAuditActions();

		self::assertNotEmpty($actions);
		foreach ($actions as $action) {
			self::assertMatchesRegularExpression('/^[a-z][a-z0-9_]{1,31}$/D', $action);
		}
	}

	public function testCspContributorAddsWorkerSrcSelf(): void
	{
		$coreContributor = new CoreServiceWorkerCspDirectiveContributor();
		self::assertSame(['worker-src' => ["'self'"]], $coreContributor->getDirectives('prod'));

		$webPushContributor = new WebPushCspDirectiveContributor();
		self::assertSame([], $webPushContributor->getDirectives('prod'));
	}

	public function testPipelineTriggersExcludeSecretsAndEndpoints(): void
	{
		$provider = new WebPushPipelineTriggerProvider();
		$triggers = $provider->getTriggers();

		self::assertCount(2, $triggers);
		foreach ($triggers as $trigger) {
			$socketNames = array_map(static fn ($s): string => $s->name, $trigger->outputSockets);
			self::assertNotContains('endpoint', $socketNames);
			self::assertNotContains('p256dh', $socketNames);
			self::assertNotContains('auth', $socketNames);
			self::assertNotContains('consent_proof_token', $socketNames);
		}
	}

	public function testPipelineActionDescriptorAndContextLinks(): void
	{
		$links = new WebPushPipelineContextLinkProvider();
		self::assertTrue($links->supports('web_push_hub'));
		self::assertTrue($links->supports('web_push_topic'));
		self::assertFalse($links->supports('other'));
		self::assertSame('#/pipelines?group=Web%20Push', $links->resolveLink(1, 'web_push_hub', '')['path'] ?? null);

		$handler = new \ReflectionClass(SendWebPushNotificationActionHandler::class)->newInstanceWithoutConstructor();
		self::assertNotNull(SendWebPushNotificationActionHandler::sanitizeCampaignUrl('/news/latest'));
		self::assertNotNull(SendWebPushNotificationActionHandler::sanitizeCampaignUrl('https://example.com/news'));
		self::assertNull(SendWebPushNotificationActionHandler::sanitizeCampaignUrl('javascript:alert(1)'));

		// Action metadata is tested directly via reflection/provider without invoking DB.
		$ref = new \ReflectionClass(WebPushPipelineActionProvider::class);
		$provider = $ref->newInstanceWithoutConstructor();
		$prop = $ref->getProperty('sendHandler');
		$prop->setValue($provider, $handler);
		$actions = $provider->getActions();

		self::assertCount(1, $actions);
		self::assertSame('web_push.send_notification', $actions[0]->key);
		self::assertTrue($actions[0]->isOutboundChannel);
		self::assertSame(OutboundChannelDescriptor::TYPE_INTEGRATION, $actions[0]->outboundChannelType);
		self::assertSame([PipelineExecutionMode::ASYNC], $actions[0]->executionModes);
	}
}
