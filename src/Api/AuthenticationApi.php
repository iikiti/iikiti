<?php

declare(strict_types=1);

namespace iikiti\CMS\Api;

use iikiti\CMS\ApiResource\Authentication;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

class AuthenticationApi
{
	public function __construct(private readonly AuthenticationUtils $authenticationUtils)
	{
	}

	public function getLastAuthenticationError(): ?\Exception
	{
		return $this->authenticationUtils->getLastAuthenticationError();
	}

	public function getLastUsername(): string
	{
		return $this->authenticationUtils->getLastUsername();
	}

	/**
	 * Gets authentication information from the API.
	 */
	public function getAuthenticationInfo(): Authentication
	{
		// TODO: Implement through API
		$auth = new Authentication();
		$auth->error = $this->getLastAuthenticationError()?->getMessage();
		$auth->username = $this->getLastUsername();

		return $auth;
	}
}
