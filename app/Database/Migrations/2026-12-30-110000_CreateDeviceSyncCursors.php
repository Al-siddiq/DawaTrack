<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreateDeviceSyncCursors extends Migration
{
    public function up(): void
    {
        $this->db->query(<<<'SQL'
CREATE TABLE device_sync_cursors (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 registered_device_id BIGINT UNSIGNED NOT NULL,
 tenant_id BIGINT UNSIGNED NOT NULL,
 shop_id BIGINT UNSIGNED NOT NULL,
 sync_generation_id BIGINT UNSIGNED NOT NULL,
 last_delivered_sequence BIGINT UNSIGNED NOT NULL DEFAULT 0,
 last_acknowledged_sequence BIGINT UNSIGNED NOT NULL DEFAULT 0,
 last_pushed_client_sequence BIGINT UNSIGNED NOT NULL DEFAULT 0,
 last_pull_at DATETIME(6) NULL,
 last_acknowledged_at DATETIME(6) NULL,
 updated_at DATETIME(6) NOT NULL,
 UNIQUE KEY uq_device_epoch (registered_device_id,sync_generation_id),
 INDEX ix_shop_ack (tenant_id,shop_id,last_acknowledged_sequence),
 CONSTRAINT fk_cursor_device FOREIGN KEY (tenant_id,shop_id,registered_device_id) REFERENCES registered_devices(tenant_id,shop_id,id),
 CONSTRAINT fk_cursor_generation FOREIGN KEY (sync_generation_id) REFERENCES sync_generations(id),
 CONSTRAINT ck_cursor_delivery CHECK (last_acknowledged_sequence <= last_delivered_sequence)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(): void
    {
        if ($this->db->table('device_sync_cursors')->countAllResults()) {
            throw new \RuntimeException('Preserve device progress. Roll back application code only.');
        }
        $this->db->query('DROP TABLE device_sync_cursors');
    }
}
