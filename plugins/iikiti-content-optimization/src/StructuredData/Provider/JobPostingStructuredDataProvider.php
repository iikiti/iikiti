<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData\Provider;

use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataContext;

final class JobPostingStructuredDataProvider extends AbstractBuiltInStructuredDataProvider
{
	public function typeKey(): string
	{
		return 'job_posting';
	}

	public function label(): string
	{
		return 'Job Posting';
	}

	public function description(): string
	{
		return 'JobPosting with hiring organization, location/remote status, and salary range.';
	}

	public function schemaTypes(): array
	{
		return ['JobPosting'];
	}

	public function build(StructuredDataContext $context): array
	{
		$data = $context->schemaData();
		$title = $this->str($data, 'title', $context->pageTitle);
		$datePosted = $this->str($data, 'datePosted');
		if ('' === $title || '' === $datePosted) {
			return [];
		}

		$node = [
			'@type' => 'JobPosting',
			'@id' => $context->canonicalUrl.'#jobposting',
			'title' => $title,
			'datePosted' => $datePosted,
		];
		$description = $this->str($data, 'description', $context->description);
		if ('' !== $description) {
			$node['description'] = $description;
		}
		$validThrough = $this->str($data, 'validThrough');
		if ('' !== $validThrough) {
			$node['validThrough'] = $validThrough;
		}
		$employmentType = $this->str($data, 'employmentType');
		if ('' !== $employmentType) {
			$node['employmentType'] = $employmentType;
		}

		$orgName = $this->str($data, 'hiringOrganizationName', $context->siteName);
		if ('' !== $orgName) {
			$org = ['@type' => 'Organization', 'name' => $orgName];
			$orgUrl = $this->resolveUrl($this->str($data, 'hiringOrganizationUrl'), $context);
			if ('' !== $orgUrl) {
				$org['sameAs'] = $orgUrl;
			}
			$node['hiringOrganization'] = $org;
		}

		if (true === ($data['remote'] ?? false)) {
			$node['jobLocationType'] = 'TELECOMMUTE';
		}

		$address = [];
		if ('' !== ($locality = $this->str($data, 'jobLocationLocality'))) {
			$address['addressLocality'] = $locality;
		}
		if ('' !== ($region = $this->str($data, 'jobLocationRegion'))) {
			$address['addressRegion'] = $region;
		}
		if ('' !== ($country = $this->str($data, 'jobLocationCountry'))) {
			$address['addressCountry'] = $country;
		}
		if ([] !== $address) {
			$node['jobLocation'] = [
				'@type' => 'Place',
				'address' => ['@type' => 'PostalAddress'] + $address,
			];
		}

		$salaryMin = $this->str($data, 'salaryMin');
		$salaryMax = $this->str($data, 'salaryMax');
		$salaryCurrency = $this->str($data, 'salaryCurrency');
		if ('' !== $salaryCurrency && ('' !== $salaryMin || '' !== $salaryMax)) {
			$value = ['@type' => 'QuantitativeValue'];
			if ('' !== $salaryMin && '' !== $salaryMax) {
				$value['minValue'] = $salaryMin;
				$value['maxValue'] = $salaryMax;
			} else {
				$value['value'] = '' !== $salaryMin ? $salaryMin : $salaryMax;
			}
			$unit = $this->str($data, 'salaryUnit', 'YEAR');
			if ('' !== $unit) {
				$value['unitText'] = $unit;
			}
			$node['baseSalary'] = [
				'@type' => 'MonetaryAmount',
				'currency' => $salaryCurrency,
				'value' => $value,
			];
		}

		return [$node];
	}
}
