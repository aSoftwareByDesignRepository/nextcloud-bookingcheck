<?php

declare(strict_types=1);

namespace OCA\BookingCheck\Tests\Integration;

use OCA\BookingCheck\Service\BroadcastAttachmentService;
use OCA\BookingCheck\Service\BroadcastService;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * FM-03 end-to-end: attachment → broadcast row → outbox payload →
 * appdata lifecycle (terminal sweep + 30-day TTL). Real DB, real
 * appdata — fixtures cleaned in tearDown.
 */
final class BroadcastAttachmentIntegrationTest extends TestCase
{
	private IDBConnection $db;
	private BroadcastService $broadcasts;
	private BroadcastAttachmentService $attachments;
	private array $offeringIds = [];
	private array $orderIds = [];
	private array $broadcastIds = [];
	private array $refs = []; // appdata files we stored — always deleted

	protected function setUp(): void
	{
		parent::setUp();
		\OCA\BookingCheck\Tests\ProLicense::enable(); // broadcasts are Pro-gated
		$this->db = \OC::$server->get(IDBConnection::class);
		$this->broadcasts = \OC::$server->get(BroadcastService::class);
		$this->attachments = \OC::$server->get(BroadcastAttachmentService::class);
	}

	protected function tearDown(): void
	{
		foreach ($this->refs as $ref) {
			$this->attachments->delete($ref);
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete('bc_email')->where($qb->expr()->eq('kind',
			$qb->createNamedParameter('broadcast')))
			->andWhere($qb->expr()->like('to_email',
				$qb->createNamedParameter('bcast-%@x.test')))->executeStatement();
		foreach (['bc_broadcast' => $this->broadcastIds,
			'bc_order' => $this->orderIds,
			'bc_offering' => $this->offeringIds] as $table => $ids) {
			foreach ($ids as $id) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('id',
					$qb->createNamedParameter($id)))->executeStatement();
			}
		}
		\OCA\BookingCheck\Tests\ProLicense::disable();
		parent::tearDown();
	}

	private function seedOfferingWithBuyer(): int
	{
		$now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
		$slug = 'ibca-' . bin2hex(random_bytes(4));
		$this->db->getQueryBuilder()->insert('bc_offering')->values([
			'type' => "'event'", 'slug' => "'$slug'", 'title' => "'Broadcast Att'",
			'status' => "'published'", 'price_cents' => '2500',
			'currency' => "'EUR'", 'vat_bp' => '1900', 'book_series' => '0',
			'approval_required' => '0', 'waitlist_mode' => "'allocate'",
			'review_display' => '0', 'sharing_enabled' => '1',
			'sharing_scope' => "'occurrence'", 'upload_max_mb' => '10',
			'upload_quota_mb' => '100', 'list_in_directory' => '0',
			'eol_state' => "'none'", 'invoice_pay' => '0',
			'created_by' => "'itest'", 'created_at' => "'$now'", 'updated_at' => "'$now'",
		])->executeStatement();
		$offeringId = (int)$this->db->lastInsertId('oc_bc_offering');
		$this->offeringIds[] = $offeringId;

		$this->db->getQueryBuilder()->insert('bc_order')->values([
			'ref' => "'IBCA" . bin2hex(random_bytes(4)) . "'",
			'offering_id' => (string)$offeringId,
			'buyer_name' => "'Broad Buyer'",
			'buyer_email' => "'bcast-" . bin2hex(random_bytes(3)) . "@x.test'",
			'buyer_locale' => "'en'",
			'vies_status' => "'none'", 'reverse_charge' => '0',
			'amount_cents' => '2500', 'currency' => "'EUR'",
			'status' => "'paid'",
			'idem_token' => "'" . bin2hex(random_bytes(8)) . "'",
			'manage_token_hash' => "'" . hash('sha256', 'x') . "'",
			'is_test' => '0', 'discount_cents' => '0', 'promo_cents' => '0',
			'created_at' => "'$now'",
		])->executeStatement();
		$this->orderIds[] = (int)$this->db->lastInsertId('oc_bc_order');
		return $offeringId;
	}

	private function storePdf(string $name = 'briefing.pdf'): array
	{
		$tmp = tempnam(sys_get_temp_dir(), 'bcka-');
		file_put_contents($tmp, "%PDF-1.4 broadcast-attachment-body");
		$meta = $this->attachments->store(['name' => $name, 'tmp_name' => $tmp,
			'size' => filesize($tmp), 'type' => 'application/pdf',
			'error' => UPLOAD_ERR_OK]);
		@unlink($tmp);
		$this->refs[] = $meta['ref'];
		return $meta;
	}

	private function broadcastRow(int $id): array
	{
		$qb = $this->db->getQueryBuilder();
		return (array)$qb->select('attachment_ref', 'attachment_name', 'attachment_size',
			'attachment_sha256', 'attachment_purged', 'rcpt_count')
			->from('bc_broadcast')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
			->executeQuery()->fetch();
	}

	public function testSendWithAttachmentPersistsMetadataAndPayload(): void
	{
		$offeringId = $this->seedOfferingWithBuyer();
		$meta = $this->storePdf();
		$r = $this->broadcasts->send($offeringId, null,
			'Update: room moved', 'Please note the new room.', 'itest-admin', $meta);
		$this->broadcastIds[] = $r['broadcastId'];

		self::assertSame(1, $r['recipients']);
		self::assertSame(['name' => 'briefing.pdf',
			'size' => $meta['size']], $r['attachment']);

		$row = $this->broadcastRow($r['broadcastId']);
		self::assertSame($meta['ref'], $row['attachment_ref']);
		self::assertSame('briefing.pdf', $row['attachment_name']);
		self::assertSame($meta['sha256'], $row['attachment_sha256']);
		self::assertSame(0, (int)$row['attachment_purged']);

		// outbox payload carries broadcast_id + attachment for the mailer
		$qb = $this->db->getQueryBuilder();
		$payload = $qb->select('payload_json')->from('bc_email')
			->where($qb->expr()->eq('kind', $qb->createNamedParameter('broadcast')))
			->andWhere($qb->expr()->like('to_email',
				$qb->createNamedParameter('bcast-%@x.test')))
			->executeQuery()->fetchOne();
		$p = json_decode((string)$payload, true);
		self::assertSame($r['broadcastId'], $p['broadcast_id']);
		self::assertSame($meta['ref'], $p['attachment']['ref']);
		self::assertSame('application/pdf', $p['attachment']['mime']);

		// bytes actually readable for the mailer
		$stored = $this->attachments->read($meta['ref']);
		self::assertNotNull($stored);
		self::assertSame('%PDF-1.4 broadcast-attachment-body', $stored['bytes']);
	}

	public function testSendWithoutAttachmentUnchanged(): void
	{
		$offeringId = $this->seedOfferingWithBuyer();
		$r = $this->broadcasts->send($offeringId, null,
			'Plain broadcast', 'No file today.', 'itest-admin');
		$this->broadcastIds[] = $r['broadcastId'];
		self::assertSame(1, $r['recipients']);
		self::assertNull($r['attachment']);
		$row = $this->broadcastRow($r['broadcastId']);
		self::assertNull($row['attachment_ref']);
		self::assertNull($row['attachment_name']);
	}

	public function testTerminalSweepDeletesFile(): void
	{
		$offeringId = $this->seedOfferingWithBuyer();
		$meta = $this->storePdf();
		$r = $this->broadcasts->send($offeringId, null,
			'Terminal sweep test', 'Body.', 'itest-admin', $meta);
		$this->broadcastIds[] = $r['broadcastId'];

		// still in-flight → sweep must keep the file
		self::assertSame(0, $this->attachments->purgeTerminal());
		self::assertNotNull($this->attachments->read($meta['ref']));

		// mark the broadcast's outbox rows terminal, then sweep
		$qb = $this->db->getQueryBuilder();
		$qb->update('bc_email')->set('status', $qb->createNamedParameter('sent'))
			->where($qb->expr()->like('to_email',
				$qb->createNamedParameter('bcast-%@x.test')))
			->andWhere($qb->expr()->like('payload_json',
				$qb->createNamedParameter('%"broadcast_id":' . $r['broadcastId'] . ',%')))
			->executeStatement();

		self::assertSame(1, $this->attachments->purgeTerminal());
		self::assertNull($this->attachments->read($meta['ref']));
		self::assertSame(1, (int)$this->broadcastRow($r['broadcastId'])['attachment_purged']);

		// idempotent — second sweep is a no-op
		self::assertSame(0, $this->attachments->purgeTerminal());
	}

	public function testTtlBackstopPurgesOldFiles(): void
	{
		$offeringId = $this->seedOfferingWithBuyer();
		$meta = $this->storePdf();
		$r = $this->broadcasts->send($offeringId, null,
			'TTL test', 'Body.', 'itest-admin', $meta);
		$this->broadcastIds[] = $r['broadcastId'];

		// a 31-day-old broadcast — outbox rows may still be 'pending'
		// (lost rows); the TTL must purge regardless
		$old = (new \DateTimeImmutable('-31 days'))->format('Y-m-d H:i:s');
		$qb = $this->db->getQueryBuilder();
		$qb->update('bc_broadcast')->set('sent_at', $qb->createNamedParameter($old))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($r['broadcastId'])))
			->executeStatement();

		self::assertSame(1, $this->attachments->purgeExpired());
		self::assertNull($this->attachments->read($meta['ref']));
		self::assertSame(1, (int)$this->broadcastRow($r['broadcastId'])['attachment_purged']);
	}

	public function testPerOfferingSendBudgetEnforced(): void
	{
		// MOM-07 — compromised-admin blast radius cap: 5/min per offering
		$offeringId = $this->seedOfferingWithBuyer();
		$now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
		for ($i = 0; $i < 5; $i++) {
			$this->db->getQueryBuilder()->insert('bc_broadcast')->values([
				'offering_id' => (string)$offeringId, 'scope' => "'all'",
				'subject' => "'seed $i'", 'body_md' => "'b'",
				'sent_by' => "'itest'", 'sent_at' => "'$now'", 'rcpt_count' => '0',
			])->executeStatement();
			$this->broadcastIds[] = (int)$this->db->lastInsertId('oc_bc_broadcast');
		}
		try {
			$this->broadcasts->send($offeringId, null,
				'Sixth broadcast', 'Must be refused.', 'itest-admin');
			self::fail('send over minute cap accepted');
		} catch (\OCA\BookingCheck\Exception\ValidationException $e) {
			self::assertStringContainsString('Too many',
				(string)array_values($e->getFields())[0]);
		}
		// no broadcast row was written for the refused send
		$qb = $this->db->getQueryBuilder();
		$n = (int)$qb->select($qb->func()->count('id'))->from('bc_broadcast')
			->where($qb->expr()->eq('subject', $qb->createNamedParameter('Sixth broadcast')))
			->executeQuery()->fetchOne();
		self::assertSame(0, $n);
	}

	public function testFreshFileSurvivesTtlSweep(): void
	{
		$offeringId = $this->seedOfferingWithBuyer();
		$meta = $this->storePdf();
		$r = $this->broadcasts->send($offeringId, null,
			'Fresh attachment', 'Body.', 'itest-admin', $meta);
		$this->broadcastIds[] = $r['broadcastId'];
		self::assertSame(0, $this->attachments->purgeExpired());
		self::assertNotNull($this->attachments->read($meta['ref']));
	}
}
