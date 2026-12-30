<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreateSyncReceipts extends Migration
{
    public function up(): void
    {
        $this->db->query(<<<'SQL'
ALTER TABLE offline_user_provisions ADD COLUMN minimum_valid_version BIGINT UNSIGNED NOT NULL DEFAULT 1
SQL);
        $this->db->query(<<<'SQL'
UPDATE offline_user_provisions SET minimum_valid_version=provision_version
SQL);
        $this->db->query(<<<'SQL'
CREATE TABLE sync_receipts (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 operation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 tenant_id BIGINT UNSIGNED NOT NULL,
 shop_id BIGINT UNSIGNED NOT NULL,
 registered_device_id BIGINT UNSIGNED NOT NULL,
 actor_user_id INT UNSIGNED NOT NULL,
 actor_membership_id BIGINT UNSIGNED NOT NULL,
 offline_user_provision_id BIGINT UNSIGNED NOT NULL,
 provision_version BIGINT UNSIGNED NOT NULL,
 offline_authorized_until DATETIME(6) NOT NULL,
 operation_type VARCHAR(64) NOT NULL,
 idempotency_key VARCHAR(128) NULL,
 payload_hash BINARY(32) NOT NULL,
 client_sequence BIGINT UNSIGNED NOT NULL,
 client_occurred_at DATETIME(6) NOT NULL,
 device_local_offset_minutes SMALLINT NULL,
 state VARCHAR(24) NOT NULL,
 outcome_code VARCHAR(64) NOT NULL,
 outcome_detail JSON NULL,
 resource_type VARCHAR(64) NULL,
 resource_public_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
 server_accepted_at DATETIME(6) NULL,
 completed_at DATETIME(6) NOT NULL,
 sync_generation_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME(6) NOT NULL,
 updated_at DATETIME(6) NOT NULL,
 UNIQUE KEY uq_sync_operation (operation_id),
 UNIQUE KEY uq_sync_device_sequence (registered_device_id,client_sequence),
 UNIQUE KEY uq_sync_optional_key (tenant_id,operation_type,idempotency_key),
 INDEX ix_sync_scope_state (tenant_id,shop_id,state,created_at),
 INDEX ix_sync_device_state (registered_device_id,state,client_sequence),
 INDEX ix_sync_original_version (offline_user_provision_id,provision_version),
 CONSTRAINT fk_sync_receipt_actor FOREIGN KEY (tenant_id,actor_membership_id,actor_user_id) REFERENCES tenant_memberships(tenant_id,id,user_id),
 CONSTRAINT fk_sync_receipt_provision FOREIGN KEY (tenant_id,shop_id,registered_device_id,actor_membership_id,offline_user_provision_id) REFERENCES offline_user_provisions(tenant_id,shop_id,registered_device_id,membership_id,id),
 CONSTRAINT fk_sync_receipt_epoch FOREIGN KEY (sync_generation_id) REFERENCES sync_generations(id),
 CONSTRAINT ck_sync_position CHECK (client_sequence>0 AND provision_version>0),
 CONSTRAINT ck_sync_terminal CHECK ((state='ACCEPTED' AND server_accepted_at IS NOT NULL AND resource_public_id IS NOT NULL)
 OR (state IN ('REJECTED','NEEDS_ATTENTION') AND server_accepted_at IS NULL AND resource_public_id IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(): void
    {
        if ($this->db->table('sync_receipts')->countAllResults()) {
            throw new \RuntimeException('Preserve receipt history. Roll back application code only.');
        }
        $this->db->query('DROP TABLE sync_receipts');
        $this->db->query('ALTER TABLE offline_user_provisions DROP COLUMN minimum_valid_version');
    }
}
