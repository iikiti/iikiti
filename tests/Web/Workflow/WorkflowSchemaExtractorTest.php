<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Web\Workflow;

use iikiti\CMS\Web\Workflow\WorkflowSchemaExtractor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type as Type;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\Forms;

final class WorkflowSchemaExtractorTest extends TestCase
{
	private FormFactoryInterface $factory;

	protected function setUp(): void
	{
		$this->factory = Forms::createFormFactoryBuilder()
			->addType(new StubWorkflowType())
			->getFormFactory();
	}

	public function testExtractProducesFieldSchema(): void
	{
		$form = $this->factory->create(StubWorkflowType::class);
		$fields = (new WorkflowSchemaExtractor())->extract($form);

		$byKey = [];
		foreach ($fields as $f) {
			$byKey[$f['key']] = $f;
		}

		self::assertArrayHasKey('name', $byKey);
		self::assertSame('Name', $byKey['name']['label']);
		self::assertTrue($byKey['name']['required']);
		self::assertSame('text', $byKey['name']['type']);

		self::assertArrayHasKey('role', $byKey);
		self::assertSame('select', $byKey['role']['type']);
		self::assertCount(2, $byKey['role']['options']);

		self::assertArrayHasKey('subscribe', $byKey);
		self::assertSame('toggle', $byKey['subscribe']['type']);
	}

	public function testPopulateSubmitsData(): void
	{
		$form = $this->factory->create(StubWorkflowType::class);
		(new WorkflowSchemaExtractor())->populate($form, ['name' => 'Tester']);

		self::assertSame('Tester', $form->get('name')->getData());
	}
}

/**
 * @extends AbstractType<mixed>
 */
class StubWorkflowType extends AbstractType
{
	#[\Override]
	public function buildForm(FormBuilderInterface $builder, array $options): void
	{
		$builder
			->add('name', Type\TextType::class, ['label' => 'Name', 'required' => true])
			->add('role', Type\ChoiceType::class, [
				'choices' => ['Admin' => 'admin', 'Editor' => 'editor'],
				'multiple' => false,
			])
			->add('subscribe', Type\CheckboxType::class, ['label' => 'Subscribe']);
	}
}
