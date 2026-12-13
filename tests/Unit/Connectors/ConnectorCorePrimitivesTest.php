<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Connectors;

use iikiti\CMS\Connectors\ConnectorConflictResolver;
use iikiti\CMS\Connectors\ConnectorSyncLoopGuard;
use iikiti\CMS\Connectors\ConnectorWebhookUrlValidator;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvents;
use iikiti\CMS\Webhook\PublicHttpUrlValidator;
use PHPUnit\Framework\TestCase;

final class ConnectorCorePrimitivesTest extends TestCase
{
	public function testLoopGuardHashesDeterministicallyAndResetsState(): void
	{
		$guard = new ConnectorSyncLoopGuard();
		$h1 = $guard->computeHash(['b' => 2, 'a' => ['y' => 1, 'x' => 0]]);
		$h2 = $guard->computeHash(['a' => ['x' => 0, 'y' => 1], 'b' => 2]);

		self::assertSame($h1, $h2);
		self::assertTrue($guard->isUnchanged($h1, $h2));
		self::assertFalse($guard->isUnchanged(null, $h1));

		$guard->suppressOutbound(1, 'hubspot', 'contact', '42');
		self::assertTrue($guard->isOutboundSuppressed(1, 'hubspot', 'contact', '42'));
		$guard->reset();
		self::assertFalse($guard->isOutboundSuppressed(1, 'hubspot', 'contact', '42'));
	}

	public function testConflictResolverPolicies(): void
	{
		$resolver = new ConnectorConflictResolver();
		$t1 = new \DateTimeImmutable('2026-12-13T10:00:00Z');
		$t2 = new \DateTimeImmutable('2026-12-13T11:00:00Z');

		self::assertFalse($resolver->shouldApplyRemoteUpdate(ConnectorConflictResolver::POLICY_IIKITI_WINS, $t1, $t2));
		self::assertTrue($resolver->shouldApplyRemoteUpdate(ConnectorConflictResolver::POLICY_REMOTE_WINS, $t2, $t1));
		self::assertTrue($resolver->shouldApplyRemoteUpdate(ConnectorConflictResolver::POLICY_NEWEST_WINS, $t1, $t2));
		self::assertFalse($resolver->shouldApplyRemoteUpdate(ConnectorConflictResolver::POLICY_NEWEST_WINS, $t2, $t1));
		self::assertTrue($resolver->shouldApplyRemoteUpdate(ConnectorConflictResolver::POLICY_NEWEST_WINS, null, $t1));
	}

	public function testWebhookUrlValidatorEnforcesHostAllowlistAndHttps(): void
	{
		$validator = new ConnectorWebhookUrlValidator(new PublicHttpUrlValidator(static fn (string $host): array => ['93.184.216.34']));

		self::assertSame(
			'https://hooks.slack.com/services/T000/B000/XXXX',
			$validator->assertValidForHosts('https://hooks.slack.com/services/T000/B000/XXXX', ['hooks.slack.com']),
		);
		self::assertSame(
			'https://contoso.webhook.office.com/webhookb2/abc',
			$validator->assertValidForHosts('https://contoso.webhook.office.com/webhookb2/abc', ['*.webhook.office.com']),
		);

		$this->expectException(\InvalidArgumentException::class);
		$validator->assertValidForHosts('https://evil.example.com/hook', ['hooks.slack.com']);
	}

	public function testEditorialApprovalEventsAreDefined(): void
	{
		self::assertSame('iikiti.content.submitted_for_review', ContentPublishingEvents::SUBMITTED_FOR_REVIEW);
		self::assertSame('iikiti.content.approved', ContentPublishingEvents::APPROVED);
		self::assertSame('iikiti.content.changes_requested', ContentPublishingEvents::CHANGES_REQUESTED);
	}
}
