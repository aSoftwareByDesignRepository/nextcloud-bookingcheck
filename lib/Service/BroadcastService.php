<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 Alexander Mäule
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BookingCheck\Service;

use OCA\BookingCheck\Db\Broadcast;
use OCA\BookingCheck\Db\BroadcastMapper;
use OCA\BookingCheck\Exception\ValidationException;
use OCP\IDBConnection;

/**
 * Attendee broadcasts — one seller-authored message fanned out to paid
 * buyers of an offering (optionally scoped to one occurrence). Emails
 * are queued, never sent inline; the broadcast row is the audit record.
 */
class BroadcastService
{
	private const MAX_RECIPIENTS = 2000;

	public function __construct(
		private readonly IDBConnection $db,
		private readonly BroadcastMapper $broadcasts,
		private readonly EmailService $email,
		private readonly LicenseService $license,
	) {
	}

	private const MAX_PER_MINUTE = 5;
	private const MAX_PER_DAY = 50;

	/**
	 * @param array{0:string,1:int}|null $occurrence [target_type,target_id] filter
	 * @param array{ref:string,name:string,size:int,mime:string,sha256:string}|null $attachment
	 *   stored attachment metadata (BroadcastAttachmentService::store), null = none
	 * @return array{broadcastId:int,recipients:int,attachment:array{name:string,size:int}|null}
	 */
	public function send(int $offeringId, ?array $occurrence, string $subject, string $bodyMd, string $sentBy, ?array $attachment = null): array
	{
		$this->license->requireFeature('broadcasts');
		$subject = trim($subject);
		$bodyMd = trim($bodyMd);
		// compromised-admin blast radius: fan-out is bounded per offering —
		// a scripted session cannot mailbomb the buyer list at machine speed
		$this->assertSendBudget($offeringId);
		$fields = [];
		if (mb_strlen($subject) < 3 || mb_strlen($subject) > 190) {
			$fields['subject'] = 'Subject must be 3–190 characters.';
		}
		if ($bodyMd === '' || mb_strlen($bodyMd) > 8000) {
			$fields['body'] = 'Message must be 1–8000 characters.';
		}
		if ($occurrence !== null) {
			if (!in_array($occurrence[0] ?? '', ['event', 'slot', 'series'], true)) {
				$fields['occurrence'] = 'Unknown occurrence type.';
			} else {
				// the occurrence must belong to THIS offering — a foreign
				// target id would silently fan out to zero recipients
				// while the audit row claims a send happened
				$table = ['event' => 'bc_event', 'slot' => 'bc_slot', 'series' => 'bc_series'][$occurrence[0]];
				$oq = $this->db->getQueryBuilder();
				$owner = $oq->select('offering_id')->from($table)
					->where($oq->expr()->eq('id',
						$oq->createNamedParameter((int)$occurrence[1])))
					->executeQuery()->fetchOne();
				if ($owner === false || (int)$owner !== $offeringId) {
					$fields['occurrence'] = 'That occurrence does not belong to this offering.';
				}
			}
		}
		if ($fields !== []) {
			throw new ValidationException($fields);
		}

		// distinct paid buyers — dedupe on email, keep first locale seen
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('o.buyer_email')->addSelect('o.buyer_locale')
			->from('bc_order', 'o')
			->where($qb->expr()->eq('o.offering_id', $qb->createNamedParameter($offeringId)))
			->andWhere($qb->expr()->eq('o.status', $qb->createNamedParameter('paid')))
			->setMaxResults(self::MAX_RECIPIENTS);
		if ($occurrence !== null) {
			$qb->innerJoin('o', 'bc_order_line', 'l', $qb->expr()->andX(
				$qb->expr()->eq('l.order_id', 'o.id'),
				$qb->expr()->eq('l.line_kind', $qb->createNamedParameter('seat')),
				$qb->expr()->eq('l.target_type', $qb->createNamedParameter($occurrence[0])),
				$qb->expr()->eq('l.target_id', $qb->createNamedParameter($occurrence[1]))
			));
		}
		$rows = $qb->executeQuery()->fetchAll();

		// Insert the audit row FIRST — queued outbox payloads carry
		// broadcast_id so the attachment sweeper can tell terminal from
		// in-flight without a second join table.
		$b = new Broadcast();
		$b->setOfferingId($offeringId);
		$b->setScope($occurrence === null ? 'all' : $occurrence[0] . ':' . $occurrence[1]);
		$b->setSubject($subject);
		$b->setBodyMd($bodyMd);
		$b->setSentBy($sentBy);
		$b->setSentAt(new \DateTimeImmutable());
		$b->setRcptCount(0);
		if ($attachment !== null) {
			$b->setAttachmentRef($attachment['ref']);
			$b->setAttachmentName($attachment['name']);
			$b->setAttachmentSize($attachment['size']);
			$b->setAttachmentSha256($attachment['sha256']);
			$b->setAttachmentPurged(0);
		}
		$this->broadcasts->insert($b);

		$extra = ['broadcast_id' => (int)$b->getId()];
		if ($attachment !== null) {
			$extra['attachment'] = [
				'ref' => $attachment['ref'],
				'name' => $attachment['name'],
				'mime' => $attachment['mime'],
			];
		}

		$sent = 0;
		$seen = [];
		foreach ($rows as $r) {
			$to = strtolower((string)$r['buyer_email']);
			if ($to === '' || isset($seen[$to])) {
				continue;
			}
			$seen[$to] = true;
			if ($this->email->queue('broadcast', $to, (string)$r['buyer_locale'],
				['subject' => $subject, 'body' => $bodyMd] + $extra)) {
				$sent++;
			}
		}

		$b->setRcptCount($sent);
		$this->broadcasts->update($b);

		return [
			'broadcastId' => (int)$b->getId(),
			'recipients' => $sent,
			'attachment' => $attachment === null ? null
				: ['name' => $attachment['name'], 'size' => $attachment['size']],
		];
	}

	/** Per-offering send caps — soft ceilings a human operator never hits. */
	private function assertSendBudget(int $offeringId): void
	{
		$qb = $this->db->getQueryBuilder();
		$recent = (int)$qb->select($qb->func()->count('id'))
			->from('bc_broadcast')
			->where($qb->expr()->eq('offering_id', $qb->createNamedParameter($offeringId)))
			->andWhere($qb->expr()->gte('sent_at',
				$qb->createNamedParameter(new \DateTimeImmutable('-1 minute'), 'datetime_immutable')))
			->executeQuery()->fetchOne();
		if ($recent >= self::MAX_PER_MINUTE) {
			throw new ValidationException(['subject' => 'Too many broadcasts — wait a minute and try again.']);
		}
		$qb = $this->db->getQueryBuilder();
		$today = (int)$qb->select($qb->func()->count('id'))
			->from('bc_broadcast')
			->where($qb->expr()->eq('offering_id', $qb->createNamedParameter($offeringId)))
			->andWhere($qb->expr()->gte('sent_at',
				$qb->createNamedParameter(new \DateTimeImmutable('-1 day'), 'datetime_immutable')))
			->executeQuery()->fetchOne();
		if ($today >= self::MAX_PER_DAY) {
			throw new ValidationException(['subject' => 'Daily broadcast limit reached for this offering.']);
		}
	}
}
