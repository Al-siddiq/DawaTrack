<?php

declare(strict_types=1);

namespace App\Modules\TenantShop\Application;

use App\Exceptions\ApiException;
use App\Support\{SensitiveReason, Uuid};
use CodeIgniter\Database\BaseConnection;

/** Public review is a stale-write check. Platform filters establish authority. */
final readonly class PlatformAccessReview
{
    private function __construct(public array $tenant, public array $shop) {}

    public static function read(BaseConnection $db, string $id, bool $lock = false): self
    {
        if (!Uuid::isV4($id) || strlen($id) !== 36) {
            throw new ApiException('RESOURCE_NOT_FOUND', 'Business not found.', 404);
        }
        $suffix = $lock ? ' FOR UPDATE' : '';
        $tenant = $db->query('SELECT id,public_id,status,updated_at FROM tenants WHERE public_id=?' . $suffix, [$id])->getRowArray();
        if (!$tenant) {
            throw new ApiException('RESOURCE_NOT_FOUND', 'Business not found.', 404);
        }
        $shops = $db->query('SELECT id,public_id,status,updated_at FROM shops WHERE tenant_id=? ORDER BY id LIMIT 2' . $suffix,
            [$tenant['id']])->getResultArray();
        if (count($shops) !== 1) {
            throw new ApiException('ONE_SHOP_INVARIANT', 'Check the shop for this business.', 409);
        }
        return new self($tenant, $shops[0]);
    }

    public function version(): string
    {
        $fields = array_flip(['public_id', 'status', 'updated_at']);
        return hash('sha256', json_encode([
            array_intersect_key($this->tenant, $fields), array_intersect_key($this->shop, $fields),
        ], JSON_THROW_ON_ERROR));
    }

    public static function reason(array $input, bool $device = false): string
    {
        $keys = ['tenant_public_id', 'confirmed', 'reason', 'version'];
        if ($device) {
            $keys[] = 'expected_updated_at';
        }
        if (array_diff(array_keys($input), $keys) || ($input['confirmed'] ?? null) !== true
            || !is_string($input['reason'] ?? null) || !is_string($input['version'] ?? null)
            || !is_string($input['tenant_public_id'] ?? null)
            || ($device && !is_string($input['expected_updated_at'] ?? null))) {
            throw new ApiException('VALIDATION_FAILED', 'Review the current details and confirm this action with a reason.', 422);
        }
        return SensitiveReason::require($input['reason']);
    }

    public function check(array $input, string $target, bool $shop = false): void
    {
        if ($input['tenant_public_id'] !== $this->tenant['public_id']
            || $target !== ($shop ? $this->shop : $this->tenant)['public_id']
            || !hash_equals($this->version(), $input['version'])) {
            throw new ApiException('REVIEW_STALE', 'Business or shop details changed. Reload and check again.', 409);
        }
    }
}
