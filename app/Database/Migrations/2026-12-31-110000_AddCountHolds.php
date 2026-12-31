<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class AddCountHolds extends Migration
{
    public function up(): void
    {
        $this->db->query(<<<'SQL'
ALTER TABLE device_sync_cursors
 ADD COLUMN count_version BIGINT UNSIGNED NOT NULL DEFAULT 0,
 ADD COLUMN count_paused_at DATETIME(6) NULL,
 ADD COLUMN count_position BIGINT UNSIGNED NULL,
 ADD COLUMN count_sequence BIGINT UNSIGNED NULL
SQL);
    }

    public function down(): void
    {
        if ($this->db->table('device_sync_cursors')->where('count_version >', 0)->countAllResults()) {
            throw new \RuntimeException('Preserve count holds. Restore compatible application code.');
        }
        $this->db->query('ALTER TABLE device_sync_cursors DROP COLUMN count_version,
            DROP COLUMN count_paused_at, DROP COLUMN count_position, DROP COLUMN count_sequence');
    }
}
