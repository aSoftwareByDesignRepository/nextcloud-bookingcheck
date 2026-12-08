<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 Alexander Mäule
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BookingCheck\Service;

use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Read-only buyer suggestions for the manual booking form (FM-01/FM-03).
 *
 * Returns previous buyers from bc_order (deduped by normalized email) and,
 * when available, contacts from CustomerCheck via a narrow probe adapter.
 * No writes. No PII beyond what the manual-booking admin already sees.
 */
class BuyerLookupService
{
	private const MIN_QUERY_LENGTH = 2;
	private const DEFAULT_LIMIT = 10;
	private const MAX_LIMIT = 20;
	private const CC_LIMIT = 10;

	public function __construct(
		private readonly IDBConnection $db,
		private readonly CustomerCheckContactLookupService $customerCheck,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @return list<array{buyerName:string,buyerEmail:string,buyerCompany:string,buyerLocale:string,source:string}>
	 */
	public function search(string $query, int $limit, string $userId): array
	{
		$query = trim($query);
		$limit = max(1, min($limit, self::MAX_LIMIT));
		if (mb_strlen($query) < self::MIN_QUERY_LENGTH) {
			return [];
		}

		$local = $this->searchLocal($query, $limit);
		$cc = $this->searchCustomerCheck($query, self::CC_LIMIT, $userId);

		return $this->merge($local, $cc, $limit);
	}

	/**
	 * @return list<array{buyerName:string,buyerEmail:string,buyerCompany:string,buyerLocale:string,source:string}>
	 */
	public function searchLocal(string $query, int $limit): array
	{
		$like = '%' . $this->db->escapeLikeParameter(mb_strtolower($query)) . '%';
		$qb = $this->db->getQueryBuilder();
		$qb->select('buyer_name', 'buyer_email', 'buyer_company', 'buyer_locale')
			->from('bc_order')
			->where($qb->expr()->eq('is_test', $qb->createNamedParameter(0)))
			->andWhere($qb->expr()->neq('buyer_email', $qb->createNamedParameter('')))
			->andWhere($qb->expr()->orX(
				$qb->expr()->iLike('buyer_name', $qb->createNamedParameter($like)),
				$qb->expr()->iLike('buyer_email', $qb->createNamedParameter($like)),
			))
			->orderBy('id', 'DESC')
			->setMaxResults(max($limit * 5, 50)); // fetch extra for email dedupe

		$rows = $qb->executeQuery()->fetchAll();
		$out = [];
		$seen = [];
		foreach ($rows as $row) {
			$email = $this->normalizeEmail((string)($row['buyer_email'] ?? ''));
			if ($email === '' || isset($seen[$email])) {
				continue;
			}
			$seen[$email] = true;
			$out[] = [
				'buyerName' => trim((string)($row['buyer_name'] ?? '')),
				'buyerEmail' => (string)($row['buyer_email'] ?? ''),
				'buyerCompany' => trim((string)($row['buyer_company'] ?? '')),
				'buyerLocale' => trim((string)($row['buyer_locale'] ?? '')),
				'source' => 'bookingcheck',
			];
			if (count($out) >= $limit) {
				break;
			}
		}
		return $out;
	}

	/**
	 * @return list<array{buyerName:string,buyerEmail:string,buyerCompany:string,buyerLocale:string,source:string}>
	 */
	private function searchCustomerCheck(string $query, int $limit, string $userId): array
	{
		try {
			if (!$this->customerCheck->isAvailable()) {
				return [];
			}
			return $this->customerCheck->search($query, $limit, $userId);
		} catch (\Throwable $e) {
			$this->logger->warning('bookingcheck: customercheck buyer lookup failed', [
				'error' => $e->getMessage(),
			]);
			return [];
		}
	}

	/**
	 * Merge local and CC results, deduped by normalized email.
	 * CustomerCheck wins on duplicate (fresher master data), D5/AC-16.
	 *
	 * @param list<array{buyerName:string,buyerEmail:string,buyerCompany:string,buyerLocale:string,source:string}> $local
	 * @param list<array{buyerName:string,buyerEmail:string,buyerCompany:string,buyerLocale:string,source:string}> $cc
	 * @return list<array{buyerName:string,buyerEmail:string,buyerCompany:string,buyerLocale:string,source:string}>
	 */
	public function merge(array $local, array $cc, int $limit): array
	{
		$out = [];
		$seen = [];
		foreach ($cc as $row) {
			$email = $this->normalizeEmail($row['buyerEmail'] ?? '');
			if ($email === '' || isset($seen[$email])) {
				continue;
			}
			$seen[$email] = true;
			$out[] = $this->normalizeRow($row, 'customercheck');
		}
		foreach ($local as $row) {
			$email = $this->normalizeEmail($row['buyerEmail'] ?? '');
			if ($email === '' || isset($seen[$email])) {
				continue;
			}
			$seen[$email] = true;
			$out[] = $this->normalizeRow($row, 'bookingcheck');
		}
		return array_slice($out, 0, $limit);
	}

	/**
	 * @param array{buyerName?:string,buyerEmail?:string,buyerCompany?:string,buyerLocale?:string,source?:string} $row
	 * @return array{buyerName:string,buyerEmail:string,buyerCompany:string,buyerLocale:string,source:string}
	 */
	private function normalizeRow(array $row, string $source): array
	{
		return [
			'buyerName' => trim((string)($row['buyerName'] ?? '')),
			'buyerEmail' => trim((string)($row['buyerEmail'] ?? '')),
			'buyerCompany' => trim((string)($row['buyerCompany'] ?? '')),
			'buyerLocale' => trim((string)($row['buyerLocale'] ?? '')),
			'source' => $source,
		];
	}

	public function normalizeEmail(string $email): string
	{
		return mb_strtolower(trim($email));
	}
}
