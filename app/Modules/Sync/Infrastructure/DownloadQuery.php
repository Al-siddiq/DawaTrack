<?php

declare(strict_types=1);

namespace App\Modules\Sync\Infrastructure;

use App\Exceptions\ApiException;
use App\Modules\CustomerDebt\Infrastructure\ReceivableBalanceQuery;
use App\Modules\TenantShop\Infrastructure\ShopContext;
use CodeIgniter\Database\BaseConnection;

final class DownloadQuery
{
    public function __construct(private BaseConnection $db, private ShopContext $context) {}

    public function branding(): array
    {
        $scope = ['tenant_id' => $this->context->tenantId, 'shop_id' => $this->context->shopId];
        $row = $this->db->table('shop_branding_profiles')->select('brand_display_name,theme_colour,configuration_version')
            ->where($scope)->get()->getRowArray();
        $logo = $this->db->table('shop_brand_assets')->select('public_id,content_sha256')
            ->where($scope + ['is_active' => 1, 'asset_type' => 'LOGO'])->get()->getRowArray();
        return ['name' => $row['brand_display_name'] ?? 'DawaTrack', 'colour' => $row['theme_colour'] ?? '#155D46',
            'version' => (string) ($row['configuration_version'] ?? 0),
            'logo' => $logo ? '/brand-assets/' . $logo['public_id'] . '?v=' . bin2hex($logo['content_sha256']) : null];
    }

    // Only public references cross the boundary. Group replacement drops disappeared rows.
    public function page(string $group, string $after, bool $private): array
    {
        $c = $this->context;
        if ($group === 'products') {
            $rows = $this->db->query(
                "SELECT p.public_id AS id,p.name,p.unit_name AS unit,p.current_selling_price AS price,
                        p.updated_at AS version,s.expected_quantity AS quantity
                 FROM products p LEFT JOIN stock_positions s ON s.tenant_id=p.tenant_id AND s.shop_id=? AND s.product_id=p.id
                 WHERE p.tenant_id=? AND p.status='ACTIVE' AND p.public_id>? ORDER BY p.public_id LIMIT 51",
                [$c->shopId, $c->tenantId, $after]
            )->getResultArray();
        } elseif ($group === 'customers') {
            $extra = $private ? ',phone,notes' : '';
            $rows = $this->db->query("SELECT public_id AS id,display_name AS name,status$extra FROM customers
                WHERE tenant_id=? AND public_id>? ORDER BY public_id LIMIT 51", [$c->tenantId, $after])->getResultArray();
        } else {
            // Overdue is not exported. Reuse the existing signed balance projection.
            [$sql, $args] = (new ReceivableBalanceQuery())->projection($c, gmdate('Y-m-d'));
            $rows = $this->db->query("SELECT b.public_id AS id,c.public_id AS customer,b.due_date,
                b.original_amount,b.collected_amount,b.adjustment_delta,b.outstanding_amount AS amount,b.invalid_balance
                FROM ($sql) b JOIN customers c ON c.tenant_id=? AND c.id=b.customer_id
                WHERE (b.outstanding_amount<>0 OR b.invalid_balance=1) AND b.public_id>? ORDER BY b.public_id LIMIT 51",
                [...$args, $c->tenantId, $after])->getResultArray();
        }
        $page = [];
        $bytes = 0;
        foreach ($rows as $row) {
            if (!empty($row['invalid_balance'])) {
                throw new ApiException('BALANCE_REVIEW', 'Check your customer balances online.', 409);
            }
            unset($row['invalid_balance']);
            $bytes += strlen(json_encode($row, JSON_THROW_ON_ERROR)) + 1;
            if (count($page) === 50 || $bytes > 98304) {
                if (!$page) {
                    throw new ApiException('RECORD_TOO_LARGE', 'Check this record online.', 409);
                }
                return [$page, end($page)['id']];
            }
            $page[] = $row;
        }
        return [$page, null];
    }
}
