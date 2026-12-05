<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaWebauthn\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Form type for submitting a WebAuthn assertion JSON payload during MFA.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class WebauthnVerificationFormType extends AbstractType
{
	public function __construct(
		private readonly ?CsrfTokenManagerInterface $csrfTokens = null,
	) {
	}

	public function buildForm(FormBuilderInterface $builder, array $options): void
	{
		$attr = [
			'data-webauthn-assertion-input' => '1',
		];
		if (null !== $this->csrfTokens) {
			$attr['data-webauthn-mfa-csrf-token'] = $this->csrfTokens->getToken('webauthn_mfa')->getValue();
		}

		$builder->add('assertion', HiddenType::class, [
			'constraints' => [
				new NotBlank(message: 'Please complete the passkey or security key prompt.'),
			],
			'attr' => $attr,
		]);
	}

	public function buildView(FormView $view, FormInterface $form, array $options): void
	{
		$view->vars['script_url'] = '/plugin-assets/iikiti-mfa-webauthn/dist/webauthn-client.js';
	}
}
