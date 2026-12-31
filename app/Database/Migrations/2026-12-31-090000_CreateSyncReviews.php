<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreateSyncReviews extends Migration
{
    public function up(): void
    {
        $this->db->query(<<<'SQL'
CREATE TABLE sync_review_evidence (
 operation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 sealed_command MEDIUMTEXT CHARACTER SET ascii NOT NULL,
 CONSTRAINT fk_review_evidence_receipt FOREIGN KEY (operation_id) REFERENCES sync_receipts(operation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
        $this->db->query(<<<'SQL'
CREATE TABLE sync_resolutions (
 operation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 decision_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 tenant_id BIGINT UNSIGNED NOT NULL,
 shop_id BIGINT UNSIGNED NOT NULL,
 reviewer_membership_id BIGINT UNSIGNED NOT NULL,
 reviewer_user_id INT UNSIGNED NOT NULL,
 decision VARCHAR(16) NOT NULL,
 reason VARCHAR(500) NOT NULL,
 result_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
 decided_at DATETIME(6) NOT NULL,
 INDEX ix_resolution_shop (tenant_id,shop_id,decided_at),
 CONSTRAINT fk_resolution_receipt FOREIGN KEY (operation_id) REFERENCES sync_receipts(operation_id),
 CONSTRAINT fk_resolution_reviewer FOREIGN KEY (tenant_id,reviewer_membership_id,reviewer_user_id) REFERENCES tenant_memberships(tenant_id,id,user_id),
 CONSTRAINT ck_resolution_action CHECK ((decision='DISMISS' AND result_id IS NULL) OR (decision IN ('MATCH','CORRECT') AND result_id IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
        $this->db->query(<<<'SQL'
ALTER TABLE device_sync_cursors ADD COLUMN reported_pending INT UNSIGNED NULL, ADD COLUMN reported_at DATETIME(6) NULL
SQL);
    }

    public function down(): void
    {
        if ($this->db->table('sync_resolutions')->countAllResults()
            || $this->db->table('sync_review_evidence')->countAllResults()
            || $this->db->table('device_sync_cursors')->where('reported_at IS NOT NULL')->countAllResults()) {
            throw new \RuntimeException('Preserve review history. Roll back application code only.');
        }
        $this->db->query('ALTER TABLE device_sync_cursors DROP COLUMN reported_pending, DROP COLUMN reported_at');
        $this->db->query('DROP TABLE sync_resolutions');
        $this->db->query('DROP TABLE sync_review_evidence');
    }
}
