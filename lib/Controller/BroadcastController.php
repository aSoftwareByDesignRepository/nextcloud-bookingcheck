<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 Alexander Mäule
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BookingCheck\Controller;

use OCA\BookingCheck\Db\BroadcastMapper;
use OCA\BookingCheck\Db\OfferingMapper;
use OCA\BookingCheck\Exception\NotFoundException;
use OCA\BookingCheck\Service\AuditService;
use OCA\BookingCheck\Service\BroadcastService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/** Attendee broadcasts — seller mails all paid buyers of an offering. */
class BroadcastController extends Controller
{
	use ApiControllerTrait;

	public function __construct(
		string $appName,
		IRequest $request,
		private readonly BroadcastMapper $broadcasts,
		private readonly OfferingMapper $offerings,
		private readonly BroadcastService $service,
		private readonly AuditService $audit,
		private readonly IUserSession $userSession,
		private readonly \OCA\BookingCheck\Service\BroadcastAttachmentService $attachments,
	) {
		parent::__construct($appName, $request);
	}

	/** GET /api/offerings/{id}/broadcasts — send history. */
	#[NoAdminRequired]
	public function index(int $id): JSONResponse
	{
		if ($this->offerings->find($id) === null) {
			throw new NotFoundException();
		}
		$all = array_filter($this->broadcasts->findAll(),
			fn ($b) => (int)$b->getOfferingId() === $id);
		return $this->ok(['broadcasts' => array_values(array_map(
			fn ($b) => $b->jsonSerialize(), $all))]);
	}

	/**
	 * POST /api/offerings/{id}/broadcasts {subject, body, target_type?, target_id?}
	 * Dual encoding: JSON/form bodies unchanged; multipart/form-data may also
	 * carry `attachment` (FM-03 — PDF/JPG/PNG ≤5 MB, private appdata storage).
	 */
	#[NoAdminRequired]
	public function send(int $id): JSONResponse
	{
		if ($this->offerings->find($id) === null) {
			throw new NotFoundException();
		}
		$ttype = trim((string)$this->request->getParam('target_type', ''));
		$tid = $this->strictId($this->request->getParam('target_id'));
		$occurrence = ($ttype !== '' && $tid !== null) ? [$ttype, $tid] : null;
		$uid = $this->userSession->getUser()?->getUID() ?? 'system';

		$attachment = null;
		$file = $this->request->getUploadedFile('attachment');
		if (is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
			// store BEFORE send — on any send-side failure the ref is dropped
			// below so a rejected broadcast never orphans a blob
			$attachment = $this->attachments->store($file);
		}
		try {
			$r = $this->service->send($id, $occurrence,
				(string)$this->request->getParam('subject', ''),
				(string)$this->request->getParam('body', ''),
				$uid, $attachment);
		} catch (\Throwable $e) {
			if ($attachment !== null) {
				$this->attachments->delete($attachment['ref']);
			}
			throw $e;
		}
		$this->audit->log(null, $id, $uid, 'broadcast.sent',
			null, (string)$r['broadcastId'] . ':' . $r['recipients'],
			$attachment === null ? [] : [
				'attachment' => [
					'name' => $attachment['name'],
					'size' => $attachment['size'],
					'sha256' => $attachment['sha256'],
				],
			]);
		return $this->ok($r, 201);
	}
}
