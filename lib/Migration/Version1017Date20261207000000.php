<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 Alexander Mäule
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BookingCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * FM-03 — broadcast attachment metadata on bc_broadcast.
 *
 * The file itself lives in appdata `broadcast-attachments/` under a random
 * ref (never the user filename); the row keeps display metadata + a purge
 * flag so send history can still show "had an attachment" after the blob
 * is gone (terminal outbox sweep or 30-day TTL).
 */
class Version1017Date20261207000000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('bc_broadcast')) {
			$t = $schema->getTable('bc_broadcast');
			if (!$t->hasColumn('attachment_ref')) {
				$t->addColumn('attachment_ref', Types::STRING, ['notnull' => false, 'length' => 40]);
			}
			if (!$t->hasColumn('attachment_name')) {
				$t->addColumn('attachment_name', Types::STRING, ['notnull' => false, 'length' => 190]);
			}
			if (!$t->hasColumn('attachment_size')) {
				$t->addColumn('attachment_size', Types::BIGINT, ['notnull' => false]);
			}
			if (!$t->hasColumn('attachment_sha256')) {
				$t->addColumn('attachment_sha256', Types::STRING, ['notnull' => false, 'length' => 64]);
			}
			if (!$t->hasColumn('attachment_purged')) {
				$t->addColumn('attachment_purged', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			}
		}

		return $schema;
	}
}
