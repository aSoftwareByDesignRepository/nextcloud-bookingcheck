<?php

declare(strict_types=1);

namespace OCA\BookingCheck\Tests\Integration;

use OCA\BookingCheck\Exception\NotFoundException;
use OCA\BookingCheck\Exception\ValidationException;
use OCA\BookingCheck\Service\OrderService;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * FM-01 — desk entry (admin manual booking) on the real DB + services.
 * Fixture style mirrors OrderFlowIntegrationTest: seed per-test, discover
 * ids, sweep in tearDown. Covers the spec testability map: settled vs
 * receivable vs free, confirmation opt-in (D-02/D-05), uniform-404 for
 * foreign targets (MOM-01), the amount echo (MOM-02), idempotent replay,
 * and counter/audit/queue side effects.
 */
final class AdminManualOrderIntegrationTest extends TestCase
{
	private IDBConnection $db;
	private OrderService $orders;
	private array $created = ['offering' => [], 'event' => [], 'order' => []];

	protected function setUp(): void
	{
		parent::setUp();
		\OCA\BookingCheck\Tests\ProLicense::enable();
		$this->db = \OC::$server->get(IDBConnection::class);
		$this->orders = \OC::$server->get(OrderService::class);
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
		}
		foreach ($this->created['order'] as $id) {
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
		// queued confirmations the tests minted
		$qb = $this->db->getQueryBuilder();
		$qb->delete('bc_email')->where($qb->expr()->eq('kind',
			$qb->createNamedParameter('order_confirmed')))
			->andWhere($qb->expr()->like('to_email',
				$qb->createNamedParameter('manual-%@x.test')))->executeStatement();
		parent::tearDown();
	}

	private function seedOffering(int $capacity = 5, array $over = []): array
	{
		$now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
		$slug = 'iman-' . bin2hex(random_bytes(4));
		$this->db->getQueryBuilder()->insert('bc_offering')->values([
			'type' => "'event'", 'slug' => "'$slug'", 'title' => "'Manual Entry'",
			'status' => "'" . ($over['status'] ?? 'published') . "'",
			'price_cents' => (string)($over['price_cents'] ?? 2500),
			'currency' => "'EUR'", 'vat_bp' => '1900', 'book_series' => '0',
			'approval_required' => '0', 'waitlist_mode' => "'allocate'",
			'review_display' => '0', 'sharing_enabled' => '1',
			'sharing_scope' => "'occurrence'", 'upload_max_mb' => '10',
			'upload_quota_mb' => '100', 'list_in_directory' => '0',
			'eol_state' => "'none'", 'invoice_pay' => (string)($over['invoice_pay'] ?? 0),
			'created_by' => "'itest'", 'created_at' => "'$now'", 'updated_at' => "'$now'",
		])->executeStatement();
		$offeringId = (int)$this->db->lastInsertId('oc_bc_offering');
		$this->created['offering'][] = $offeringId;
		$starts = (new \DateTimeImmutable('+30 days'))->format('Y-m-d H:i:s');
		$ends = (new \DateTimeImmutable('+30 days +2 hours'))->format('Y-m-d H:i:s');
		$this->db->getQueryBuilder()->insert('bc_event')->values([
			'offering_id' => (string)$offeringId, 'starts_at' => "'$starts'",
			'ends_at' => "'$ends'", 'capacity' => (string)$capacity, 'status' => "'scheduled'",
		])->executeStatement();
		$eventId = (int)$this->db->lastInsertId('oc_bc_event');
		$this->created['event'][] = $eventId;
		return ['offering' => $offeringId, 'event' => $eventId];
	}

	private function idem(string $tag): string
	{
		return 'im' . substr(hash('sha256', $tag . microtime(true) . random_bytes(4)), 0, 16);
	}

	/** Quote first — the way the real client learns the echo value. */
	private function quote(int $offeringId, int $eventId, int $seats): int
	{
		return $this->orders->quoteAdminOrder($offeringId, 'event', $eventId, $seats)['totalCents'];
	}

	private function create(int $offeringId, int $eventId, int $seats, int $amount,
		string $idem, string $mode = 'paid_manual', bool $send = false,
		string $email = 'manual-desk@x.test', string $note = ''): array
	{
		$r = $this->orders->createAdminOrder($offeringId, 'event', $eventId, $seats,
			'Walkin Tester', $email, 'en', $mode, $amount, $send,
			$note === '' ? null : $note, $idem, 'itest-admin');
		if ($r['action'] === 'created') {
			$this->created['order'][] = (int)$r['order']->getId();
		}
		return $r;
	}

