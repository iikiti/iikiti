<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Exception;

final class ScimException extends \RuntimeException
{
	/**
	 * @param array<string, string> $headers
	 */
	public function __construct(
		private readonly int $statusCode,
		string $detail,
		private readonly ?string $scimType = null,
		?\Throwable $previous = null,
		private readonly array $headers = [],
	) {
		parent::__construct($detail, $statusCode, $previous);
	}

	public function getStatusCode(): int
	{
		return $this->statusCode;
	}

	public function getScimType(): ?string
	{
		return $this->scimType;
	}

	/**
	 * @return array<string, string>
	 */
	public function getHeaders(): array
	{
		return $this->headers;
	}
}
