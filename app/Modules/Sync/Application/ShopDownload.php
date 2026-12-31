<?php

declare(strict_types=1);

namespace App\Modules\Sync\Application;

use App\Exceptions\ApiException;
use App\Modules\Device\Application\{DeviceInput, OfflineTrust};
use App\Modules\Reconciliation\Application\BlindReadPolicy;
use App\Modules\Sales\Application\CommercialAccess;
use App\Modules\Sync\Infrastructure\DownloadQuery;
use App\Modules\TenantShop\Infrastructure\ShopContext;
use App\Support\UtcTimestamp;
use CodeIgniter\Database\BaseConnection;

final class ShopDownload
{
    public function __construct(
        private BaseConnection $db,
        private CommercialAccess $access,
        private OfflineTrust $trust,
        private ChangeSequenceService $changes,
    ) {}

    private function token(array $state): string
    {
        return base64_encode(service('encrypter')->encrypt(json_encode($state, JSON_THROW_ON_ERROR)));
    }

    private function decode(mixed $token, string $scope): array
    {
        try {
            if (!is_string($token) || strlen($token) > 4096) {
                throw new \InvalidArgumentException();
            }
            $state = json_decode(service('encrypter')->decrypt(base64_decode($token, true)), true, 16, JSON_THROW_ON_ERROR);
            if (($state['scope'] ?? null) === $scope) {
                return $state;
            }
        } catch (\Throwable) {
            // Never return token contents or encryption details.
        }
        throw new ApiException('DOWNLOAD_CHANGED', 'Start a fresh download for this shop.', 409);
    }