	private function eventCounters(int $eventId): array
	{
		$qb = $this->db->getQueryBuilder();
		$row = $qb->select('capacity', 'sold', 'held')->from('bc_event')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($eventId)))
			->executeQuery()->fetch();
		return ['capacity' => (int)$row['capacity'], 'sold' => (int)$row['sold'], 'held' => (int)$row['held']];
	}

	private function paymentFor(int $orderId): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$row = $qb->select('provider', 'status', 'amount_cents')->from('bc_payment')
			->where($qb->expr()->eq('order_id', $qb->createNamedParameter($orderId)))
			->executeQuery()->fetch();
		return $row === false ? null : $row;
	}

	private function confirmationCount(string $to): int
	{
		$qb = $this->db->getQueryBuilder();
		return (int)$qb->select($qb->func()->count('id'))->from('bc_email')
			->where($qb->expr()->eq('kind', $qb->createNamedParameter('order_confirmed')))
			->andWhere($qb->expr()->eq('to_email', $qb->createNamedParameter($to)))
			->executeQuery()->fetchOne();
	}

	private function auditActions(int $orderId): array
	{
		$qb = $this->db->getQueryBuilder();
		$rows = $qb->select('action')->from('bc_audit')
			->where($qb->expr()->eq('order_id', $qb->createNamedParameter($orderId)))
			->executeQuery()->fetchAll();
		return array_map(static fn (array $r): string => (string)$r['action'], $rows);
	}

	/* ------------------------------------------------ tests ------- */

	public function testPaidManualOrderIsSettledWithSeatsAndAudit(): void
	{
		$f = $this->seedOffering(5, ['price_cents' => 2500]);
		$amount = $this->quote($f['offering'], $f['event'], 2);
		$r = $this->create($f['offering'], $f['event'], 2, $amount, $this->idem('paid'));

		self::assertSame('created', $r['action']);
		$o = $r['order'];
		self::assertSame('paid', $o->getStatus());
		self::assertSame($amount, $o->getAmountCents());
		self::assertSame('manual_admin', $o->getPayMethod());
		self::assertSame(0, $o->getRemainderCents());

		$c = $this->eventCounters($f['event']);
		self::assertSame(2, $c['sold']);
		self::assertSame(0, $c['held']);

		$pay = $this->paymentFor((int)$o->getId());
		self::assertSame('manual_admin', $pay['provider']);
		self::assertSame('paid', $pay['status']);
		self::assertSame($amount, (int)$pay['amount_cents']);

		self::assertContains('order.created.manual', $this->auditActions((int)$o->getId()));
	}

	public function testConfirmationOptInIsHonoredWhenEmailPresent(): void
	{
		$f = $this->seedOffering(5);
		$amount = $this->quote($f['offering'], $f['event'], 1);
		$to = 'manual-optin@x.test';
		$r = $this->create($f['offering'], $f['event'], 1, $amount, $this->idem('mail'),
			'paid_manual', true, $to);
		self::assertSame(1, $this->confirmationCount($to));
	}

	public function testNoConfirmationWhenNotRequestedEvenWithEmail(): void
	{
		// AC-FM01-05b — the pre-D-05 code mailed unconditionally.
		$f = $this->seedOffering(5);
		$amount = $this->quote($f['offering'], $f['event'], 1);
		$to = 'manual-silent@x.test';
		$this->create($f['offering'], $f['event'], 1, $amount, $this->idem('quiet'),
			'paid_manual', false, $to);
		self::assertSame(0, $this->confirmationCount($to));
	}

	public function testNoConfirmationWhenSendOnButEmailEmpty(): void
	{
		$f = $this->seedOffering(5);
		$amount = $this->quote($f['offering'], $f['event'], 1);
		$r = $this->create($f['offering'], $f['event'], 1, $amount, $this->idem('nomail'),
			'paid_manual', true, '');
		self::assertSame('created', $r['action']);
		self::assertSame(0, $this->confirmationCount(''));
	}

	public function testForeignTargetCollapsesToNotFound(): void
	{
		$a = $this->seedOffering(5);
		$b = $this->seedOffering(5);
		$this->expectException(NotFoundException::class);
		// offering A's id + event owned by B — existence oracle dies at 404
		$this->create($a['offering'], $b['event'], 1, 2500, $this->idem('foreign'));
	}

	public function testAmountMismatchIsRejected(): void
	{
		$f = $this->seedOffering(5, ['price_cents' => 2500]);
		try {
			$this->create($f['offering'], $f['event'], 1, 9999, $this->idem('amount'));
			self::fail('mismatched echo must be rejected');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('amount_confirmed_cents', $e->getFields());
		}
		// nothing was written
		$c = $this->eventCounters($f['event']);
		self::assertSame(0, $c['sold']);
	}

	public function testIdempotentReplayReturnsSameOrderOnce(): void
	{
		$f = $this->seedOffering(5);
		$amount = $this->quote($f['offering'], $f['event'], 2);
		$idem = $this->idem('replay');
		$first = $this->create($f['offering'], $f['event'], 2, $amount, $idem);
		$second = $this->orders->createAdminOrder($f['offering'], 'event', $f['event'], 2,
			'Walkin Tester', 'manual-desk@x.test', 'en', 'paid_manual', $amount, false,
			null, $idem, 'itest-admin');
		self::assertSame('idempotent-replay', $second['action']);
		self::assertSame((int)$first['order']->getId(), (int)$second['order']->getId());
		// seats counted once — the replay must not double-book
		self::assertSame(2, $this->eventCounters($f['event'])['sold']);
	}

	public function testManualOrderCanBeCancelledWithoutResurrection(): void
	{
		$f = $this->seedOffering(5, ['price_cents' => 2500]);
		$amount = $this->quote($f['offering'], $f['event'], 2);
		$r = $this->create($f['offering'], $f['event'], 2, $amount, $this->idem('cancel'));
		$orderId = (int)$r['order']->getId();

		$this->orders->transitionToCancelled($orderId, 'itest-admin');

		$qb = $this->db->getQueryBuilder();
		$status = $qb->select('status')->from('bc_order')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($orderId)))
			->executeQuery()->fetchOne();
		self::assertSame('cancelled', $status);
		self::assertSame(0, $this->eventCounters($f['event'])['sold']);
		self::assertContains('order.cancelled', $this->auditActions($orderId));

		// Repeating the correction is an idempotent no-op, not a resurrection.
		$this->orders->transitionToCancelled($orderId, 'itest-admin');
		$qb = $this->db->getQueryBuilder();
		self::assertSame('cancelled', $qb->select('status')->from('bc_order')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($orderId)))
			->executeQuery()->fetchOne());
		self::assertSame(0, $this->eventCounters($f['event'])['sold']);
	}

	public function testInvoiceOpenCreatesOpenReceivable(): void
	{
		$f = $this->seedOffering(5, ['price_cents' => 3000, 'invoice_pay' => 1]);
		$amount = $this->quote($f['offering'], $f['event'], 1);
		$r = $this->create($f['offering'], $f['event'], 1, $amount, $this->idem('inv'),
			'invoice_open');
		$o = $r['order'];
		self::assertSame('invoice', $o->getPayMethod());
		self::assertSame($amount, $o->getRemainderCents());
		$pay = $this->paymentFor((int)$o->getId());
		self::assertSame('invoice', $pay['provider']);
		self::assertSame('open', $pay['status']);
	}

	public function testInvoiceOpenRejectedWhenOfferingDisallows(): void
	{
		$f = $this->seedOffering(5, ['price_cents' => 3000, 'invoice_pay' => 0]);
		$amount = $this->quote($f['offering'], $f['event'], 1);
		$this->expectException(ValidationException::class);
		$this->create($f['offering'], $f['event'], 1, $amount, $this->idem('invd'),
			'invoice_open');
	}

	public function testFreeRejectedOnNonZeroTotal(): void
	{
		$f = $this->seedOffering(5, ['price_cents' => 2500]);
		$amount = $this->quote($f['offering'], $f['event'], 1);
		$this->expectException(ValidationException::class);
		$this->create($f['offering'], $f['event'], 1, $amount, $this->idem('free'), 'free');
	}

	public function testFreeAllowedOnZeroTotal(): void
	{
		$f = $this->seedOffering(5, ['price_cents' => 0]);
		$amount = $this->quote($f['offering'], $f['event'], 1);
		self::assertSame(0, $amount);
		$r = $this->create($f['offering'], $f['event'], 1, $amount, $this->idem('free0'), 'free');
		self::assertSame('paid', $r['order']->getStatus());
		self::assertSame(0, (int)$r['order']->getAmountCents());
		self::assertNull($this->paymentFor((int)$r['order']->getId()));
	}

	public function testBuyerNameBoundsMatchExistingValidation(): void
	{
		$f = $this->seedOffering(5);
		$amount = $this->quote($f['offering'], $f['event'], 1);
		try {
			$this->orders->createAdminOrder($f['offering'], 'event', $f['event'], 1,
				'x', '', 'en', 'paid_manual', $amount, false, null, $this->idem('nm'), 'itest-admin');
			self::fail('one-char name must fail');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('buyer_name', $e->getFields());
		}
	}

	public function testDraftOfferingIsNotBookable(): void
	{
		$f = $this->seedOffering(5, ['status' => 'draft']);
		$amount = 2500;
		$this->expectException(NotFoundException::class);
		$this->create($f['offering'], $f['event'], 1, $amount, $this->idem('draft'));
	}
}
