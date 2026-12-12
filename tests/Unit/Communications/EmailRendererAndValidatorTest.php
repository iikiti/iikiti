<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Communications;

use iikiti\Extension\Communications\BlockEditor\EmailBlockTreeValidator;
use iikiti\Extension\Communications\Entity\EmailTemplate;
use iikiti\Extension\Communications\Render\EmailRenderer;
use iikiti\Extension\Communications\Render\MergeTagResolver;
use PHPUnit\Framework\TestCase;

final class EmailRendererAndValidatorTest extends TestCase
{
	public function testValidatorRejectsDisallowedBlockAndInvalidImageUrl(): void
	{
		$validator = new EmailBlockTreeValidator();

		$disallowed = $validator->validateForContext([
			'body' => [['type' => 'query', 'content' => []]],
		], 'email_template', 1, 1);
		self::assertNotNull($disallowed);
		self::assertSame('query', $disallowed->type);

		$badImage = $validator->validateForContext([
			'body' => [['type' => 'image', 'content' => ['src' => '/relative/path.png']]],
		], 'email_template', 1, 1);
		self::assertNotNull($badImage);
		self::assertSame('image', $badImage->type);

		$valid = $validator->validateForContext([
			'body' => [
				[
					'type' => 'email_section',
					'content' => [],
					'children' => [
						['type' => 'heading', 'content' => ['text' => 'Hello {{ name }}']],
						['type' => 'email_button', 'content' => ['label' => 'Go', 'url' => 'https://example.com/go']],
						['type' => 'email_footer', 'content' => []],
					],
				],
			],
		], 'email_template', 1, 1);
		self::assertNull($valid);
	}

	public function testMergeTagResolverEscapesHtmlAndFindsUnknownTags(): void
	{
		$resolver = new MergeTagResolver();
		// Both substituted tag values AND surrounding literal HTML/quotes must be escaped.
		$out = $resolver->resolveHtml('<b>Hi</b> " {{ user.name }}', ['user' => ['name' => '<script>alert(1)</script>']], ['user']);
		self::assertSame('&lt;b&gt;Hi&lt;/b&gt; &quot; &lt;script&gt;alert(1)&lt;/script&gt;', $out);

		$unknown = $resolver->findUnknownTags('Hi {{ user.name }} {{ secret.key }}', ['user']);
		self::assertSame(['secret.key'], $unknown);
	}

	public function testEmailRendererStripsJavascriptUrlsAndWrapsLayout(): void
	{
		$layout = new EmailTemplate();
		$layout->setProperty('blocks', [
			'body' => [
				['type' => 'heading', 'content' => ['level' => 2, 'text' => 'Layout Header']],
			],
		]);

		$template = new EmailTemplate()->setSubject('XSS Check');
		$template->setProperty('blocks', [
			'body' => [
				[
					'type' => 'email_section',
					'content' => [],
					'children' => [
						['type' => 'image', 'content' => ['src' => 'javascript:alert(1)', 'alt' => '" onerror="alert(1)']],
						['type' => 'email_button', 'content' => ['label' => 'Click', 'url' => 'javascript:alert(1)']],
					],
				],
			],
		]);

		$renderer = new EmailRenderer(new MergeTagResolver());
		$rendered = $renderer->render($template, [], null, $layout);

		self::assertStringNotContainsString('javascript:', $rendered->html);
		self::assertStringNotContainsString('onerror=', $rendered->html);
		self::assertStringContainsString('Layout Header', $rendered->html);
		self::assertSame([], $rendered->links);
	}

	public function testEmailRendererProducesTableHtmlInlinedCssAndDataList(): void
	{
		$template = new EmailTemplate()->
			setSubject("Order #{{ orderNumber }}\r\nHeader")->
			setPreheader('Thanks {{ name }}');
		$template->setProperty('blocks', [
			'body' => [
				[
					'type' => 'email_section',
					'content' => ['backgroundColor' => '#ffffff'],
					'children' => [
						['type' => 'heading', 'content' => ['level' => 1, 'text' => 'Order {{ orderNumber }}']],
						['type' => 'email_data_list', 'content' => ['listVariable' => 'items', 'itemTitleField' => 'name', 'itemValueField' => 'price']],
						['type' => 'email_button', 'content' => ['label' => 'View Order', 'url' => 'https://example.com/orders/1']],
					],
				],
			],
		]);

		$renderer = new EmailRenderer(new MergeTagResolver());
		$rendered = $renderer->render($template, [
			'orderNumber' => 'ORD-99',
			'name' => 'Alex',
			'items' => [
				['name' => 'Widget', 'price' => '$19.99'],
			],
		]);

		self::assertSame('Order #ORD-99 Header', $rendered->subject);
		self::assertStringContainsString('role="presentation"', $rendered->html);
		self::assertStringContainsString('Widget', $rendered->html);
		self::assertStringContainsString('$19.99', $rendered->html);
		self::assertStringContainsString('Order ORD-99', $rendered->text);
		self::assertSame(['https://example.com/orders/1'], $rendered->links);
	}
}
