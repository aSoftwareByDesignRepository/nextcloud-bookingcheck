<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 Alexander Mäule
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BookingCheck\Service;

use OCA\BookingCheck\Exception\ValidationException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IAppData;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IDBConnection;

/**
 * FM-03 — one small attachment on an attendee broadcast.
 *
 * Storage: appdata `broadcast-attachments/{random-ref}` — the ref is the
 * only handle; the user filename never reaches disk. Validation reuses
 * the app's upload gate (UploadGateService::inspect — sniff + allowlist +
 * macro + safeName) plus the ICAP hook (AvScanService::scan); this service
 * only narrows policy (PDF/JPG/PNG, 5 MB) and owns lifecycle cleanup.
 *
 * Lifecycle: a ref is orphaned the moment its broadcast's outbox rows are
 * all terminal (sent/dead) — swept eagerly — and unconditionally after
 * 30 days (TTL backstop for lost/dead-lettered rows). No public download
 * route exists; the mailer is the only consumer.
 */
class BroadcastAttachmentService
{
	private const MAX_BYTES = 5 * 1024 * 1024;
	private const TTL_DAYS = 30;
	private const ALLOWED_EXT = ['pdf', 'jpg', 'jpeg', 'png'];

	public function __construct(
		private readonly IDBConnection $db,
		private readonly IAppData $appData,
		private readonly UploadGateService $gate,
		private readonly AvScanService $av,
	) {
	}

	/**
	 * Validate + persist an uploaded attachment.
	 * @param array<string,mixed> $file $_FILES-shaped upload
	 * @return array{ref:string,name:string,size:int,mime:string,sha256:string}
	 */
	public function store(array $file): array
	{
		// multi-file `attachment[]` uploads arrive with array fields —
		// the contract is exactly one file
		if (is_array($file['name'] ?? null)) {
			throw new ValidationException(['attachment' => 'Upload one file only.']);
		}
		$size = (int)($file['size'] ?? 0);
		if ($size <= 0 || $size > self::MAX_BYTES) {
			// 5 MB policy cap (hard ceiling is 10; see NFR) — checked before
			// the gate so an oversize file never even hits the sniffer
			throw new ValidationException(['attachment' => 'File is too large (max 5 MB).']);
		}
		try {
			$inspected = $this->gate->inspect($file);
		} catch (ValidationException $e) {
			// the gate keys its errors 'file' — our wire field is 'attachment'
			$first = (string)array_values($e->getFields())[0];
			throw new ValidationException(['attachment' => $first]);
		}
		$ext = strtolower(pathinfo($inspected['name'], PATHINFO_EXTENSION));
		if (!in_array($ext, self::ALLOWED_EXT, true)) {
			throw new ValidationException(['attachment' => 'This file type is not supported (PDF, JPG or PNG only).']);
		}
		$mime = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
			'png' => 'image/png'][$ext];
		$verdict = $this->av->scan((string)$file['tmp_name'], $mime);
		if ($verdict === 'infected' || $verdict === 'unscanned') {
			// fail-closed: a dead AV daemon must not silently disable scanning
			throw new ValidationException(['attachment' => 'The file could not be scanned — try again later.']);
		}

		$ref = bin2hex(random_bytes(16));
		$bytes = file_get_contents((string)$file['tmp_name']);
		if ($bytes === false) {
			throw new ValidationException(['attachment' => 'Cannot read upload.']);
		}
		try {
			$this->dir()->newFile($ref, $bytes);
		} catch (\Throwable) {
			throw new \RuntimeException('Could not store the attachment.');
		}
		return [
			'ref' => $ref,
			// display name — header-safe (gate already stripped controls;
			// CR/LF removed again for mail-header use)
			'name' => str_replace(["\r", "\n"], '_', $inspected['name']),
			'size' => $size,
			'mime' => $mime,
			'sha256' => hash('sha256', $bytes),
		];
	}

	/** Raw bytes + safe display name for the mailer. Null when purged. */
	public function read(string $ref): ?array
	{
		if (!preg_match('/^[0-9a-f]{32}$/', $ref)) {
			return null;
		}
		try {
			$f = $this->dir()->getFile($ref);
			return ['bytes' => $f->getContent(), 'name' => $f->getName()];
		} catch (\Throwable) {
			return null;
		}
	}

	public function delete(string $ref): void
	{
		if (!preg_match('/^[0-9a-f]{32}$/', $ref)) {
			return;
		}
		try {
			$this->dir()->getFile($ref)->delete();
		} catch (\Throwable) {
			// best-effort: already gone — delete is idempotent cleanup
			return;
		}
	}

	/**
	 * Purge refs whose broadcast's outbox rows are all terminal
	 * (sent/dead). Called after sends and from the daily retention job.
	 * @return int files removed
	 */
	public function purgeTerminal(): int
	{
		$removed = 0;
		foreach ($this->pendingBroadcasts() as $row) {
			$id = (int)$row['id'];
			$qb = $this->db->getQueryBuilder();
			$open = (int)$qb->select($qb->func()->count('id'))
				->from('bc_email')
				->where($qb->expr()->in('status',
					$qb->createNamedParameter(['pending', 'sending'], IQueryBuilder::PARAM_STR_ARRAY)))
				// `broadcast_id` may be the payload's last key (no attachment
				// on old rows) — bound the id by `,` OR `}` so `12` never
				// prefix-matches `123`
				->andWhere($qb->expr()->orX(
					$qb->expr()->like('payload_json',
						$qb->createNamedParameter('%"broadcast_id":' . $id . ',%')),
					$qb->expr()->like('payload_json',
						$qb->createNamedParameter('%"broadcast_id":' . $id . '}%'))))
				->executeQuery()->fetchOne();
			if ($open === 0) {
				$this->delete((string)$row['attachment_ref']);
				$this->markPurged($id);
				$removed++;
			}
		}
		return $removed;
	}

	/** TTL backstop — files outlive their mails by at most 30 days. */
	public function purgeExpired(?\DateTimeImmutable $now = null): int
	{
		$cutoff = ($now ?? new \DateTimeImmutable())->modify('-' . self::TTL_DAYS . ' days');
		$removed = 0;
		foreach ($this->pendingBroadcasts() as $row) {
			if (strtotime((string)$row['sent_at']) >= $cutoff->getTimestamp()) {
				continue;
			}
			$this->delete((string)$row['attachment_ref']);
			$this->markPurged((int)$row['id']);
			$removed++;
		}
		return $removed;
	}

	/** @return list<array<string,mixed>> */
	private function pendingBroadcasts(): array
	{
		$qb = $this->db->getQueryBuilder();
		return $qb->select('id', 'attachment_ref', 'sent_at')
			->from('bc_broadcast')
			->where($qb->expr()->isNotNull('attachment_ref'))
			->andWhere($qb->expr()->eq('attachment_purged', $qb->createNamedParameter(0)))
			->executeQuery()->fetchAll();
	}

	private function markPurged(int $broadcastId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update('bc_broadcast')
			->set('attachment_purged', $qb->createNamedParameter(1))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($broadcastId)))
			->executeStatement();
	}

	private function dir(): ISimpleFolder
	{
		try {
			return $this->appData->getFolder('broadcast-attachments');
		} catch (\Throwable) {
			return $this->appData->newFolder('broadcast-attachments');
		}
	}
}
