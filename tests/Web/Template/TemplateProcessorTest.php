<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Web\Template;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\ApiResource\TemplateResource;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\TemplateRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\State\Processor\TemplateProcessor;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

final class TemplateProcessorTest extends TestCase
{
	private function operation(string $name): \ApiPlatform\Metadata\Operation
	{
		$op = $this->createStub(\ApiPlatform\Metadata\Operation::class);
		$op->method('getName')->willReturn($name);

		return $op;
	}

	private function templateEntity(string $title): Template
	{
		$t = new Template();
		$properties = (new \ReflectionClass(\iikiti\CMS\Entity\DbObject::class))->getProperty('properties');
		$properties->setValue($t, new ArrayCollection());
		$t->setProperty('title', $title);

		return $t;
	}

	private function globalAdminProcessor(TemplateRepository $repo, EntityManagerInterface $em): TemplateProcessor
	{
		$user = new User();
		$properties = (new \ReflectionClass(\iikiti\CMS\Entity\DbObject::class))->getProperty('properties');
		$properties->setValue($user, new ArrayCollection());
		$user->setProperty('roles', [0 => ['ROLE_SUPER_ADMIN']]);

		$security = $this->createStub(Security::class);
		$security->method('getUser')->willReturn($user);

		$roleHierarchy = $this->createStub(RoleHierarchyInterface::class);
		$roleHierarchy->method('getReachableRoleNames')->willReturn(['ROLE_SUPER_ADMIN']);
		$siteAccessPolicy = new SiteAccessPolicy($this->createStub(SiteRepository::class), $roleHierarchy);

		return new TemplateProcessor($repo, $em, $security, siteAccessPolicy: $siteAccessPolicy);
	}

	public function testCreatePersistsAndMapsFields(): void
	{
		$em = $this->createMock(EntityManagerInterface::class);
		$em->expects(self::once())->method('persist')->with(self::isInstanceOf(Template::class));
		$em->expects(self::once())->method('flush');

		$repo = $this->createStub(TemplateRepository::class);
		$processor = $this->globalAdminProcessor($repo, $em);

		$resource = new TemplateResource(
			title: 'Home',
			layout: 'base/default-block-editor-content.twig',
			regions: [['name' => 'main', 'role' => 'main']],
			assignments: [['rule' => 'site']],
		);

		$result = $processor->process($resource, $this->operation('admin_template_create'));

		self::assertSame('Home', $result->title);
		self::assertSame('base/default-block-editor-content.twig', $result->layout);
		self::assertSame([['name' => 'main', 'role' => 'main']], $result->regions);
	}

	public function testUpdateMapsAndFlushes(): void
	{
		$existing = $this->templateEntity('Old title');

		$repo = $this->createStub(TemplateRepository::class);
		$repo->method('find')->willReturn($existing);

		$em = $this->createMock(EntityManagerInterface::class);
		$em->expects(self::once())->method('flush');

		$processor = $this->globalAdminProcessor($repo, $em);

		$resource = new TemplateResource(
			title: 'Default',
			layout: 'base/default-block-editor-content.twig',
		);

		$result = $processor->process($resource, $this->operation('admin_template_update'), ['id' => 26]);

		self::assertSame('Default', $result->title);
		self::assertSame('base/default-block-editor-content.twig', $result->layout);
	}

	public function testUpdateThrowsWhenTemplateNotFound(): void
	{
		$repo = $this->createStub(TemplateRepository::class);
		$repo->method('find')->willReturn(null);
		$em = $this->createStub(EntityManagerInterface::class);
		$processor = new TemplateProcessor($repo, $em);

		$this->expectException(NotFoundHttpException::class);

		$processor->process(
			new TemplateResource(title: 'Ghost'),
			$this->operation('admin_template_update'),
			['id' => 99],
		);
	}
}
