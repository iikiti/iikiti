<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Webhook;

use iikiti\CMS\Webhook\WebhookEventDescriptor;
use iikiti\CMS\Webhook\WebhookEventProviderInterface;
use iikiti\Extension\Webhooks\Service\CoreWebhookEventProvider;
use iikiti\Extension\Webhooks\Service\WebhookEventCatalog;
use PHPUnit\Framework\TestCase;

final class WebhookEventCatalogTest extends TestCase
{
	public function testAggregatesCoreAndPluginEventsAndMatchesWildcards(): void
	{
		$pluginProvider = new class implements WebhookEventProviderInterface {
			public function getWebhookEvents(): array
			{
				return [
					new WebhookEventDescriptor('forms.submitted', 'forms', 'Form Submitted', 'Triggered on form submit.'),
				];
			}
		};

		$catalog = new WebhookEventCatalog([new CoreWebhookEventProvider(), $pluginProvider]);
		$grouped = $catalog->groupedByCategory();

		self::assertArrayHasKey('content', $grouped);
		self::assertArrayHasKey('forms', $grouped);

		self::assertTrue($catalog->matches(['*'], 'content.published'));
		self::assertFalse($catalog->matches(['*'], 'firewall.security_event'));
		self::assertTrue($catalog->matches(['firewall.security_event'], 'firewall.security_event'));
		self::assertTrue($catalog->matches(['firewall.*'], 'firewall.security_event'));
		self::assertTrue($catalog->matches(['content.*'], 'content.published'));
		self::assertFalse($catalog->matches(['content.*'], 'digital_asset.created'));
		self::assertTrue($catalog->matches(['forms.submitted'], 'forms.submitted'));
		self::assertFalse($catalog->matches(['forms.submitted'], 'forms.deleted'));
	}
}
