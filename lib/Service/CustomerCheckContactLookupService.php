<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 Alexander Mäule
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BookingCheck\Service;

use OCP\App\IAppManager;
use Psr\Log\LoggerInterface;

/**
 * Read-only adapter for CustomerCheck contact lookup (FM-03).
 *
 * Probes a narrow CustomerCheck provider in-process. Never writes to
 * CustomerCheck, never reads CC tables directly, never hard-depends on CC.
 */
class CustomerCheckContactLookupService
{
	/** Narrow read-only provider in CustomerCheck (D4). */
	private const PROVIDER_SERVICE = 'OCA\\CustomerCheck\\Service\\BookingContactLookupService';

	public function __construct(
		private readonly IAppManager $appManager,
		private readonly LicenseService $license,
		private readonly LoggerInterface $logger,
	) {
	}

	public function isAvailable(): bool
	{
		return $this->appManager->isEnabledForUser('customercheck')
			&& class_exists(self::PROVIDER_SERVICE)
			&& $this->license->hasFeature('customercheck_sync');
	}

	/**
	 * @return list<array{buyerName:string,buyerEmail:string,buyerCompany:string,buyerLocale:string,source:string}>
	 */
	public function search(string $query, int $limit, string $userId): array
	{
		if (!$this->isAvailable()) {
			return [];
		}
		try {
			/** @var mixed $provider */
			$provider = \OCP\Server::get(self::PROVIDER_SERVICE);
			if (!is_object($provider) || !method_exists($provider, 'searchBookingContacts')) {
				return [];
			}
			$raw = $provider->searchBookingContacts($query, $limit, $userId);
			if (!is_array($raw)) {
				return [];
			}
			return $this->mapRows($raw);
		} catch (\Throwable $e) {
			$this->logger->warning('bookingcheck: customercheck contact lookup probe failed', [
				'error' => $e->getMessage(),
			]);
			return [];
		}
	}

	/**
	 * Allowlist mapping (AC-18 / ANG-4). Ignores unknown fields.
	 *
	 * @param array<mixed> $rows
	 * @return list<array{buyerName:string,buyerEmail:string,buyerCompany:string,buyerLocale:string,source:string}>
	 */
	public function mapRows(array $rows): array
	{
		$out = [];
		foreach ($rows as $row) {
			if (!is_array($row)) {
				continue;
			}
			$name = trim((string)($row['name'] ?? ''));
			$email = trim((string)($row['email'] ?? ''));
			if ($name === '' && $email === '') {
				continue;
			}
			if ($email === '') {
				continue; // dedupe key required
			}
			$out[] = [
				'buyerName' => $name,
				'buyerEmail' => $email,
				'buyerCompany' => trim((string)($row['companyName'] ?? '')),
				'buyerLocale' => trim((string)($row['locale'] ?? '')),
				'source' => 'customercheck',
			];
		}
		return $out;
	}
}
