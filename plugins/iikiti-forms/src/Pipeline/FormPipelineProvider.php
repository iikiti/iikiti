<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineActionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;

/**
 * Registers advanced form lifecycle triggers (drafts & direct payments) and the
 * `forms.generate_pdf` Visual Pipelines action node.
 */
final readonly class FormPipelineProvider implements
	PipelineTriggerProviderInterface,
	PipelineActionProviderInterface
{
	public function __construct(
		private GenerateFormPdfActionHandler $generatePdfHandler,
	) {
	}

	/**
	 * @return list<PipelineTriggerDescriptor>
	 */
	#[\Override]
	public function getTriggers(): array
	{
		return [
			$this->trigger('forms.draft_saved', 'Form Draft Saved'),
			$this->trigger('forms.draft_resumed', 'Form Draft Resumed'),
			$this->trigger('forms.payment_completed', 'Form Payment Completed'),
			$this->trigger('forms.payment_failed', 'Form Payment Failed'),
		];
	}

	/**
	 * @return list<PipelineActionDescriptor>
	 */
	#[\Override]
	public function getActions(): array
	{
		return [
			new PipelineActionDescriptor(
				key: 'forms.generate_pdf',
				label: 'Generate Form PDF Receipt/Contract',
				kind: PipelineNodeKind::ACTION,
				pluginSlug: 'iikiti-forms',
				group: 'Forms',
				executionModes: [PipelineExecutionMode::ASYNC],
				inputSockets: [
					new PipelineSocketDefinition('submission', 'Form Submission', 'input', 'core.form_submission', required: true),
				],
				outputSockets: [
					new PipelineSocketDefinition('out', 'Generated PDF Metadata', 'output', 'core.record', maxConnections: null),
				],
				configSchema: [
					'type' => 'object',
					'properties' => [
						'template_key' => ['type' => 'string', 'enum' => ['receipt', 'contract'], 'default' => 'receipt'],
						'paper_size' => ['type' => 'string', 'enum' => ['A4', 'letter', 'legal'], 'default' => 'A4'],
						'orientation' => ['type' => 'string', 'enum' => ['portrait', 'landscape'], 'default' => 'portrait'],
						'issue_download_link' => ['type' => 'boolean', 'default' => false],
					],
				],
			),
		];
	}

	#[\Override]
	public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
	{
		if ('forms.generate_pdf' === $actionKey) {
			return $this->generatePdfHandler;
		}

		return null;
	}

	private function trigger(string $key, string $label): PipelineTriggerDescriptor
	{
		return new PipelineTriggerDescriptor(
			key: $key,
			label: $label,
			pluginSlug: 'iikiti-forms',
			group: 'Forms',
			executionModes: [PipelineExecutionMode::ASYNC],
			accessPolicy: PipelineAccessPolicy::PUBLIC,
			outputSockets: [
				new PipelineSocketDefinition('event', 'Event Payload', 'output', 'core.record', maxConnections: null),
			],
		);
	}
}
