<?php

declare(strict_types=1);

namespace iikiti\Extension\MailSes\Transport;

/**
 * Pure-PHP AWS Signature Version 4 signer for Amazon SES v2 API requests (zero external SDK dependency).
 */
final class AwsSigV4Signer
{
	/**
	 * @param array<string, string> $headers
	 *
	 * @return array<string, string>
	 */
	public static function sign(
		string $method,
		string $host,
		string $path,
		string $region,
		string $service,
		string $body,
		#[\SensitiveParameter]
		string $accessKeyId,
		#[\SensitiveParameter]
		string $secretAccessKey,
		array $headers = [],
		?\DateTimeImmutable $now = null,
	): array {
		$dt = ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));
		$amzDate = $dt->format('Ymd\THis\Z');
		$dateStamp = $dt->format('Ymd');
		$payloadHash = hash('sha256', $body);

		$canonicalHeadersMap = [
			'host' => strtolower($host),
			'x-amz-content-sha256' => $payloadHash,
			'x-amz-date' => $amzDate,
		];
		foreach ($headers as $k => $v) {
			$canonicalHeadersMap[strtolower($k)] = trim($v);
		}
		ksort($canonicalHeadersMap);

		$canonicalHeaders = '';
		$signedHeaderNames = [];
		foreach ($canonicalHeadersMap as $k => $v) {
			$canonicalHeaders .= $k.':'.$v."\n";
			$signedHeaderNames[] = $k;
		}
		$signedHeaders = implode(';', $signedHeaderNames);

		$canonicalRequest = implode("\n", [
			strtoupper($method),
			$path,
			'',
			$canonicalHeaders,
			$signedHeaders,
			$payloadHash,
		]);

		$credentialScope = sprintf('%s/%s/%s/aws4_request', $dateStamp, $region, $service);
		$stringToSign = implode("\n", [
			'AWS4-HMAC-SHA256',
			$amzDate,
			$credentialScope,
			hash('sha256', $canonicalRequest),
		]);

		$kDate = hash_hmac('sha256', $dateStamp, 'AWS4'.$secretAccessKey, true);
		$kRegion = hash_hmac('sha256', $region, $kDate, true);
		$kService = hash_hmac('sha256', $service, $kRegion, true);
		$kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
		$signature = hash_hmac('sha256', $stringToSign, $kSigning);

		return array_merge($headers, [
			'Host' => $host,
			'X-Amz-Date' => $amzDate,
			'X-Amz-Content-Sha256' => $payloadHash,
			'Authorization' => sprintf(
				'AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
				$accessKeyId,
				$credentialScope,
				$signedHeaders,
				$signature,
			),
		]);
	}
}
