<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\DamEnrichment;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Service\DigitalAssetAccessPolicy;
use iikiti\CMS\Workflow\Policy\WorkflowPolicyContext;
use iikiti\Extension\DamEnrichment\Workflow\DamEnrichmentReviewPolicy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Workflow\Transition;

final class DamEnrichmentReviewPolicyTest extends TestCase
{
	public function testStartRequiresSystemNullActorAndTransitionsRequireAssetManager(): void
	{
		$sites = $this->createStub(SiteRepository::class);
		$accessPolicy = new DigitalAssetAccessPolicy($sites, new RoleHierarchy([
			'ROLE_SUPER_ADMIN' => ['ROLE_ADMIN'],
		]));

		$admin = new User();
		$admin->setProperty('roles', [0 => ['ROLE_SUPER_ADMIN']]);

		$nonAdmin = new User();

		$site = new Site();
		$asset = new UploadedDigitalAsset('Doc', 'application/pdf', 'tok');
		$asset->setAccessSites([$site]);

		$policy = new DamEnrichmentReviewPolicy($accessPolicy);

		// System start (actor === null, transition === null) allowed
		self::assertTrue($policy->isAllowed(new WorkflowPolicyContext(subject: $asset, actor: null, transition: null)));
		// Manual user start (actor !== null, transition === null) denied
		self::assertFalse($policy->isAllowed(new WorkflowPolicyContext(subject: $asset, actor: $admin, transition: null)));

		// Transition with authorized user allowed; unauthorized denied
		$transition = new Transition('approve', 'pending_review', 'approved');
		self::assertTrue($policy->isAllowed(new WorkflowPolicyContext(subject: $asset, actor: $admin, transition: $transition)));
		self::assertFalse($policy->isAllowed(new WorkflowPolicyContext(subject: $asset, actor: $nonAdmin, transition: $transition)));
	}
}
