<?php

declare(strict_types=1);

namespace App\Modules\BrandingDomain\Application;

use App\Exceptions\ApiException;
use App\Support\UtcTimestamp;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use DateTimeZone;

final class DomainQuery
{
    private const ISSUED = <<<'SQL'
(SELECT a.created_at FROM audit_events a
 WHERE a.tenant_id=d.tenant_id AND a.shop_id=d.shop_id AND a.resource_type='shop_domain'
 AND a.resource_public_id=d.public_id AND a.action_code IN ('domain.requested','domain.challenge_rotated')
 ORDER BY a.id DESC LIMIT 1)
SQL;

    public function __construct(private readonly BaseConnection $db)
    {
    }

    public static function expiry(?string $issued): ?string
    {
        return $issued ? (new DateTimeImmutable($issued, new DateTimeZone('UTC')))
            ->modify('+24 hours')->format('Y-m-d H:i:s.u') : null;
    }

    public function deadline(int $tenant, int $shop, string $id): ?string
    {
        $row = $this->db->query('SELECT ' . self::ISSUED . ' AS issued FROM shop_domains d
            WHERE d.tenant_id=? AND d.shop_id=? AND d.public_id=?', [$tenant, $shop, $id])->getRowArray();

        return self::expiry($row['issued'] ?? null);
    }

    public static function review(array $row, ?string $primary, ?string $fallback): string
    {
        return hash('sha256', json_encode([
            $row['public_id'], $row['hostname'], $row['updated_at'], $row['verification_status'],
            $row['certificate_status'], (bool) $row['is_active'], (bool) $row['is_primary'], $primary, $fallback,
        ], JSON_THROW_ON_ERROR));
    }

    private function present(array $row, string $now): array
    {
        $row['is_active'] = (bool) $row['is_active'];
        $row['is_primary'] = (bool) $row['is_primary'];
        if ($row['domain_type'] === 'CUSTOM' && $row['verification_status'] === 'PENDING') {
            $row['challenge_expires_at'] = self::expiry($row['issued']);
            $row['needs_rotation'] = ! $row['challenge_expires_at'] || $now >= $row['challenge_expires_at'];
        }
        unset($row['issued']);
        return $row;
    }

    public function ownerList(int $tenant, int $shop): array
    {
        $now = UtcTimestamp::now();
        $items = $this->db->query('SELECT d.public_id,d.hostname,d.domain_type,d.verification_status,
            d.certificate_status,d.is_active,d.is_primary,d.verification_method,d.verification_reference,
            d.verified_at,d.activated_at,' . self::ISSUED . ' AS issued FROM shop_domains d
            WHERE d.tenant_id=? AND d.shop_id=? ORDER BY d.is_primary DESC,d.id DESC', [$tenant, $shop])->getResultArray();

        return array_map(fn ($row) => $this->present($row, $now), $items);
    }

    public function inventory(array $input): array
    {
        $allowed = [
            'domain_type' => ['CUSTOM', 'PLATFORM_SUBDOMAIN'],
            'verification_status' => ['PENDING', 'VERIFIED', 'FAILED'],
            'certificate_status' => ['PENDING', 'ACTIVE', 'FAILED'],
            'is_active' => ['0', '1'], 'is_primary' => ['0', '1'],
        ];
        $page = filter_var($input['page'] ?? 1, FILTER_VALIDATE_INT);
        $size = filter_var($input['per_page'] ?? 20, FILTER_VALIDATE_INT);
        $q = $input['q'] ?? '';
        if ($page < 1 || $page > 100000 || $size < 1 || $size > 50 || ! is_string($q) || mb_strlen($q) > 253
            || array_diff(array_keys($input), ['page', 'per_page', 'q'], array_keys($allowed))) {
            throw new ApiException('VALIDATION_FAILED', 'Check the search and page number.', 422);
        }
        $where = ['1=1'];
        $args = [];
        foreach ($allowed as $key => $values) {
            $value = $input[$key] ?? '';
            if ($value === '') {
                continue;
            }
            if (! in_array($value, $values, true)) {
                throw new ApiException('VALIDATION_FAILED', 'Check the address filters.', 422);
            }
            $where[] = $key === 'certificate_status' ? "COALESCE(d.certificate_status,'PENDING')=?" : "d.{$key}=?";
            $args[] = str_starts_with($key, 'is_') ? (int) $value : $value;
        }
        if (trim($q) !== '') {
            $like = '%' . strtr(trim($q), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $where[] = "(LOWER(d.hostname) LIKE LOWER(?) ESCAPE '!' OR s.name LIKE ? ESCAPE '!' OR t.legal_or_business_name LIKE ? ESCAPE '!')";
            array_push($args, $like, $like, $like);
        }
        $from = ' FROM shop_domains d JOIN shops s ON s.id=d.shop_id AND s.tenant_id=d.tenant_id
            JOIN tenants t ON t.id=d.tenant_id WHERE ' . implode(' AND ', $where);
        $total = (int) $this->db->query('SELECT COUNT(*) AS total' . $from, $args)->getRow()->total;
        $rows = $this->db->query("SELECT d.public_id,d.hostname,d.domain_type,d.verification_status,
            d.certificate_status,d.is_active,d.is_primary,d.verification_reference,d.verified_at,d.activated_at,d.updated_at,
            s.public_id AS shop_public_id,s.name AS shop_name,t.public_id AS tenant_public_id,t.legal_or_business_name AS business_name,
            (SELECT x.public_id FROM shop_domains x WHERE x.shop_id=d.shop_id AND x.tenant_id=d.tenant_id
                AND x.is_primary=1 AND x.is_active=1 LIMIT 1) AS current_primary,
            (SELECT MIN(x.hostname) FROM shop_domains x WHERE x.shop_id=d.shop_id AND x.tenant_id=d.tenant_id
                AND x.domain_type='PLATFORM_SUBDOMAIN' AND x.is_active=1 AND x.verification_status='VERIFIED'
                AND x.certificate_status='ACTIVE' HAVING COUNT(*)=1) AS fallback_hostname,"
            . self::ISSUED . ' AS issued' . $from . ' ORDER BY d.created_at DESC,d.id DESC LIMIT ' . $size
            . ' OFFSET ' . (($page - 1) * $size), $args)->getResultArray();
        $now = UtcTimestamp::now();
        foreach ($rows as &$row) {
            $row = $this->present($row, $now);
            $row['review'] = self::review($row, $row['current_primary'], $row['fallback_hostname']);
        }
        unset($row);
        return ['items' => $rows, 'as_of' => $now, 'page' => $page, 'total' => $total, 'pages' => (int) ceil($total / $size)];
    }

    public function branding(string $id): array
    {
        $domain = $this->db->table('shop_domains')->select('tenant_id,shop_id')->where('public_id', $id)->get()->getRowArray();
        if (! $domain) {
            throw new ApiException('RESOURCE_NOT_FOUND', 'Address not found.', 404);
        }
        $profile = $this->db->table('shop_branding_profiles')
            ->select('brand_display_name,tagline,primary_colour,secondary_colour,accent_colour,theme_colour,background_colour,pwa_full_name,pwa_short_name,application_title,configuration_version,updated_at')
            ->where($domain)->get()->getRowArray();
        $assets = $this->db->table('shop_brand_assets')
            ->select('public_id,asset_type,mime_type,width_px,height_px,file_size_bytes,is_active,activated_at,deactivated_at')
            ->where($domain)->orderBy('is_active', 'DESC')->orderBy('id', 'DESC')->get(25)->getResultArray();

        return ['profile' => $profile, 'assets' => $assets];
    }
}
