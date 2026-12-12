<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData\Provider;

use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataContext;

final class ArticleStructuredDataProvider extends AbstractBuiltInStructuredDataProvider
{
	private const AUTO_CONTENT_TYPE_SLUGS = ['article', 'post', 'blog', 'news'];

	public function typeKey(): string
	{
		return 'article';
	}

	public function label(): string
	{
		return 'Article';
	}

	public function description(): string
	{
		return 'Article, NewsArticle, BlogPosting, or TechArticle structured data.';
	}

	public function schemaTypes(): array
	{
		return ['Article', 'NewsArticle', 'BlogPosting', 'TechArticle'];
	}

	public function supports(StructuredDataContext $context): bool
	{
		$type = $context->schemaType();
		if ('article' === $type) {
			return true;
		}
		if ('' !== $type) {
			return false;
		}

		return 'article' === $context->openGraphType() ||
			in_array($context->customContentTypeSlug(), self::AUTO_CONTENT_TYPE_SLUGS, true);
	}

	public function build(StructuredDataContext $context): array
	{
		$data = $context->schemaData();
		$articleType = $this->str($data, 'articleType', 'Article');
		if (!in_array($articleType, $this->schemaTypes(), true)) {
			$articleType = 'Article';
		}

		$headline = $this->str($data, 'headline', $context->pageTitle);
		if ('' === $headline) {
			return [];
		}

		$node = [
			'@type' => $articleType,
			'@id' => $context->canonicalUrl.'#article',
			'headline' => $headline,
			'url' => $context->canonicalUrl,
			'mainEntityOfPage' => ['@id' => $context->canonicalUrl],
			'publisher' => ['@id' => $context->organizationId],
		];

		if ('' !== $context->description) {
			$node['description'] = $context->description;
		}
		if ('' !== $context->openGraphImage()) {
			$node['image'] = $context->openGraphImage();
		}

		$datePublished = $this->str($data, 'datePublished');
		if ('' === $datePublished && null !== $context->object?->getCreatedDate()) {
			$datePublished = $context->object->getCreatedDate()->format(\DateTimeInterface::ATOM);
		}
		if ('' !== $datePublished) {
			$node['datePublished'] = $datePublished;
		}

		$dateModified = $this->str($data, 'dateModified');
		if ('' !== $dateModified) {
			$node['dateModified'] = $dateModified;
		}

		$authorName = $this->str($data, 'authorName', $context->entryStringProperty('author', 'author_name'));
		if ('' !== $authorName) {
			$author = ['@type' => 'Person', 'name' => $authorName];
			$authorUrl = $this->resolveUrl($this->str($data, 'authorUrl'), $context);
			if ('' !== $authorUrl) {
				$author['url'] = $authorUrl;
			}
			$node['author'] = $author;
		}

		$section = $this->str($data, 'section', $context->entryStringProperty('section', 'category'));
		if ('' !== $section) {
			$node['articleSection'] = $section;
		}

		$keywords = $this->str($data, 'keywords');
		if ('' !== $keywords) {
			$node['keywords'] = $keywords;
		}

		if (null !== $context->locale && '' !== trim($context->locale)) {
			$node['inLanguage'] = trim($context->locale);
		}

		return [$node];
	}
}
