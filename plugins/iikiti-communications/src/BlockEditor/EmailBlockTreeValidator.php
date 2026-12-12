<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\BlockEditor;

use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderRegistry;
use iikiti\CMS\Url\UriHelper;
use iikiti\CMS\Web\BlockEditor\Render\BlockTreeViolation;
use iikiti\CMS\Web\BlockEditor\Render\ContextAwareBlockTreeValidatorInterface;
use iikiti\Extension\Communications\BlockType\EmailBlockTypeProvider;
use iikiti\Extension\Communications\Entity\EmailTemplate;
use iikiti\Extension\Communications\Repository\EmailTemplateRepository;

final readonly class EmailBlockTreeValidator implements ContextAwareBlockTreeValidatorInterface
{
	public function __construct(
		private ?EmailTemplateRepository $templateRepository = null,
		private ?EmailSenderRegistry $senderRegistry = null,
	) {
	}

	public function validateForContext(
		array $tree,
		string $contextType,
		int $contextId,
		int $siteId,
	): ?BlockTreeViolation {
		if ('email_template' !== $contextType) {
			return null;
		}

		$hasFooter = false;
		$allowed = array_flip(EmailBlockTypeProvider::ALLOWED_EMAIL_BLOCKS);

		foreach ($tree as $regionName => $nodes) {
			$violation = $this->validateNodes($nodes, $regionName, $allowed, $hasFooter);
			if (null !== $violation) {
				return $violation;
			}
		}

		if ($this->requiresMarketingFooter($contextId) && !$hasFooter) {
			return new BlockTreeViolation(
				region: 'body',
				index: 0,
				type: 'email_footer',
				message: 'Marketing email templates must include an email_footer block.',
			);
		}

		return null;
	}

	/**
	 * @param list<array<string, mixed>> $nodes
	 * @param array<string, int>         $allowed
	 */
	private function validateNodes(array $nodes, string $region, array $allowed, bool &$hasFooter): ?BlockTreeViolation
	{
		foreach ($nodes as $index => $node) {
			$type = is_string($node['type'] ?? null) ? $node['type'] : '';
			if ('' === $type || !isset($allowed[$type])) {
				return new BlockTreeViolation(
					region: $region,
					index: $index,
					type: $type,
					message: sprintf('Block type "%s" is not allowed in email templates.', $type),
				);
			}

			if ('email_footer' === $type) {
				$hasFooter = true;
			}

			$content = is_array($node['content'] ?? null) ? $node['content'] : [];
			if ('image' === $type) {
				$src = is_string($content['src'] ?? null) ? trim($content['src']) : (is_string($content['url'] ?? null) ? trim($content['url']) : '');
				if ('' !== $src && !self::isMergeTagOnly($src) && null === UriHelper::parseAbsoluteAuthorityUrl($src)) {
					return new BlockTreeViolation(
						region: $region,
						index: $index,
						type: $type,
						message: 'Email image blocks must use an absolute http(s) URL.',
					);
				}
			}

			if ('email_button' === $type) {
				$url = is_string($content['url'] ?? null) ? trim($content['url']) : '';
				if ('' !== $url && !self::isMergeTagOnly($url) && null === UriHelper::parseAbsoluteAuthorityUrl($url)) {
					return new BlockTreeViolation(
						region: $region,
						index: $index,
						type: $type,
						message: 'Email button URLs must use an absolute http(s) URL or a merge tag.',
					);
				}
			}

			if (is_array($node['children'] ?? null)) {
				/** @var list<array<string, mixed>> $children */
				$children = $node['children'];
				$childViolation = $this->validateNodes($children, $region, $allowed, $hasFooter);
				if (null !== $childViolation) {
					return $childViolation;
				}
			}
		}

		return null;
	}

	private function requiresMarketingFooter(int $templateId): bool
	{
		if (null === $this->templateRepository || $templateId <= 0) {
			return false;
		}
		$template = $this->templateRepository->find($templateId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$template instanceof EmailTemplate) {
			return false;
		}
		$senderKey = $template->getSenderKey();
		if (null === $senderKey || '' === $senderKey) {
			return EmailTemplate::KIND_MESSAGE === $template->getKind() && 'marketing' === $template->getProperties()->get('category')?->getValue();
		}

		return null !== $this->senderRegistry &&
			$this->senderRegistry->has($senderKey) &&
			EmailCategory::Marketing === $this->senderRegistry->get($senderKey)->category;
	}

	private static function isMergeTagOnly(string $value): bool
	{
		return 1 === preg_match('/^\{\{\s*[a-zA-Z0-9_.]+\s*\}\}$/', $value);
	}
}
