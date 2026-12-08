<?php

declare(strict_types=1);

namespace OCA\BookingCheck\Tests\Unit\Controller;

use PHPUnit\Framework\TestCase;

/**
 * FM-04 — orders are never deleted. Bookkeeping integrity + GDPR-style
 * auditability depend on orders being append-only: cancellation/refund
 * are state transitions, deletion is forbidden by product decision.
 * This test fails if a delete route or controller method ever appears.
 */
final class OrderNoDeleteContractTest extends TestCase
{
	private static function appRoot(): string
	{
		return dirname(__DIR__, 3);
	}

	public function testNoDeleteVerbRouteTouchesOrders(): void
	{
		$config = require self::appRoot() . '/appinfo/routes.php';
		$violations = [];
		foreach (($config['routes'] ?? []) as $route) {
			$name = (string)($route['name'] ?? '');
			$verb = strtoupper((string)($route['verb'] ?? 'GET'));
			$verbs = preg_split('/[^A-Z]+/', $verb, -1, PREG_SPLIT_NO_EMPTY) ?: [];
			if (!in_array('DELETE', $verbs, true)) {
				continue;
			}
			if (str_starts_with($name, 'order#') || str_contains((string)($route['url'] ?? ''), '/orders')) {
				$violations[] = "{$name} {$route['verb']} {$route['url']}";
			}
		}
		self::assertSame([], $violations,
			'FM-04: orders are never deleted — no DELETE route may target them: '
				. implode(', ', $violations));
	}

	public function testNoDeleteNamedActionOnOrderController(): void
	{
		$config = require self::appRoot() . '/appinfo/routes.php';
		foreach (($config['routes'] ?? []) as $route) {
			$name = (string)($route['name'] ?? '');
			if (!str_starts_with($name, 'order#')) {
				continue;
			}
			$action = substr($name, 6);
			self::assertDoesNotMatchRegularExpression('/^(delete|destroy|remove|purge)/i', $action,
				"FM-04: destructive order action routed: {$name}");
		}
	}

	public function testOrderControllerHasNoDeleteMethod(): void
	{
		$src = (string)file_get_contents(self::appRoot() . '/lib/Controller/OrderController.php');
		self::assertDoesNotMatchRegularExpression(
			'/public function (delete|destroy|remove|purge)\w*\s*\(/i', $src,
			'FM-04: OrderController gained a destructive method');
	}
}
