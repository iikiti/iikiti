<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Socket;

use iikiti\CMS\Pipeline\Contract\PipelineSocketTypeProviderInterface;

final class CoreSocketTypeProvider implements PipelineSocketTypeProviderInterface
{
	/**
	 * @return list<PipelineSocketTypeDescriptor>
	 */
	public function getSocketTypes(): array
	{
		return [
			new PipelineSocketTypeDescriptor('core.flow', 'Flow', 'zinc'),
			new PipelineSocketTypeDescriptor('core.any', 'Any', 'neutral'),
			new PipelineSocketTypeDescriptor('core.string', 'String', 'emerald', ['core.number', 'core.boolean', 'core.email', 'core.url', 'core.datetime']),
			new PipelineSocketTypeDescriptor('core.number', 'Number', 'sky'),
			new PipelineSocketTypeDescriptor('core.boolean', 'Boolean', 'amber'),
			new PipelineSocketTypeDescriptor('core.datetime', 'Date / Time', 'cyan'),
			new PipelineSocketTypeDescriptor('core.email', 'Email Address', 'teal', ['core.user']),
			new PipelineSocketTypeDescriptor('core.url', 'URL', 'indigo'),
			new PipelineSocketTypeDescriptor('core.json', 'JSON', 'violet', ['core.record', 'core.list']),
			new PipelineSocketTypeDescriptor('core.record', 'Record (Object)', 'purple', ['core.json']),
			new PipelineSocketTypeDescriptor('core.list', 'List (Array)', 'fuchsia'),
			new PipelineSocketTypeDescriptor('core.dom_event', 'DOM Event', 'lime'),
			new PipelineSocketTypeDescriptor('core.error', 'Error', 'rose'),
			new PipelineSocketTypeDescriptor('core.user', 'User', 'blue'),
			new PipelineSocketTypeDescriptor('core.site', 'Site', 'slate'),
			new PipelineSocketTypeDescriptor('core.content_object', 'Content Object', 'orange'),
			new PipelineSocketTypeDescriptor('core.auth_session', 'Auth Session', 'red'),
			new PipelineSocketTypeDescriptor('core.mfa_proof', 'MFA Proof', 'red'),
			new PipelineSocketTypeDescriptor('core.form_submission', 'Form Submission', 'green'),
			new PipelineSocketTypeDescriptor('core.form_step_state', 'Form Step State', 'green'),
			new PipelineSocketTypeDescriptor('core.email_message', 'Email Message', 'teal'),
			new PipelineSocketTypeDescriptor('core.http_response', 'HTTP Response', 'indigo'),
			new PipelineSocketTypeDescriptor('core.digital_asset', 'Digital Asset', 'yellow'),
		];
	}
}
