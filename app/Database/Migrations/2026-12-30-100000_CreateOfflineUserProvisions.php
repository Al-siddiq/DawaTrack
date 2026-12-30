<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreateOfflineUserProvisions extends Migration
{
    public function up(): void
    {
        if (!isset($this->db->getIndexData('tenant_memberships')['uq_offline_member_identity'])) {
            $this->db->query('ALTER TABLE tenant_memberships ADD UNIQUE KEY uq_offline_member_identity (tenant_id,id,user_id)');
        }
        $this->db->query(<<<'SQL'
CREATE TABLE offline_user_provisions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 public_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 tenant_id BIGINT UNSIGNED NOT NULL,
 shop_id BIGINT UNSIGNED NOT NULL,
 registered_device_id BIGINT UNSIGNED NOT NULL,
 membership_id BIGINT UNSIGNED NOT NULL,
 user_id INT UNSIGNED NOT NULL,
 status VARCHAR(16) NOT NULL DEFAULT 'ACTIVE',
 provision_version BIGINT UNSIGNED NOT NULL DEFAULT 1,
 permissions_snapshot_hash BINARY(32) NOT NULL,
 validated_at DATETIME(6) NOT NULL,
 offline_authorized_until DATETIME(6) NOT NULL,
 revoked_at DATETIME(6) NULL,
 created_at DATETIME(6) NOT NULL,
 updated_at DATETIME(6) NOT NULL,
 UNIQUE KEY uq_offline_device_member (registered_device_id,membership_id),
 UNIQUE KEY uq_offline_scope (tenant_id,shop_id,registered_device_id,membership_id,id),
 INDEX ix_offline_expiry (tenant_id,shop_id,status,offline_authorized_until),
 CONSTRAINT fk_offline_device FOREIGN KEY (tenant_id,shop_id,registered_device_id) REFERENCES registered_devices(tenant_id,shop_id,id),
 CONSTRAINT fk_offline_member FOREIGN KEY (tenant_id,membership_id,user_id) REFERENCES tenant_memberships(tenant_id,id,user_id),
 CONSTRAINT ck_offline_status CHECK ((status='ACTIVE' AND revoked_at IS NULL) OR (status='REVOKED' AND revoked_at IS NOT NULL)),
 CONSTRAINT ck_offline_window CHECK (offline_authorized_until > validated_at AND offline_authorized_until <= DATE_ADD(validated_at,INTERVAL 72 HOUR))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(): void
    {
        if ($this->db->table('offline_user_provisions')->countAllResults() > 0) {
            throw new \RuntimeException('Retain grants for recovery. Roll back application code only.');
        }
        $this->db->query('DROP TABLE offline_user_provisions');
        $this->db->query('ALTER TABLE tenant_memberships DROP INDEX uq_offline_member_identity');
    }
}
