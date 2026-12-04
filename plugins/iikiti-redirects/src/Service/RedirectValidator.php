<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\Redirects\Entity\RedirectRule;
use iikiti\Extension\Redirects\Repository\RedirectRuleRepository;

/**
 * Validates redirect rule inputs, enforces ReDoS and open-redirect protections,
 * detects exact-rule redirect loops, and checks whether a rule shadows a live page.
 */
final readonly class RedirectValidator
{
	public const MAX_TARGET_LENGTH = 2048;
	public const MAX_REGEX_LENGTH = 255;
	public const MAX_REGEX_RULES_PER_SITE = 100;
	public const MAX_CYCLE_HOPS = 10;

	public function __construct(
		private RedirectPathNormalizer $normalizer,
		private RedirectRuleRepository $rules,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private ?RedirectControllerTargetRegistry $controllerTargets = null,
	) {
	}

	/**
	 * Validates and normalizes a redirect rule payload.
	 *
	 * @param array<string, mixed> $input
	 *
	 * @return array{
	 *     actionType: string,
	 *     matchType: string,
	 *     sourcePattern: string,
	 *     targetUrl: ?string,
	 *     targetRoute: ?string,
	 *     controllerParams: array<string, string|int|bool>|null,
	 *     statusCode: int,
	 *     preserveQueryString: bool,
	 *     enabled: bool,
	 *     priority: int,
	 *     notes: ?string
	 * }
	 *
	 * @throws \InvalidArgumentException
	 */
	public function validateRuleInput(
		int $siteId,
		array $input,
		bool $allowExternalTargets = true,
		?int $excludeRuleId = null,
	): array {
		$actionType = is_string($input['actionType'] ?? null) ? strtolower(trim($input['actionType'])) : RedirectRule::ACTION_REDIRECT;
		if (!in_array($actionType, RedirectRule::VALID_ACTION_TYPES, true)) {
			throw new \InvalidArgumentException(sprintf('Invalid actionType "%s". Allowed: redirect, controller.', $actionType));
		}

		$matchType = is_string($input['matchType'] ?? null) ? strtolower(trim($input['matchType'])) : RedirectRule::MATCH_EXACT;
		if (!in_array($matchType, RedirectRule::VALID_MATCH_TYPES, true)) {
			throw new \InvalidArgumentException(sprintf('Invalid matchType "%s". Allowed: exact, prefix, regex.', $matchType));
		}

		$rawSource = is_string($input['sourcePattern'] ?? null) ? $input['sourcePattern'] : '';
		$sourcePattern = RedirectRule::MATCH_REGEX === $matchType ?
			$this->validateRegexPattern($rawSource) :
			$this->normalizer->normalizeSourcePattern($rawSource);

		$enabled = array_key_exists('enabled', $input) ? (bool) $input['enabled'] : true;
		if ($enabled && RedirectRule::MATCH_REGEX === $matchType) {
			$existingRegex = $this->rules->countEnabledRegexForSite($siteId, $excludeRuleId);
			if ($existingRegex >= self::MAX_REGEX_RULES_PER_SITE) {
				throw new \InvalidArgumentException(sprintf('A site cannot exceed %d enabled regex redirect rules.', self::MAX_REGEX_RULES_PER_SITE));
			}
		}

		$targetUrl = null;
		$targetRoute = null;
		$controllerParams = null;

		if (RedirectRule::ACTION_CONTROLLER === $actionType) {
			$statusCode = 200;
			$rawRoute = is_string($input['targetRoute'] ?? null) ? trim($input['targetRoute']) : '';
			if ('' === $rawRoute) {
				throw new \InvalidArgumentException('Controller rules require a non-empty targetRoute.');
			}
			$descriptor = $this->controllerTargets?->get($rawRoute);
			if (null === $descriptor) {
				throw new \InvalidArgumentException(sprintf('Route "%s" is not an eligible controller target.', $rawRoute));
			}
			$targetRoute = $descriptor->routeName;
			$controllerParams = $this->validateControllerParams(
				$descriptor,
				$input['controllerParams'] ?? null,
				RedirectRule::MATCH_REGEX === $matchType,
			);
		} else {
			$statusCode = is_numeric($input['statusCode'] ?? null) ? (int) $input['statusCode'] : 301;
			if (!in_array($statusCode, RedirectRule::VALID_STATUS_CODES, true)) {
				throw new \InvalidArgumentException(sprintf('Invalid statusCode %d. Allowed: 301, 302, 410.', $statusCode));
			}

			$rawTarget = $input['targetUrl'] ?? null;
			if (410 === $statusCode) {
				if (is_string($rawTarget) && '' !== trim($rawTarget)) {
					throw new \InvalidArgumentException('Status 410 (Gone) rules must not specify a targetUrl.');
				}
			} else {
				if (!is_string($rawTarget) || '' === trim($rawTarget)) {
					throw new \InvalidArgumentException(sprintf('Status %d rules require a non-empty targetUrl.', $statusCode));
				}
				$targetUrl = $this->validateTargetUrl($rawTarget, $allowExternalTargets);
			}

			if (RedirectRule::MATCH_EXACT === $matchType && null !== $targetUrl && str_starts_with($targetUrl, '/')) {
				$targetPathOnly = $this->extractNormalizedRelativePath($targetUrl);
				if ($targetPathOnly === $sourcePattern) {
					throw new \InvalidArgumentException('Redirect source and target cannot point to the same path.');
				}
				if ($enabled) {
					$this->assertNoExactCycle($siteId, $sourcePattern, $targetPathOnly, $excludeRuleId);
				}
			}
		}

		$priority = is_numeric($input['priority'] ?? null) ? (int) $input['priority'] : 100;
		if ($priority < 0 || $priority > 10000) {
			throw new \InvalidArgumentException('Priority must be between 0 and 10000.');
		}

		$notes = null;
		if (is_string($input['notes'] ?? null)) {
			$trimmedNotes = trim($input['notes']);
			if ('' !== $trimmedNotes) {
				if (strlen($trimmedNotes) > 500 || 1 === preg_match('/[\x00-\x1F\x7F]/', $trimmedNotes)) {
					throw new \InvalidArgumentException('Notes cannot exceed 500 characters or contain control characters.');
				}
				$notes = $trimmedNotes;
			}
		}

		return [
			'actionType' => $actionType,
			'matchType' => $matchType,
			'sourcePattern' => $sourcePattern,
			'targetUrl' => $targetUrl,
			'targetRoute' => $targetRoute,
			'controllerParams' => $controllerParams,
			'statusCode' => $statusCode,
			'preserveQueryString' => array_key_exists('preserveQueryString', $input) ? (bool) $input['preserveQueryString'] : true,
			'enabled' => $enabled,
			'priority' => $priority,
			'notes' => $notes,
		];
	}

	/**
	 * @return array<string, string|int|bool>|null
	 */
	public function validateControllerParams(
		\iikiti\Extension\Redirects\Dto\ControllerTargetDescriptor $descriptor,
		mixed $rawParams,
		bool $allowRegexPlaceholders = false,
	): ?array {
		$allowed = [];
		$required = [];
		foreach ($descriptor->parameters as $param) {
			$allowed[$param['name']] = true;
			if ($param['required']) {
				$required[$param['name']] = true;
			}
		}

		$clean = [];
		if (null !== $rawParams) {
			if (!is_array($rawParams)) {
				throw new \InvalidArgumentException('controllerParams must be a key-value map.');
			}
			if (count($rawParams) > 20) {
				throw new \InvalidArgumentException('controllerParams cannot exceed 20 entries.');
			}
			foreach ($rawParams as $key => $value) {
				$name = (string) $key;
				if ('' === $name || str_starts_with($name, '_')) {
					throw new \InvalidArgumentException(sprintf('Controller parameter "%s" is not permitted.', $name));
				}
				if (!isset($allowed[$name])) {
					throw new \InvalidArgumentException(sprintf('Unknown controller parameter "%s" for route "%s".', $name, $descriptor->routeName));
				}
				if (null === $value || '' === $value) {
					continue;
				}
				if (!is_string($value) && !is_int($value) && !is_bool($value)) {
					throw new \InvalidArgumentException(sprintf('Controller parameter "%s" must be a scalar value.', $name));
				}
				$stringVal = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
				if (strlen($stringVal) > 512 || 1 === preg_match('/[\x00-\x1F\x7F]/', $stringVal)) {
					throw new \InvalidArgumentException(sprintf('Controller parameter "%s" contains invalid characters or exceeds 512 characters.', $name));
				}
				$hasPlaceholder = $allowRegexPlaceholders && 1 === preg_match('/\$\d/', $stringVal);
				if (!$hasPlaceholder && isset($descriptor->requirements[$name])) {
					$req = $descriptor->requirements[$name];
					if (1 !== @preg_match(self::anchorRequirementRegex($req), $stringVal)) {
						throw new \InvalidArgumentException(sprintf('Controller parameter "%s" does not satisfy route requirement "%s".', $name, $req));
					}
				}
				$clean[$name] = $value;
			}
		}

		foreach (array_keys($required) as $reqName) {
			if (!array_key_exists($reqName, $clean)) {
				throw new \InvalidArgumentException(sprintf('Missing required controller parameter "%s" for route "%s".', $reqName, $descriptor->routeName));
			}
		}

		return [] === $clean ? null : $clean;
	}

	public static function anchorRequirementRegex(string $requirement): string
	{
		$escaped = str_replace('#', '\\#', $requirement);

		return '#\A(?:'.$escaped.')\z#u';
	}

	/**
	 * Validates a target URL (relative path including `/`, or `http(s)://` URL).
	 * Preserves case and does NOT run ReservedRoutePrefixRegistry on targets.
	 *
	 * @throws \InvalidArgumentException
	 */
	public function validateTargetUrl(string $rawTarget, bool $allowExternalTargets = true): string
	{
		$target = trim($rawTarget);
		if ('' === $target || strlen($target) > self::MAX_TARGET_LENGTH) {
			throw new \InvalidArgumentException(sprintf('Target URL must be 1–%d characters.', self::MAX_TARGET_LENGTH));
		}
		if (1 === preg_match('/[\x00-\x1F\x7F]/', $target)) {
			throw new \InvalidArgumentException('Target URL cannot contain control characters or line breaks.');
		}

		if (str_starts_with($target, '/')) {
			if (str_starts_with($target, '//') || str_starts_with($target, '/\\')) {
				throw new \InvalidArgumentException('Protocol-relative or backslash-prefixed target URLs are not allowed.');
			}

			return $target;
		}

		$parsed = parse_url($target);
		$scheme = is_array($parsed) && is_string($parsed['scheme'] ?? null) ? strtolower($parsed['scheme']) : '';
		$host = is_array($parsed) && is_string($parsed['host'] ?? null) ? $parsed['host'] : '';
		if (!in_array($scheme, ['http', 'https'], true) || '' === $host) {
			throw new \InvalidArgumentException('Target URL must be a relative path starting with "/" or a valid http(s):// URL.');
		}
		if (!$allowExternalTargets) {
			throw new \InvalidArgumentException('External target URLs are disabled for this site.');
		}

		return $target;
	}

	/**
	 * Post-substitution runtime check for regex-expanded redirect locations.
	 */
	public function isSafeRuntimeLocation(string $location, bool $allowExternalTargets = true): bool
	{
		try {
			$this->validateTargetUrl($location, $allowExternalTargets);

			return true;
		} catch (\InvalidArgumentException) {
			return false;
		}
	}

	/**
	 * Validates a regex pattern for syntax and ReDoS safety.
	 *
	 * @throws \InvalidArgumentException
	 */
	public function validateRegexPattern(string $rawPattern): string
	{
		$pattern = trim($rawPattern);
		if ('' === $pattern || strlen($pattern) > self::MAX_REGEX_LENGTH) {
			throw new \InvalidArgumentException(sprintf('Regex pattern must be 1–%d characters.', self::MAX_REGEX_LENGTH));
		}
		if (1 === preg_match('/[\x00-\x1F\x7F]/', $pattern)) {
			throw new \InvalidArgumentException('Regex pattern cannot contain control characters.');
		}
		// Disallow backreferences (\1..\9, \k..., \g..., (?P=...)) and recursion/subroutines ((?R), (?0), (?&...), (?P>...)).
		if (1 === preg_match('/(?<!\\\\)(?:\\\\\\\\)*\\\\(?:[1-9]|k[<{\']|g(?:\{|-?\d))/', $pattern)) {
			throw new \InvalidArgumentException('Regex backreferences are not permitted.');
		}
		if (1 === preg_match('/\(\?(?:R|0|&|P[=>]|[+-]?\d+\))/', $pattern)) {
			throw new \InvalidArgumentException('Recursive regex patterns are not permitted.');
		}
		// Reject common catastrophic nested quantifiers such as (.+)+, (.*)*, ([a-z]+)+, (a+){2,}.
		if (1 === preg_match('/\((?:[^()\\\\]|\\\\.)*[*+]\)(?:[*+]|\{\d*,)/', $pattern)) {
			throw new \InvalidArgumentException('Potentially unsafe nested quantifiers detected in regex pattern.');
		}

		$delimited = self::compileDelimitedRegex($pattern);
		$result = @preg_match($delimited, '');
		if (false === $result) {
			throw new \InvalidArgumentException('Invalid PCRE regular expression syntax.');
		}

		return $pattern;
	}

	public static function compileDelimitedRegex(string $pattern): string
	{
		$escaped = preg_replace('/(?<!\\\\)#/', '\\#', $pattern) ?? str_replace('#', '\\#', $pattern);

		return '#'.$escaped.'#u';
	}

	/**
	 * Checks whether an exact path currently matches a live Page or CustomContentEntry.
	 */
	public function shadowsLivePage(int $siteId, string $normalizedPath): bool
	{
		$routePath = $this->normalizer->toRoutePath($normalizedPath);
		if ('' === $routePath) {
			return false;
		}

		$pageHit = $this->connection->fetchOne(
			$this->tableNames->qualifySql('SELECT 1 FROM page_route_paths WHERE site_id = :siteId AND path = :path LIMIT 1'),
			['siteId' => $siteId, 'path' => $routePath],
		);
		if (false !== $pageHit) {
			return true;
		}

		$customHit = $this->connection->fetchOne(
			$this->tableNames->qualifySql('SELECT 1 FROM custom_content_route_paths WHERE site_id = :siteId AND path = :path LIMIT 1'),
			['siteId' => $siteId, 'path' => $routePath],
		);

		return false !== $customHit;
	}

	private function extractNormalizedRelativePath(string $relativeTarget): string
	{
		$withoutFragment = explode('#', $relativeTarget, 2)[0];
		$pathPart = explode('?', $withoutFragment, 2)[0];
		$collapsed = preg_replace('#/+#', '/', $pathPart) ?? '/';
		$trimmed = rtrim($collapsed, '/');

		return '' === $trimmed ? '/' : strtolower($trimmed);
	}

	private function assertNoExactCycle(int $siteId, string $sourcePattern, string $initialTargetPath, ?int $excludeRuleId): void
	{
		$map = $this->rules->findEnabledExactTargetMapForSite($siteId, $excludeRuleId);
		$cursor = $initialTargetPath;
		$visited = [$sourcePattern => true];

		for ($hop = 0; $hop < self::MAX_CYCLE_HOPS; ++$hop) {
			if (isset($visited[$cursor])) {
				throw new \InvalidArgumentException(sprintf('Redirect rule would create a redirect loop involving "%s".', $sourcePattern));
			}
			$visited[$cursor] = true;
			if (!isset($map[$cursor])) {
				return;
			}
			$nextTarget = $map[$cursor];
			if (!str_starts_with($nextTarget, '/')) {
				return;
			}
			$cursor = $this->extractNormalizedRelativePath($nextTarget);
		}
	}
}
