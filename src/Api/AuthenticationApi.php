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
		// Return a generic message so bad passwords, unknown users, and deactivated
		// accounts cannot be distinguished via raw exception strings.
		$auth = new Authentication();
		$error = $this->getLastAuthenticationError();
		$auth->error = null !== $error ? 'Invalid credentials or account unavailable.' : null;
		$auth->username = $this->getLastUsername();

		return $auth;
	}
}
