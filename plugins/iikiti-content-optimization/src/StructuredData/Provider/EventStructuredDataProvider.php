<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData\Provider;

use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataContext;

final class EventStructuredDataProvider extends AbstractBuiltInStructuredDataProvider
{
	public function typeKey(): string
	{
		return 'event';
	}

	public function label(): string
	{
		return 'Event';
	}

	public function description(): string
	{
		return 'In-person, online, or hybrid Event with dates, venue, organizer, and tickets.';
	}

	public function schemaTypes(): array
	{
		return ['Event'];
	}

	public function supports(StructuredDataContext $context): bool
	{
		$type = $context->schemaType();
		if ('event' === $type) {
			return true;
		}

		return '' === $type && 'event' === $context->customContentTypeSlug();
	}

	public function build(StructuredDataContext $context): array
	{
		$data = $context->schemaData();
		$name = $this->str($data, 'name', $context->pageTitle);
		$startDate = $this->str($data, 'startDate', $context->entryStringProperty('start_date', 'startDate'));
		if ('' === $name || '' === $startDate) {
			return [];
		}

		$node = [
			'@type' => 'Event',
			'@id' => $context->canonicalUrl.'#event',
			'name' => $name,
			'startDate' => $startDate,
		];

		$description = $this->str($data, 'description', $context->description);
		if ('' !== $description) {
			$node['description'] = $description;
		}
		$endDate = $this->str($data, 'endDate', $context->entryStringProperty('end_date', 'endDate'));
		if ('' !== $endDate) {
			$node['endDate'] = $endDate;
		}
		$status = $this->str($data, 'eventStatus');
		if ('' !== $status) {
			$node['eventStatus'] = 'https://schema.org/'.$status;
		}
		$mode = $this->str($data, 'eventAttendanceMode');
		if ('' !== $mode) {
			$node['eventAttendanceMode'] = 'https://schema.org/'.$mode;
		}

		$locations = [];
		$locationName = $this->str($data, 'locationName', $context->entryStringProperty('location_name', 'location'));
		$locationAddress = $this->str($data, 'locationAddress');
		if ('' !== $locationName || '' !== $locationAddress) {
			$place = ['@type' => 'Place'];
			if ('' !== $locationName) {
				$place['name'] = $locationName;
			}
			if ('' !== $locationAddress) {
				$place['address'] = $locationAddress;
			}
			$locations[] = $place;
		}
		$locationUrl = $this->resolveUrl($this->str($data, 'locationUrl'), $context);
		if ('' !== $locationUrl) {
			$locations[] = ['@type' => 'VirtualLocation', 'url' => $locationUrl];
		}
		if (1 === count($locations)) {
			$node['location'] = $locations[0];
		} elseif ([] !== $locations) {
			$node['location'] = $locations;
		}

		$organizerName = $this->str($data, 'organizerName');
		if ('' !== $organizerName) {
			$organizer = ['@type' => 'Organization', 'name' => $organizerName];
			$organizerUrl = $this->resolveUrl($this->str($data, 'organizerUrl'), $context);
			if ('' !== $organizerUrl) {
				$organizer['url'] = $organizerUrl;
			}
			$node['organizer'] = $organizer;
		}

		if ('' !== $context->openGraphImage()) {
			$node['image'] = $context->openGraphImage();
		}

		$offer = $this->buildOffer($data, $context);
		if (null !== $offer) {
			$node['offers'] = $offer;
		}

		return [$node];
	}
}
