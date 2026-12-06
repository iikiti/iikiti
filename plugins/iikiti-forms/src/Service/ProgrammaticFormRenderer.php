<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Service;

use iikiti\CMS\Forms\Programmatic\FormSpec;
use Twig\Attribute\AsTwigFunction;
use Twig\Environment;

/**
 * Renders a programmatic FormSpec into an accessible HTML <form> wired to the
 * iikiti-forms bootstrap/honeypot/CAPTCHA client runtime.
 */
final readonly class ProgrammaticFormRenderer
{
	public function __construct(
		private Environment $twig,
		private FormInstanceCounter $instanceCounter,
	) {
	}

	/**
	 * @param array<string, mixed> $options
	 */
	#[AsTwigFunction('iikiti_programmatic_form', isSafe: ['html'])]
	public function render(FormSpec $spec, array $options = []): string
	{
		$honeypotEnabled = false !== ($spec->spamConfig['honeypotEnabled'] ?? true);
		$honeypotField = is_string($spec->spamConfig['honeypotField'] ?? null) && '' !== $spec->spamConfig['honeypotField'] ?
			$spec->spamConfig['honeypotField'] :
			'_hp_website';

		return $this->twig->render('@Forms/programmatic_form.twig', [
			'spec' => $spec,
			'instance_id' => $this->instanceCounter->nextInstanceId($spec->slug),
			'honeypot_enabled' => $honeypotEnabled,
			'honeypot_field' => $honeypotField,
			'managed' => is_string($options['managed'] ?? null) ? $options['managed'] : 'forms',
			'submit_label' => is_string($options['submitLabel'] ?? null) ? $options['submitLabel'] : 'Submit',
			'csrf_token' => is_string($options['csrfToken'] ?? null) ? $options['csrfToken'] : null,
			'redirect_to' => is_string($options['redirectTo'] ?? null) ? $options['redirectTo'] : null,
			'extra_class' => is_string($options['class'] ?? null) ? $options['class'] : '',
		]);
	}
}
