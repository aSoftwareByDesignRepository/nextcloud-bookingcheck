<?php

declare(strict_types=1);

namespace OCA\BookingCheck\Tests\Unit\Service;

use OCA\BookingCheck\Service\CustomerCheckContactLookupService;
use OCA\BookingCheck\Service\LicenseService;
use OCP\App\IAppManager;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

final class CustomerCheckContactLookupServiceTest extends TestCase
{
	private IAppManager&MockObject $apps;
	private LicenseService&MockObject $license;

	protected function setUp(): void
	{
		$this->apps = $this->createMock(IAppManager::class);
		$this->license = $this->createMock(LicenseService::class);
	}

	private function svc(): CustomerCheckContactLookupService
	{
		return new CustomerCheckContactLookupService($this->apps, $this->license, $this->createMock(LoggerInterface::class));
	}

	public function testIsAvailableRequiresAppAndFeature(): void
	{
		$this->apps->method('isEnabledForUser')->with('customercheck')->willReturn(false);
		$this->license->method('hasFeature')->with('customercheck_sync')->willReturn(true);
		self::assertFalse($this->svc()->isAvailable());
	}

	public function testMapRowsAllowlistAndDropsInvalid(): void
	{
		$this->apps->method('isEnabledForUser')->willReturn(false);
		$this->license->method('hasFeature')->willReturn(false);
		$svc = $this->svc();
		$rows = $svc->mapRows([
			['name' => 'Alice', 'email' => 'a@example.com', 'companyName' => 'Club', 'phone' => '123', 'locale' => 'de', 'secret' => 'x'],
			['name' => '', 'email' => ''],
			['name' => 'No Email', 'email' => ''],
			'bad',
		]);
		self::assertCount(1, $rows);
		self::assertSame([
			'buyerName' => 'Alice',
			'buyerEmail' => 'a@example.com',
			'buyerCompany' => 'Club',
			'buyerLocale' => 'de',
			'source' => 'customercheck',
		], $rows[0]);
		self::assertArrayNotHasKey('secret', $rows[0]);
	}
}