    public function run(ShopContext $c, ?string $proof, string $action, array $input): array
    {
        DeviceInput::only($input, ['provision_id', 'marker', 'token']);
        $profile = DeviceInput::uuid($input['provision_id'] ?? null);
        if (!is_string($input['marker'] ?? null) || !in_array($action, ['bootstrap','pull','acknowledge'], true)) {
            throw new ApiException('VALIDATION_FAILED', 'Check your offline settings.', 422);
        }
        if ($this->db->DBDriver === 'MySQLi' && !$this->db->transDepth) {
            $this->db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
        return $this->access->mutate($c, [], function () use ($c, $proof, $action, $input, $profile) {
            $marker = $input['marker'];
            [$device, $rights] = $this->trust->downloadScope($c, $proof, $profile, $marker);
            $blind = new BlindReadPolicy($this->db);
            $stock = $blind->blocksScope($c, 'STOCK');
            $cash = $blind->blocksScope($c, 'CASH');
            $groups = [];
            if (!$stock && in_array('inventory.view', $rights, true)) {
                $groups[] = 'products';
            }
            if (!$cash && in_array('customer.view', $rights, true)) {
                $groups[] = 'customers';
                if (in_array('debt.view', $rights, true)) {
                    $groups[] = 'bills';
                }
            }
            $epoch = $this->changes->downloadBoundary();
            $generation = $epoch['generation_uuid'];
            $high = (string) $epoch['position_value'];
            $view = $this->changes->viewStamp($c->tenantId, $c->shopId);
            $scope = hash('sha256', json_encode(['download-v1', $c->tenantId, $c->shopId, $c->membershipId,
                $device['public_id'], $profile, $marker, $generation, $view, $stock, $cash, $groups], JSON_THROW_ON_ERROR));
            $key = ['registered_device_id' => $device['id'], 'sync_generation_id' => $epoch['id']];
            $progress = $this->db->table('device_sync_cursors')->where($key)->get()->getRowArray();
            if ($progress && $this->later((string) $progress['last_delivered_sequence'], $high)) {
                throw new ApiException('GENERATION_CHANGED', 'Check your saved work online.', 409);
            }
            $now = UtcTimestamp::now();
            $state = ['scope' => $scope, 'position' => $high, 'queue' => $groups, 'after' => '', 'delivery' => false];
            if ($action !== 'bootstrap') {
                $state = $this->decode($input['token'] ?? null, $scope);
                if ($this->later($state['position'], $high)) {
                    throw new ApiException('GENERATION_CHANGED', 'Check your saved work online.', 409);
                }
            }
            if ($action === 'acknowledge') {
                if (!$state['delivery'] || !$progress || $this->later($state['position'], (string) $progress['last_delivered_sequence'])) {
                    throw new ApiException('NOT_DELIVERED', 'Finish downloading your records first.', 409);
                }
                if (!$progress['last_acknowledged_at'] || $this->later($state['position'], (string) $progress['last_acknowledged_sequence'])) {
                    $this->db->table('device_sync_cursors')->where($key)->update([
                        'last_acknowledged_sequence' => $state['position'], 'last_acknowledged_at' => $now, 'updated_at' => $now,
                    ]);
                }
                return ['acknowledged' => $state['position']];
            }

            $state['delivery'] = false;
            $query = new DownloadQuery($this->db, $c);
            $page = ['view' => $view, 'group' => null, 'reset' => false, 'rows' => [], 'complete' => false, 'stock' => $stock,
                'cash' => $cash, 'generation' => $generation, 'profile' => $profile, 'marker' => $marker, 'device' => $device['public_id']];
            if (!$state['queue'] || !empty($state['scanning'])) {
                $changes = $this->changes->scan((int) $epoch['id'], $c->tenantId, $c->shopId, $state['position'], $high);
                $more = count($changes) > 50;
                foreach (array_slice($changes, 0, 50) as $change) {
                    $group = match ($change['resource_type']) {
                        'product','stock_position','stock_movement','stock_intake' => 'products',
                        'customer' => 'customers',
                        'sale','receivable','receivable_adjustment','debt_payment' => 'bills',
                        default => null,
                    };
                    if (in_array($group, $groups, true) && !in_array($group, $state['queue'], true)) {
                        $state['queue'][] = $group;
                    }
                }
                $state['scanning'] = $more;
                $state['position'] = $more ? (string) $changes[49]['change_sequence'] : $high;
            }
            // Coalesce a backlog before reading any current aggregate.
            if (!empty($state['scanning'])) {
                return $page + ['token' => $this->token($state)];
            }
            if ($state['queue']) {
                $group = $state['queue'][0];
                $page['group'] = $group;
                $page['reset'] = $state['after'] === '';
                [$page['rows'], $next] = $query->page($group, $state['after'], in_array('customer.private', $rights, true));
                $state['after'] = $next ?? '';
                if ($next === null) {
                    array_shift($state['queue']);
                }
                // Even the last group needs a further scan for changes during paging.
            } elseif ($state['position'] === $high) {
                $page['branding'] = $query->branding();
                $page['complete'] = $state['delivery'] = true;
                $page['cursor'] = $high;
                $page['asOf'] = str_replace(' ', 'T', $now) . 'Z';
                $last = (string) ($progress['last_pushed_client_sequence'] ?? 0);
                if (!$progress && $this->db->tableExists('sync_receipts')) {
                    $history = RecoveryCheck::history($this->db, (int) $device['id']);
                    if (!$history['continuous']) {
                        throw new ApiException('SEQUENCE_GAP', 'An earlier record needs checking. Keep your saved records.', 409);
                    }
                    $last = $history['last'];
                    $key['last_pushed_client_sequence'] = $last;
                }
                $page['lastSequence'] = $last;
                $fields = ['last_delivered_sequence' => $high, 'last_pull_at' => $now, 'updated_at' => $now];
                if ($progress) {
                    $this->db->table('device_sync_cursors')->where($key)->update($fields);
                } else {
                    $this->db->table('device_sync_cursors')->insert($key + $fields + ['tenant_id' => $c->tenantId, 'shop_id' => $c->shopId]);
                }
            }
            return $page + ['token' => $this->token($state)];
        });
    }

    private function later(string $a, string $b): bool
    {
        return strlen($a) === strlen($b) ? strcmp($a, $b) > 0 : strlen($a) > strlen($b);
    }
}
