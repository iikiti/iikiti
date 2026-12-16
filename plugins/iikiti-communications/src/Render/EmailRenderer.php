<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Render;

use iikiti\CMS\Mail\DefaultEmailSender;
use iikiti\CMS\Mail\EmailSenderDescriptor;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\Communications\Entity\EmailTemplate;
use TijsVerkoyen\CssToInlineStyles\CssToInlineStyles;

/**
 * Pure-PHP responsive table-layout email renderer with CSS inlining.
 */
final readonly class EmailRenderer
{
	private const string BASE_CSS = <<<'CSS'
			body { margin: 0; padding: 0; background-color: #f3f4f6; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: #111827; }
			table { border-collapse: collapse; mso-table-lspace: 0pt; mso-table-rspace: 0pt; }
			img { border: 0; height: auto; line-height: 100%; outline: none; text-decoration: none; max-width: 100%; }
			.email-container { width: 100%; max-width: 600px; margin: 0 auto; background-color: #ffffff; }
			.email-section { padding: 24px; }
			.email-heading { margin: 0 0 12px 0; font-weight: 700; line-height: 1.3; color: #111827; }
			.email-text { margin: 0 0 16px 0; font-size: 15px; line-height: 1.6; color: #374151; }
			.email-button { display: inline-block; padding: 12px 24px; border-radius: 6px; text-decoration: none; font-weight: 600; font-size: 15px; }
			.email-footer { font-size: 12px; line-height: 1.5; color: #6b7280; text-align: center; padding: 16px 24px; }
			.email-footer a { color: #4b5563; text-decoration: underline; }
			.email-data-row { border-bottom: 1px solid #e5e7eb; padding: 8px 0; font-size: 14px; }
		CSS;

	public function __construct(
		private MergeTagResolver $mergeTags,
		private ?ProfilerTimer $profilerTimer = null,
	) {
	}

	/**
	 * @param array<string, mixed> $context
	 */
	public function render(
		EmailTemplate $template,
		array $context,
		?EmailSenderDescriptor $descriptor = null,
		?EmailTemplate $layout = null,
	): RenderedEmail {
		$renderFn = function () use ($template, $context, $descriptor, $layout): RenderedEmail {
			$allowedKeys = null !== $descriptor ? array_keys($descriptor->variables) : null;

			$rawSubject = $template->getSubject() ?? (null !== $descriptor ? $descriptor->defaultSubject : 'Notification');
			$subject = DefaultEmailSender::sanitizeSubject($this->mergeTags->resolveText($rawSubject, $context, $allowedKeys));
			$preheader = $this->mergeTags->resolveText($template->getPreheader() ?? '', $context, $allowedKeys);

			$tree = $template->getProperties()->get('blocks')?->getValue() ??
				$template->getProperties()->get('blocks_draft')?->getValue() ??
				[];
			if (!is_array($tree)) {
				$tree = [];
			}

			$links = [];
			$bodyHtml = '';
			foreach ($tree as $regionNodes) {
				if (is_array($regionNodes)) {
					/** @var list<array<string, mixed>> $regionNodes */
					$bodyHtml .= $this->renderNodes($regionNodes, $context, $allowedKeys, $links);
				}
			}

			if ($layout instanceof EmailTemplate) {
				$layoutTree = $layout->getProperties()->get('blocks')?->getValue() ??
					$layout->getProperties()->get('blocks_draft')?->getValue() ??
					[];
				if (is_array($layoutTree) && [] !== $layoutTree) {
					$layoutHtml = '';
					foreach ($layoutTree as $regionNodes) {
						if (is_array($regionNodes)) {
							/** @var list<array<string, mixed>> $regionNodes */
							$layoutHtml .= $this->renderNodes($regionNodes, $context, $allowedKeys, $links);
						}
					}
					$bodyHtml = str_contains($layoutHtml, '{{ content }}') ?
						str_replace('{{ content }}', $bodyHtml, $layoutHtml) :
						$layoutHtml.$bodyHtml;
				}
			}

			$preheaderHtml = '' !== $preheader ?
				sprintf('<div style="display:none;max-height:0;overflow:hidden;opacity:0;">%s</div>', htmlspecialchars($preheader, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) :
				'';

			$rawHtml = sprintf(
				'<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>@media only screen and (max-width:600px){.email-col{display:block!important;width:100%%!important;}}</style></head><body>%s<table role="presentation" width="100%%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:24px 12px;"><table role="presentation" class="email-container" width="600" cellpadding="0" cellspacing="0"><tr><td>%s</td></tr></table></td></tr></table></body></html>',
				$preheaderHtml,
				$bodyHtml,
			);

			$inlinedHtml = class_exists(CssToInlineStyles::class) ?
				new CssToInlineStyles()->convert($rawHtml, self::BASE_CSS) :
				str_replace('</style>', "\n".self::BASE_CSS.'</style>', $rawHtml);
			$text = $this->htmlToPlainText($bodyHtml);

			return new RenderedEmail(
				subject: $subject,
				preheader: $preheader,
				html: $inlinedHtml,
				text: $text,
				links: array_values(array_unique($links)),
			);
		};

		return null !== $this->profilerTimer ?
			$this->profilerTimer->measure('iikiti.communications.render', $renderFn, 'communications') :
			$renderFn();
	}

	/**
	 * @param list<array<string, mixed>> $nodes
	 * @param array<string, mixed>       $context
	 * @param list<string>|null          $allowedKeys
	 * @param list<string>               $links
	 */
	private function renderNodes(array $nodes, array $context, ?array $allowedKeys, array &$links): string
	{
		$html = '';
		foreach ($nodes as $node) {
			$type = is_string($node['type'] ?? null) ? $node['type'] : '';
			$content = is_array($node['content'] ?? null) ? $node['content'] : [];
			/** @var list<array<string, mixed>> $children */
			$children = is_array($node['children'] ?? null) ? $node['children'] : [];

			$html .= match ($type) {
				'email_section' => sprintf(
					'<table role="presentation" width="100%%" cellpadding="0" cellspacing="0"><tr><td class="email-section" style="background-color:%s;padding:%s;">%s</td></tr></table>',
					self::safeCssValue(is_string($content['backgroundColor'] ?? null) ? $content['backgroundColor'] : '#ffffff'),
					self::safeCssValue(is_string($content['padding'] ?? null) ? $content['padding'] : '24px'),
					$this->renderNodes($children, $context, $allowedKeys, $links),
				),
				'email_columns' => $this->renderColumns($children, $context, $allowedKeys, $links),
				'heading' => sprintf(
					'<h%d class="email-heading">%s</h%d>',
					max(1, min(6, is_int($content['level'] ?? null) ? $content['level'] : 2)),
					$this->mergeTags->resolveHtml(is_string($content['text'] ?? null) ? $content['text'] : '', $context, $allowedKeys),
					max(1, min(6, is_int($content['level'] ?? null) ? $content['level'] : 2)),
				),
				'text', 'inline_text' => sprintf(
					'<p class="email-text">%s</p>',
					nl2br($this->mergeTags->resolveHtml(is_string($content['text'] ?? null) ? $content['text'] : (is_string($content['html'] ?? null) ? strip_tags($content['html']) : ''), $context, $allowedKeys)),
				),
				'image' => $this->renderImage($content, $context, $allowedKeys),
				'email_button' => $this->renderButton($content, $context, $allowedKeys, $links),
				'email_spacer' => sprintf(
					'<table role="presentation" width="100%%" cellpadding="0" cellspacing="0"><tr><td style="height:%dpx;line-height:%dpx;font-size:1px;">&nbsp;</td></tr></table>',
					max(4, min(200, is_int($content['height'] ?? null) ? $content['height'] : 24)),
					max(4, min(200, is_int($content['height'] ?? null) ? $content['height'] : 24)),
				),
				'email_divider' => sprintf(
					'<table role="presentation" width="100%%" cellpadding="0" cellspacing="0"><tr><td style="border-top:%dpx solid %s;font-size:1px;line-height:1px;">&nbsp;</td></tr></table>',
					max(1, min(8, is_int($content['thickness'] ?? null) ? $content['thickness'] : 1)),
					self::safeCssValue(is_string($content['color'] ?? null) ? $content['color'] : '#e5e7eb'),
				),
				'email_footer' => $this->renderFooter($content, $context, $allowedKeys, $links),
				'email_data_list' => $this->renderDataList($content, $context, $allowedKeys),
				default => '',
			};
		}

		return $html;
	}

	/**
	 * @param list<array<string, mixed>> $children
	 * @param array<string, mixed>       $context
	 * @param list<string>|null          $allowedKeys
	 * @param list<string>               $links
	 */
	private function renderColumns(array $children, array $context, ?array $allowedKeys, array &$links): string
	{
		if ([] === $children) {
			return '';
		}
		$width = (int) floor(100 / min(3, max(1, count($children))));
		$cells = '';
		foreach ($children as $child) {
			$cells .= sprintf(
				'<td class="email-col" width="%d%%" valign="top" style="padding:8px;">%s</td>',
				$width,
				$this->renderNodes([$child], $context, $allowedKeys, $links),
			);
		}

		return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'.$cells.'</tr></table>';
	}

	/**
	 * @param array<string, mixed> $content
	 * @param array<string, mixed> $context
	 * @param list<string>|null    $allowedKeys
	 */
	private function renderImage(array $content, array $context, ?array $allowedKeys): string
	{
		$src = $this->mergeTags->resolveText(is_string($content['src'] ?? null) ? $content['src'] : (is_string($content['url'] ?? null) ? $content['url'] : ''), $context, $allowedKeys);
		$safeSrc = UriHelper::sanitizeWebUrl($src, ['http', 'https']);
		if (null === $safeSrc) {
			return '';
		}
		$alt = $this->mergeTags->resolveHtml(is_string($content['alt'] ?? null) ? $content['alt'] : '', $context, $allowedKeys);

		return sprintf('<img src="%s" alt="%s" style="display:block;max-width:100%%;height:auto;">', htmlspecialchars($safeSrc, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $alt);
	}

	/**
	 * @param array<string, mixed> $content
	 * @param array<string, mixed> $context
	 * @param list<string>|null    $allowedKeys
	 * @param list<string>         $links
	 */
	private function renderButton(array $content, array $context, ?array $allowedKeys, array &$links): string
	{
		$url = $this->mergeTags->resolveText(is_string($content['url'] ?? null) ? $content['url'] : '', $context, $allowedKeys);
		$safeUrl = UriHelper::sanitizeWebUrl($url, ['http', 'https', 'mailto']);
		if (null === $safeUrl) {
			return '';
		}
		$label = $this->mergeTags->resolveHtml(is_string($content['label'] ?? null) ? $content['label'] : 'Learn more', $context, $allowedKeys);
		$align = in_array($content['align'] ?? null, ['left', 'center', 'right'], true) ? $content['align'] : 'center';
		$bg = self::safeCssValue(is_string($content['backgroundColor'] ?? null) ? $content['backgroundColor'] : '#111827');
		$fg = self::safeCssValue(is_string($content['textColor'] ?? null) ? $content['textColor'] : '#ffffff');

		$links[] = $safeUrl;

		return sprintf(
			'<table role="presentation" width="100%%" cellpadding="0" cellspacing="0"><tr><td align="%s" style="padding:12px 0;"><a class="email-button" href="%s" style="background-color:%s;color:%s;">%s</a></td></tr></table>',
			$align,
			htmlspecialchars($safeUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
			$bg,
			$fg,
			$label,
		);
	}

	/**
	 * @param array<string, mixed> $content
	 * @param array<string, mixed> $context
	 * @param list<string>|null    $allowedKeys
	 * @param list<string>         $links
	 */
	private function renderFooter(array $content, array $context, ?array $allowedKeys, array &$links): string
	{
		$company = $this->mergeTags->resolveHtml(is_string($content['companyName'] ?? null) ? $content['companyName'] : '', $context, $allowedKeys);
		$postal = is_string($context['postalAddress'] ?? null) ? htmlspecialchars($context['postalAddress'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '';
		$unsubUrl = is_string($context['unsubscribeUrl'] ?? null) ? $context['unsubscribeUrl'] : '';
		$prefsUrl = is_string($context['preferencesUrl'] ?? null) ? $context['preferencesUrl'] : '';
		$unsubLabel = htmlspecialchars(is_string($content['unsubscribeLabel'] ?? null) ? $content['unsubscribeLabel'] : 'Unsubscribe', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$prefsLabel = htmlspecialchars(is_string($content['preferencesLabel'] ?? null) ? $content['preferencesLabel'] : 'Manage preferences', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

		$parts = [];
		if ('' !== $company) {
			$parts[] = $company;
		}
		if ('' !== $postal) {
			$parts[] = $postal;
		}
		$actionLinks = [];
		if ('' !== $unsubUrl) {
			$links[] = $unsubUrl;
			$actionLinks[] = sprintf('<a href="%s">%s</a>', htmlspecialchars($unsubUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $unsubLabel);
		}
		if ('' !== $prefsUrl) {
			$links[] = $prefsUrl;
			$actionLinks[] = sprintf('<a href="%s">%s</a>', htmlspecialchars($prefsUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $prefsLabel);
		}
		if ([] !== $actionLinks) {
			$parts[] = implode(' &middot; ', $actionLinks);
		}

		return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td class="email-footer">'.implode('<br>', $parts).'</td></tr></table>';
	}

	/**
	 * @param array<string, mixed> $content
	 * @param array<string, mixed> $context
	 * @param list<string>|null    $allowedKeys
	 */
	private function renderDataList(array $content, array $context, ?array $allowedKeys = null): string
	{
		$varName = is_string($content['listVariable'] ?? null) ? $content['listVariable'] : 'items';
		if (null !== $allowedKeys && !in_array($varName, $allowedKeys, true)) {
			return '';
		}
		$items = $context[$varName] ?? [];
		if (!is_array($items) || [] === $items) {
			return '';
		}
		$titleField = is_string($content['itemTitleField'] ?? null) ? $content['itemTitleField'] : 'name';
		$valueField = is_string($content['itemValueField'] ?? null) ? $content['itemValueField'] : 'price';

		$rows = '';
		foreach ($items as $item) {
			if (!is_array($item)) {
				continue;
			}
			$title = is_scalar($item[$titleField] ?? null) ? htmlspecialchars((string) $item[$titleField], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '';
			$value = is_scalar($item[$valueField] ?? null) ? htmlspecialchars((string) $item[$valueField], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '';
			$rows .= sprintf('<tr><td class="email-data-row">%s</td><td class="email-data-row" align="right">%s</td></tr>', $title, $value);
		}

		return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">'.$rows.'</table>';
	}

	private function htmlToPlainText(string $html): string
	{
		$text = preg_replace('/<br\s*\/?>/i', "\n", $html) ?? $html;
		$text = preg_replace('/<\/(p|div|tr|h[1-6])>/i', "\n", $text) ?? $text;
		$text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

		return trim($text);
	}

	private static function safeCssValue(string $value): string
	{
		return 1 === preg_match('/^[#a-zA-Z0-9.,()% -]{1,40}$/', $value) ? $value : '';
	}
}
