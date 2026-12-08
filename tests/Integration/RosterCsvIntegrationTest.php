<?php

declare(strict_types=1);

namespace OCA\BookingCheck\Tests\Integration;

use OCA\BookingCheck\Service\CsvExportService;
use OCA\BookingCheck\Service\OrderService;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * FM-02 — direct roster CSV: formula-injection escaping, optional
 * occurrence filter, column contract. Seeded via the real order path so
 * the line/target joins are exercised, not faked.
 */
final class RosterCsvIntegrationTest extends TestCase
{
	private IDBConnection $db;
	private OrderService $orders;
	private CsvExportService $csv;
	private array $created = ['offering' => [], 'event' => [], 'order' => []];

	protected function setUp(): void
	{
		parent::setUp();
		\OCA\BookingCheck\Tests\ProLicense::enable();
		$this->db = \OC::$server->get(IDBConnection::class);
		$this->orders = \OC::$server->get(OrderService::class);
		$this->csv = \OC::$server->get(CsvExportService::class);
	}

	protected function tearDown(): void
	{
		\OCA\BookingCheck\Tests\ProLicense::disable();
		foreach ($this->created['order'] as $id) {
			foreach (['bc_order_line' => 'order_id', 'bc_payment' => 'order_id',
				'bc_invoice' => 'order_id', 'bc_audit' => 'order_id'] as $t => $col) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete($t)->where($qb->expr()->eq($col,
					$qb->createNamedParameter($id)))->executeStatement();
			}
			$qb = $this->db->getQueryBuilder();
			$qb->delete('bc_ticket')->where($qb->expr()->in('line_id',
				$qb->createFunction('(SELECT id FROM *PREFIX*bc_order_line WHERE order_id = '
					. (int)$id . ')')))->executeStatement();
			$qb = $this->db->getQueryBuilder();
			$qb->delete('bc_order')->where($qb->expr()->eq('id',
				$qb->createNamedParameter($id)))->executeStatement();
		}
		foreach ($this->created['event'] as $id) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('bc_event')->where($qb->expr()->eq('id',
				$qb->createNamedParameter($id)))->executeStatement();
		}
		foreach ($this->created['offering'] as $id) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('bc_offering')->where($qb->expr()->eq('id',
				$qb->createNamedParameter($id)))->executeStatement();
		}
		parent::tearDown();
	}

	private function seed(int $events = 1): array
	{
		$now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
		$slug = 'icsv-' . bin2hex(random_bytes(4));
		$this->db->getQueryBuilder()->insert('bc_offering')->values([
			'type' => "'event'", 'slug' => "'$slug'", 'title' => "'CSV Event'",
			'status' => "'published'", 'price_cents' => '1000', 'currency' => "'EUR'",
			'vat_bp' => '1900', 'book_series' => '0', 'approval_required' => '0',
			'waitlist_mode' => "'allocate'", 'review_display' => '0',
			'sharing_enabled' => '1', 'sharing_scope' => "'occurrence'",
			'upload_max_mb' => '10', 'upload_quota_mb' => '100',
			'list_in_directory' => '0', 'eol_state' => "'none'",
			'created_by' => "'itest'", 'created_at' => "'$now'", 'updated_at' => "'$now'",
		])->executeStatement();
		$oid = (int)$this->db->lastInsertId('oc_bc_offering');
		$this->created['offering'][] = $oid;
		$eventIds = [];
		for ($i = 0; $i < $events; $i++) {
			$starts = (new \DateTimeImmutable('+' . (30 + $i) . ' days'))->format('Y-m-d H:i:s');
			$ends = (new \DateTimeImmutable('+' . (30 + $i) . ' days +2 hours'))->format('Y-m-d H:i:s');
			$this->db->getQueryBuilder()->insert('bc_event')->values([
				'offering_id' => (string)$oid, 'starts_at' => "'$starts'",
				'ends_at' => "'$ends'", 'capacity' => '10', 'status' => "'scheduled'",
			])->executeStatement();
			$eventIds[] = (int)$this->db->lastInsertId('oc_bc_event');
			$this->created['event'][] = end($eventIds);
		}
		return ['offering' => $oid, 'events' => $eventIds];
	}

	private function paidOrder(int $oid, int $eventId, string $name): int
	{
		$total = $this->orders->quoteAdminOrder($oid, 'event', $eventId, 1)['totalCents'];
		$idem = 'ic' . substr(hash('sha256', $name . random_bytes(6)), 0, 16);
		$r = $this->orders->createAdminOrder($oid, 'event', $eventId, 1, $name,
			strtolower(bin2hex(random_bytes(3))) . '@x.test', 'en', 'paid_manual',
			$total, false, null, $idem, 'itest');
		$id = (int)$r['order']->getId();
		if ($r['action'] === 'created') {
			$this->created['order'][] = $id;
		}
		return $id;
	}

	/** @return list<list<string>> */
	private function rows(string $csv): array
	{
		$out = [];
		$fh = fopen('php://memory', 'r+');
		fwrite($fh, $csv);
		rewind($fh);
		while (($r = fgetcsv($fh)) !== false) {
			$out[] = $r;
		}
		fclose($fh);
		return $out;
	}

	/* --------------------------------------------------------- */

	public function testRosterCsvHeaderAndBuyerRow(): void
	{
		$f = $this->seed(1);
		$this->paidOrder($f['offering'], $f['events'][0], 'Csv Buyer');
		$rows = $this->rows($this->csv->roster($f['offering']));
		self::assertSame(['ref', 'buyer_name', 'buyer_email', 'status', 'paid_at',
			'seats', 'target_type', 'target_id', 'attendee_name'], $rows[0]);
		$names = array_column(array_slice($rows, 1), 1);
		self::assertContains('Csv Buyer', $names);
	}

	public function testFormulaLeadingBuyerNameIsEscaped(): void
	{
		$f = $this->seed(1);
		$this->paidOrder($f['offering'], $f['events'][0], '=cmd|calc');
		$csv = $this->csv->roster($f['offering']);
		// raw stream check: the apostrophe prefix must sit BEFORE the quote
		// of the cell so Excel never parses it as a formula
		self::assertStringContainsString("'=cmd|calc", $csv);
		// and as parsed CSV the cell is the neutralized literal
		$names = array_column(array_slice($this->rows($csv), 1), 1);
		self::assertContains("'=cmd|calc", $names);
	}

	public function testOccurrenceFilterScopesRowsToThatEvent(): void
	{
		$f = $this->seed(2);
		$this->paidOrder($f['offering'], $f['events'][0], 'Event One Buyer');
		$this->paidOrder($f['offering'], $f['events'][1], 'Event Two Buyer');

		$all = $this->rows($this->csv->roster($f['offering']));
		self::assertCount(3, $all); // header + 2 buyers

		$e1 = $this->rows($this->csv->roster($f['offering'], 'event', $f['events'][0]));
		$names = array_column(array_slice($e1, 1), 1);
		self::assertContains('Event One Buyer', $names);
		self::assertNotContains('Event Two Buyer', $names);

		$e2 = $this->rows($this->csv->roster($f['offering'], 'event', $f['events'][1]));
		$names2 = array_column(array_slice($e2, 1), 1);
		self::assertContains('Event Two Buyer', $names2);
		self::assertNotContains('Event One Buyer', $names2);
	}

	public function testWrongTargetTypeYieldsHeaderOnly(): void
	{
		$f = $this->seed(1);
		$this->paidOrder($f['offering'], $f['events'][0], 'Typed Buyer');
		// the event id does not exist in bc_slot — empty result, header only
		$rows = $this->rows($this->csv->roster($f['offering'], 'slot', $f['events'][0]));
		self::assertCount(1, $rows);
	}
}
