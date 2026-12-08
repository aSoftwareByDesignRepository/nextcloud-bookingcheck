<?php

declare(strict_types=1);

namespace OCA\BookingCheck\Tests\Unit\Controller;

use PHPUnit\Framework\TestCase;

/**
 * FM-03 — broadcast attachments are private appdata blobs. The ONLY
 * consumer is the outbound mailer; a download route would be a new
 * unauthenticated surface on buyer-inbox-bound files. This test fails
 * if any route ever exposes them.
 */
final class BroadcastAttachmentRouteContractTest extends TestCase
{
	private static function appRoot(): string
	{
		return dirname(__DIR__, 3);
	}

	public function testNoRouteServesBroadcastAttachments(): void
	{
		$config = require self::appRoot() . '/appinfo/routes.php';
		$violations = [];
		foreach (($config['routes'] ?? []) as $route) {
			$url = (string)($route['url'] ?? '');
			$name = (string)($route['name'] ?? '');
			if (str_contains($url, 'attachment') || str_contains($name, 'attachment')) {
				$violations[] = "{$name} {$route['verb']} {$url}";
			}
		}
		self::assertSame([], $violations,
			'FM-03: broadcast attachments have no route — the mailer is the only consumer: '
				. implode(', ', $violations));
	}

	public function testAttachmentRefNeverExposedInPublicTemplates(): void
	{
		// the appdata ref is an internal handle — it must not leak into
		// any rendered page (it is useless to clients but indicates a
		// data-model confusion if it appears)
		$violations = [];
		foreach (glob(self::appRoot() . '/templates/**/*.php') ?: [] as $tpl) {
			$src = (string)file_get_contents($tpl);
			if (str_contains($src, 'attachmentRef') || str_contains($src, 'attachment_ref')) {
				$violations[] = basename($tpl);
			}
		}
		foreach (glob(self::appRoot() . '/templates/*.php') ?: [] as $tpl) {
			$src = (string)file_get_contents($tpl);
			if (str_contains($src, 'attachmentRef') || str_contains($src, 'attachment_ref')) {
				$violations[] = basename($tpl);
			}
		}
		self::assertSame([], array_unique($violations));
	}
}
