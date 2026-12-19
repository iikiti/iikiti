<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Forms;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Storage\AssetStorageInterface;
use iikiti\Extension\Forms\Document\FormDocumentRendererInterface;
use iikiti\Extension\Forms\Document\FormDocumentService;
use iikiti\Extension\Forms\Document\FormDocumentTemplateRenderer;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Entity\FormSubmission;
use iikiti\Extension\Forms\Pipeline\GenerateFormPdfActionHandler;
use iikiti\Extension\Forms\Repository\FormDefinitionRepository;
use iikiti\Extension\Forms\Repository\FormSubmissionDocumentRepository;
use iikiti\Extension\Forms\Repository\FormSubmissionRepository;
use iikiti\Extension\Forms\Service\FormSubmissionTokenService;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class GenerateFormPdfActionHandlerTest extends TestCase
{
	public function testGeneratesPdfMetadataWithoutLeakingRawTokenOrBytes(): void
	{
		$form = new FormDefinition(1, 'intake', 'Intake Form');
		$sub = new FormSubmission(1, 5, 'intake', ['name' => 'Grace']);
		$ref = new \ReflectionProperty(FormSubmission::class, 'id');
		$ref->setValue($sub, 42);
		$formRef = new \ReflectionProperty(FormDefinition::class, 'id');
		$formRef->setValue($form, 5);

		$subRepo = $this->createStub(FormSubmissionRepository::class);
		$subRepo->method('findOneBy')->willReturn($sub);

		$formRepo = $this->createStub(FormDefinitionRepository::class);
		$formRepo->method('findOneBy')->willReturn($form);

		$pdfRenderer = $this->createStub(FormDocumentRendererInterface::class);
		$pdfRenderer->method('getMimeType')->willReturn('application/pdf');
		$pdfRenderer->method('renderHtml')->willReturn('%PDF-1.4 fake');

		$storage = $this->createMock(AssetStorageInterface::class);
		$storage->expects(self::once())->method('writeStream');

		$loader = new FilesystemLoader();
		$loader->addPath(\dirname(__DIR__, 3).'/plugins/iikiti-forms/templates', 'Forms');
		$twig = new Environment($loader, ['autoescape' => 'html']);

		$em = $this->createMock(EntityManagerInterface::class);
		$em->expects(self::once())->method('persist');
		$em->expects(self::once())->method('flush');

		$docRepo = $this->createStub(\Doctrine\ORM\EntityRepository::class);
		$docRepo->method('findOneBy')->willReturn(null);
		$docRepoReflection = new \ReflectionClass(FormSubmissionDocumentRepository::class);
		$docRepoInstance = $docRepoReflection->newInstanceWithoutConstructor();
		$registry = $this->createStub(\Doctrine\Persistence\ManagerRegistry::class);
		$metadata = $this->createStub(\Doctrine\ORM\Mapping\ClassMetadata::class);
		$metadata->name = \iikiti\Extension\Forms\Entity\FormSubmissionDocument::class;
		$emForRepo = $this->createStub(EntityManagerInterface::class);
		$emForRepo->method('getClassMetadata')->willReturn($metadata);
		$persister = $this->createStub(\Doctrine\ORM\Persisters\Entity\EntityPersister::class);
		$persister->method('load')->willReturn(null);
		$uow = $this->createStub(\Doctrine\ORM\UnitOfWork::class);
		$uow->method('getEntityPersister')->willReturn($persister);
		$emForRepo->method('getUnitOfWork')->willReturn($uow);
		$registry->method('getManagerForClass')->willReturn($emForRepo);
		$docRepoInstance->__construct($registry);

		$secrets = new \ReflectionClass(\iikiti\CMS\Secrets\SecretsApi::class)->newInstanceWithoutConstructor();
		$tokens = new FormSubmissionTokenService($secrets, $em, $this->createStub(\Psr\Cache\CacheItemPoolInterface::class));
		$docService = new FormDocumentService(
			$em,
			$docRepoInstance,
			new FormDocumentTemplateRenderer($twig),
			$pdfRenderer,
			$storage,
			$tokens,
			$this->createStub(AuditRecorder::class),
		);

		$handler = new GenerateFormPdfActionHandler($subRepo, $formRepo, $docService);
		$ctx = new PipelineNodeContext(
			siteId: 1,
			nodeId: 'n1',
			nodeKey: 'forms.generate_pdf',
			executionMode: PipelineExecutionMode::ASYNC,
			inputs: ['submission' => ['submission_id' => 42]],
			config: ['template_key' => 'receipt', 'issue_download_link' => false],
		);

		$res = $handler->execute($ctx);
		self::assertSame(PipelineNodeResult::STATUS_CONTINUE, $res->status);
		self::assertIsArray($res->outputs['out']);
		self::assertArrayHasKey('document_uuid', $res->outputs['out']);
		self::assertArrayHasKey('sha256', $res->outputs['out']);
		self::assertArrayNotHasKey('downloadToken', $res->outputs['out']);
		self::assertArrayNotHasKey('bytes', $res->outputs['out']);
	}
}
