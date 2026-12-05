<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\Forms\Entity\FormDefinition;

/**
 * Resolves the winning confirmation for a form submission by evaluating enabled
 * non-default confirmations in priority ASC order, falling back to the default
 * confirmation or standard message. Validates redirect URLs against open-redirect/XSS protocols.
 */
final readonly class FormConfirmationResolver
{
	public const DEFAULT_MESSAGE = 'Thank you for your submission.';

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private FormConditionEvaluator $conditions,
	) {
	}

	/**
	 * @param array<string,mixed> $payloadWithContext
	 *
	 * @return array{mode:'message'|'redirect',message:string,redirectUrl:?string,confirmationId:?int}
	 */
	public function resolve(FormDefinition $form, array $payloadWithContext): array
	{
		$table = $this->tableNames->resolve('form_confirmations');
		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT * FROM %s WHERE form_id = :formId AND site_id = :siteId AND enabled = TRUE ORDER BY is_default ASC, priority ASC, id ASC', $table),
			['formId' => (int) $form->getId(), 'siteId' => $form->getSiteId()],
		);

		$defaultRow = null;
		foreach ($rows as $row) {
			if (filter_var($row['is_default'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
				$defaultRow ??= $row;
				continue;
			}
			$cond = is_string($row['conditions'] ?? null) ? json_decode($row['conditions'], true) : ($row['conditions'] ?? []);
			if ($this->conditions->matches(is_array($cond) ? $cond : [], $payloadWithContext)) {
				return $this->formatConfirmation($row);
			}
		}

		if (null !== $defaultRow) {
			return $this->formatConfirmation($defaultRow);
		}

		$legacy = $form->getConfirmationConfig();
		$mode = 'redirect' === ($legacy['mode'] ?? null) ? 'redirect' : 'message';
		$redirectUrl = 'redirect' === $mode ? $this->sanitizeRedirectUrl(is_string($legacy['redirectUrl'] ?? null) ? $legacy['redirectUrl'] : null) : null;

		return [
			'mode' => null !== $redirectUrl ? 'redirect' : 'message',
			'message' => is_string($legacy['message'] ?? null) && '' !== trim($legacy['message']) ? $legacy['message'] : self::DEFAULT_MESSAGE,
			'redirectUrl' => $redirectUrl,
			'confirmationId' => null,
		];
	}

	public function sanitizeRedirectUrl(?string $url): ?string
	{
		if (null === $url) {
			return null;
		}
		$trimmed = trim($url);
		if ('' === $trimmed || str_starts_with($trimmed, '//') || str_contains($trimmed, '\\') || 1 === preg_match('/[\x00-\x1f\x7f]/', $trimmed)) {
			return null;
		}
		if (str_starts_with($trimmed, '/')) {
			return $trimmed;
		}
		$scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
		if (in_array($scheme, ['https', 'http'], true)) {
			return $trimmed;
		}

		return null;
	}

	/**
	 * @param array<string,mixed> $row
	 *
	 * @return array{mode:'message'|'redirect',message:string,redirectUrl:?string,confirmationId:?int}
	 */
	private function formatConfirmation(array $row): array
	{
		$mode = 'redirect' === ($row['mode'] ?? null) ? 'redirect' : 'message';
		$redirectUrl = 'redirect' === $mode ? $this->sanitizeRedirectUrl(is_string($row['redirect_url'] ?? null) ? $row['redirect_url'] : null) : null;

		return [
			'mode' => null !== $redirectUrl ? 'redirect' : 'message',
			'message' => is_string($row['message'] ?? null) && '' !== trim($row['message']) ? $row['message'] : self::DEFAULT_MESSAGE,
			'redirectUrl' => $redirectUrl,
			'confirmationId' => is_numeric($row['id'] ?? null) ? (int) $row['id'] : null,
		];
	}
}
