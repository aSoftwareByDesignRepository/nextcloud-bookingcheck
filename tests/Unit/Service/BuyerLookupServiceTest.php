<?php

declare(strict_types=1);

namespace OCA\BookingCheck\Tests\Unit\Service;

use OCA\BookingCheck\Service\BuyerLookupService;
use OCA\BookingCheck\Service\CustomerCheckContactLookupService;
use OCP\IDBConnection;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

final class BuyerLookupServiceTest extends TestCase
{
	private IDBConnection&MockObject $db;
	private CustomerCheckContactLookupService&MockObject $cc;
	private LoggerInterface&MockObject $logger;

	protected function setUp(): void
	{
		$this->db = $this->createMock(IDBConnection::class);
		$this->cc = $this->createMock(CustomerCheckContactLookupService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}

	private function svc(): BuyerLookupService
	{
		return new class($this->db, $this->cc, $this->logger) extends BuyerLookupService {
			/** @var list<array<string,mixed>> */
			public array $localRows = [];
			public function __construct(IDBConnection $db, CustomerCheckContactLookupService $cc, LoggerInterface $logger)
			{
				parent::__construct($db, $cc, $logger);
			}
			public function searchLocal(string $query, int $limit): array
			{
				$out = [];
				$seen = [];
				foreach ($this->localRows as $row) {
					$email = mb_strtolower(trim((string)($row['buyerEmail'] ?? '')));
					if ($email === '' || isset($seen[$email])) { continue; }
					$seen[$email] = true;
					$out[] = $row;
					if (count($out) >= $limit) { break; }
				}
				return $out;
			}
		};
	}

	public function testSearchReturnsEmptyForShortQuery(): void
	{
		$this->cc->expects(self::never())->method('isAvailable');
		self::assertSame([], $this->svc()->search('a', 10, 'admin'));
	}

	public function testSearchDedupesByNormalizedEmailAndKeepsNewest(): void
	{
		$svc = $this->svc();
		$svc->localRows = [
			['buyerName' => 'Alice New', 'buyerEmail' => 'Alice@Example.com', 'buyerCompany' => '', 'buyerLocale' => 'de', 'source' => 'bookingcheck'],
			['buyerName' => 'Alice Old', 'buyerEmail' => 'alice@example.com', 'buyerCompany' => '', 'buyerLocale' => 'en', 'source' => 'bookingcheck'],
		];
		$this->cc->method('isAvailable')->willReturn(false);
		$res = $svc->search('ali', 10, 'admin');
		self::assertCount(1, $res);
		self::assertSame('Alice New', $res[0]['buyerName']);
		self::assertSame('de', $res[0]['buyerLocale']);
	}

	public function testSearchMergesCustomerCheckAndPrefersCcOnDuplicateEmail(): void
	{
		$svc = $this->svc();
		$svc->localRows = [
			['buyerName' => 'Local Name', 'buyerEmail' => 'person@example.com', 'buyerCompany' => '', 'buyerLocale' => 'de', 'source' => 'bookingcheck'],
		];
		$this->cc->method('isAvailable')->willReturn(true);
		$this->cc->method('search')->willReturn([
			['buyerName' => 'CC Name', 'buyerEmail' => 'person@example.com', 'buyerCompany' => 'Club', 'buyerLocale' => 'en', 'source' => 'customercheck'],
		]);
		$res = $svc->search('per', 10, 'admin');
		self::assertCount(1, $res);
		self::assertSame('CC Name', $res[0]['buyerName']);
		self::assertSame('customercheck', $res[0]['source']);
	}

	public function testSearchFallsBackWhenCustomerCheckThrows(): void
	{
		$svc = $this->svc();
		$svc->localRows = [
			['buyerName' => 'Local Name', 'buyerEmail' => 'person@example.com', 'buyerCompany' => '', 'buyerLocale' => 'de', 'source' => 'bookingcheck'],
		];
		$this->cc->method('isAvailable')->willReturn(true);
		$this->cc->method('search')->willThrowException(new \RuntimeException('boom'));
		$this->logger->expects(self::once())->method('warning');
		$res = $svc->search('per', 10, 'admin');
		self::assertCount(1, $res);
		self::assertSame('bookingcheck', $res[0]['source']);
	}
}
