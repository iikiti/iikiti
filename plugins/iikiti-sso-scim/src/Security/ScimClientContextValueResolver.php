<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Security;

use iikiti\Extension\SsoScim\Dto\ScimClientContext;
use iikiti\Extension\SsoScim\Exception\ScimException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

final readonly class ScimClientContextValueResolver implements ValueResolverInterface
{
	/**
	 * @return iterable<ScimClientContext>
	 */
	public function resolve(Request $request, ArgumentMetadata $argument): iterable
	{
		if (ScimClientContext::class !== $argument->getType()) {
			return [];
		}

		$context = $request->attributes->get(ScimClientContext::REQUEST_ATTRIBUTE);
		if (!$context instanceof ScimClientContext) {
			throw new ScimException(Response::HTTP_UNAUTHORIZED, 'SCIM client authentication required.');
		}

		return [$context];
	}
}
