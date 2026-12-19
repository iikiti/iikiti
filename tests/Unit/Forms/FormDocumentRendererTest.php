<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Forms;

use iikiti\Extension\Forms\Document\DompdfFormDocumentRenderer;
use iikiti\Extension\Forms\Document\FormDocumentTemplateRenderer;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Entity\FormSubmission;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\Sandbox\SecurityError;

final class FormDocumentRendererTest extends TestCase
{
	private const string VALID_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

	public function testRendersValidPdfWithEmbeddedSignaturePngAndCleansUpChroot(): void
	{
		$loader = new FilesystemLoader();
		$loader->addPath(\dirname(__DIR__, 3).'/plugins/iikiti-forms/templates', 'Forms');
		$twig = new Environment($loader, ['autoescape' => 'html']);

		$templateRenderer = new FormDocumentTemplateRenderer($twig);
		$pdfRenderer = new DompdfFormDocumentRenderer();

		$form = new FormDefinition(1, 'agreement', 'Service Agreement');
		$form->setFieldsSchema([
			['name' => 'full_name', 'label' => 'Full Name', 'type' => 'text'],
			['name' => 'sig', 'label' => 'Applicant Signature', 'type' => 'signature'],
		]);

		$submission = new FormSubmission(1, 10, 'agreement', [
			'full_name' => 'Ada Lovelace',
			'sig' => [
				'mode' => 'drawn',
				'mime' => 'image/png',
				'width' => 1,
				'height' => 1,
				'dataUri' => 'data:image/png;base64,'.self::VALID_PNG_BASE64,
			],
		]);
		$submission->setMetaJson([
			'payment' => [
				'state' => 'captured',
				'amountMinor' => 2500,
				'currencyCode' => 'USD',
				'gatewayCode' => 'stripe',
				'gatewayReference' => 'pi_test_123',
			],
		]);

		$rendered = $templateRenderer->render($form, $submission, 'contract');
		$chrootDir = $rendered['chrootDir'];
		self::assertDirectoryExists($chrootDir);

		try {
			$bytes = $pdfRenderer->renderHtml($rendered['html'], 'A4', 'portrait', $chrootDir);
		} finally {
			FormDocumentTemplateRenderer::cleanupDirectory($chrootDir);
		}

		self::assertStringStartsWith('%PDF-', $bytes);
		self::assertGreaterThan(500, strlen($bytes));
		self::assertDirectoryDoesNotExist($chrootDir);
	}

	public function testTwigSandboxBlocksUnsafeMethodCalls(): void
	{
		$twig = new Environment(new FilesystemLoader(), ['autoescape' => 'html']);
		$templateRenderer = new FormDocumentTemplateRenderer($twig);

		$this->expectException(SecurityError::class);
		$templateRenderer->renderSandboxedCustomTemplate('{{ obj.dangerousMethod() }}', [
			'obj' => new class {
				public function dangerousMethod(): string
				{
					return 'pwned';
				}
			},
		]);
	}

	public function testRejectsOversizedHtml(): void
	{
		$pdfRenderer = new DompdfFormDocumentRenderer();

		$this->expectException(\InvalidArgumentException::class);
		$pdfRenderer->renderHtml('<p>'.str_repeat('x', DompdfFormDocumentRenderer::MAX_HTML_BYTES + 1).'</p>');
	}
}
