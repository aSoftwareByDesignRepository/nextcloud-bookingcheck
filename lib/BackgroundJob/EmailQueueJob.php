<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 Alexander Mäule
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BookingCheck\BackgroundJob;

use OCA\BookingCheck\Db\EmailOutboxMapper;
use OCA\BookingCheck\Service\MailRenderer;
use OCA\BookingCheck\Service\UpgradeBackupService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Mail\IMailer;
use Psr\Log\LoggerInterface;

class EmailQueueJob extends TimedJob
{
	public function __construct(
		ITimeFactory $time,
		private readonly EmailOutboxMapper $outbox,
		private readonly MailRenderer $renderer,
		private readonly IMailer $mailer,
		private readonly LoggerInterface $logger,
		private readonly ILockingProvider $locking,
		private readonly \OCA\BookingCheck\Service\BroadcastAttachmentService $attachments,
	) {
		parent::__construct($time);
		$this->setInterval(60);
	}

	protected function run($argument): void
	{
		// Shared lock on the upgrade-backup key: a restore holds it
		// exclusively (UpgradeBackupService::runExclusive) — app-table
		// scans/writes must not interleave with a mid-restore
		// truncate+reinsert. A skip is not a failure: TimedJobs re-run
		// on their interval.
		try {
			$this->locking->acquireLock(
				UpgradeBackupService::LOCK_KEY,
				ILockingProvider::LOCK_SHARED,
				'BookingCheck email queue',
			);
		} catch (LockedException) {
			$this->logger->info('BookingCheck: skipping email queue — upgrade backup/restore in progress');
			return;
		}
		try {
			$this->doRun($argument);
		} finally {
			$this->locking->releaseLock(UpgradeBackupService::LOCK_KEY, ILockingProvider::LOCK_SHARED);
		}
	}

	private function doRun($argument): void
	{
		$lease = new \DateTimeImmutable('+15 minutes');
		foreach ($this->outbox->dueBatch() as $mail) {
			$id = (int)$mail->getId();
			$epoch = (int)$mail->getAttempts() + 1; // post-claim attempt count
			if (!$this->outbox->claim($id, $lease)) {
				continue; // another worker took it
			}
			if ($epoch > 4) {
				// 'sending' recovery past the attempt cap — dead-letter it
				$this->outbox->markFailed($id, $epoch, true);
				continue;
			}
			try {
				$payload = json_decode((string)$mail->getPayloadJson(), true) ?? [];
				[$subject, $body] = $this->renderer->render(
					$mail->getKind(), $payload, $mail->getLocale());
				$message = $this->mailer->createMessage();
				$message->setTo([$mail->getToEmail() => '']);
				$message->setSubject($subject);
				$message->setPlainBody($body);
				// FM-03: broadcast attachment — bytes from private appdata,
				// never a public path; a TTL-purged ref degrades to a
				// plain mail rather than dead-lettering the send.
				$att = $payload['attachment'] ?? null;
				if (is_array($att) && is_string($att['ref'] ?? null)) {
					$stored = $this->attachments->read($att['ref']);
					if ($stored !== null) {
						$message->attach($this->mailer->createAttachment(
							$stored['bytes'],
							(string)($att['name'] ?? 'attachment'),
							(string)($att['mime'] ?? 'application/octet-stream')));
					} else {
						$this->logger->warning('bookingcheck: broadcast attachment ref already purged — sending without it',
							['ref' => $att['ref']]);
					}
				}
				// outbound-mail-guard:ok — drain-only worker; enqueue paths carry durable caps (EmailService::PER_EMAIL_HOURLY_CAP, BroadcastService MAX_PER_MINUTE/MAX_PER_DAY)
				$this->mailer->send($message);
				$this->outbox->markSent($id, $epoch);
			} catch (\Throwable $e) {
				$this->logger->warning('email send failed: ' . $e->getMessage(),
					['kind' => $mail->getKind()]);
				$this->outbox->markFailed($id, $epoch, $epoch >= 4);
			}
		}
	}
}
