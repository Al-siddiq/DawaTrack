<?php

declare(strict_types=1);

namespace App\Modules\Sync\Application;

use App\Exceptions\ApiException;
use App\Libraries\Http\RequestContext;
use App\Modules\Sync\Domain\ChangeCommand;
use App\Modules\Sync\Domain\GenerationWatermark;
use App\Modules\Sync\Domain\PublishedChange;
use App\Support\Uuid;
use CodeIgniter\Database\BaseConnection;

final class ChangeSequenceService
{
    private const RESOURCE_TYPES = [
        'tenant',
        'shop',
        'tenant_membership',
        'shop_branding_profile',
        'shop_brand_asset',
        'shop_domain',
        'subscription',
        'registered_device',
        'financial_movement',
        'debt_payment',
        'receivable_adjustment',
        'customer',
        'sale',
        'receivable',
        'product',
        'reconciliation_session',
        'stock_position',
        'stock_intake',
        'stock_movement',
    ];

    public function __construct(
        private readonly BaseConnection $database,
        private readonly RequestContext $requestContext,
    ) {
    }

    /** @param list<ChangeCommand> $commands @return list<PublishedChange> */
    public function publish(array $commands): array
    {
        $this->assertTransactionActive();
        if ($commands === []) {
            return [];
        }
        foreach ($commands as $command) {
            if (! $command instanceof ChangeCommand) {
                throw new \InvalidArgumentException('Change publication accepts ChangeCommand values only.');
            }
            $this->validate($command);
        }
        $late = new \App\Modules\Reconciliation\Application\LateOperationAssociation(
            $this->database, new \App\Modules\Audit\Application\AuditService($this->database, $this->requestContext),
        );
        $refreshes = [];
        foreach ($commands as $command) {
            if ($command->resourceType === 'reconciliation_session' && $command->kind === \App\Modules\Sync\Domain\ChangeKind::UPSERT) {
                $refreshes[$command->tenantId . '|' . $command->shopId . '|' . $command->resourcePublicId] = true;
            }
        }
        $seen = [];
        foreach ($commands as $command) {
            $key = $command->tenantId . '|' . $command->shopId . '|' . $command->resourceType . '|' . $command->resourcePublicId;
            if (!isset($seen[$key])) {
                $controlId = $late->associate($command);
                if ($controlId !== null) {
                    $refreshKey = $command->tenantId . '|' . $command->shopId . '|' . $controlId;
                    if (!isset($refreshes[$refreshKey])) {
                        $commands[] = new ChangeCommand($command->tenantId, $command->shopId, 'reconciliation_session', $controlId);
                        $refreshes[$refreshKey] = true;
                    }
                }
                $seen[$key] = true;
            }
        }
        $generation = $this->lockActiveGeneration();
        $published = [];
        foreach ($commands as $command) {
            $now = gmdate('Y-m-d H:i:s.u');
            $this->database->table('sync_changes')->insert([
                'sync_generation_id' => $generation['id'],
                'tenant_id' => $command->tenantId,
                'shop_id' => $command->shopId,
                'resource_type' => $command->resourceType,
                'resource_public_id' => strtolower($command->resourcePublicId),
                'change_kind' => $command->kind->value,
                'changed_at' => $now,
                'caused_by_operation_id' => $command->operationId === null ? null : strtolower($command->operationId),
                'correlation_id' => $this->requestContext->requestId(),
            ]);
            $published[] = new PublishedChange(
                (int) $this->database->insertID(),
                (string) $generation['generation_uuid'],
                $command->resourceType,
                strtolower($command->resourcePublicId),
            );
        }
        return $published;
    }

    // Opaque Shop-wide invalidation for shared browsers, including another user's cached view.
    public function viewStamp(int $tenant, int $shop): string
    {
        $epoch = $this->database->query("SELECT generation_uuid FROM sync_generations WHERE status='ACTIVE'")->getRowArray();
        if (!$epoch) {
            throw new ApiException('SYNC_GENERATION_UNAVAILABLE', 'Check the server and try again.', 503);
        }
        $controls = $this->database->query(
            "SELECT public_id,scope FROM reconciliation_sessions WHERE tenant_id=? AND shop_id=?
             AND control_kind='STANDARD' AND status='COUNTING' ORDER BY public_id", [$tenant, $shop]
        )->getResultArray();
        return hash('sha256', json_encode([$epoch, $controls], JSON_THROW_ON_ERROR));
    }

    // A non-locking read in the same repeatable-read view as the authorised records.
    public function downloadBoundary(): array
    {
        $this->assertTransactionActive();
        $row = $this->database->query(
            "SELECT g.id,g.generation_uuid,COALESCE((SELECT MAX(change_sequence) FROM sync_changes
             WHERE sync_generation_id=g.id),0) AS position_value FROM sync_generations g WHERE g.status='ACTIVE'"
        )->getRowArray();
        if (!$row) {
            throw new ApiException('SYNC_GENERATION_UNAVAILABLE', 'Check the server and try again.', 503);
        }
        return $row;
    }

    public function scan(int $generation, int $tenant, int $shop, string $after, string $through): array
    {
        $this->assertTransactionActive();
        return $this->database->query(
            'SELECT change_sequence, resource_type FROM sync_changes WHERE sync_generation_id=?
             AND tenant_id=? AND (shop_id IS NULL OR shop_id=?) AND change_sequence>? AND change_sequence<=?
             ORDER BY change_sequence LIMIT 51', [$generation, $tenant, $shop, $after, $through]
        )->getResultArray();
    }

    /** Locks the generation until the caller commits; no business locks may be acquired afterwards. */
    public function acquireWatermark(): GenerationWatermark
    {
        $this->assertTransactionActive();
        $generation = $this->lockActiveGeneration();
        $latest = $this->database->query(
            'SELECT change_sequence FROM sync_changes WHERE sync_generation_id = ? ORDER BY change_sequence DESC LIMIT 1 FOR UPDATE',
            [$generation['id']],
        )->getRowArray();
        return new GenerationWatermark((string) $generation['generation_uuid'], (int) ($latest['change_sequence'] ?? 0));
    }

    /** @return array{id:int,generation_uuid:string} */
    private function lockActiveGeneration(): array
    {
        $rows = $this->database->query("SELECT id,generation_uuid FROM sync_generations WHERE status='ACTIVE' FOR UPDATE")->getResultArray();
        if (count($rows) !== 1) {
            throw new ApiException('SYNC_GENERATION_UNAVAILABLE', 'The active server generation is unavailable.', 503);
        }
        return ['id' => (int) $rows[0]['id'], 'generation_uuid' => (string) $rows[0]['generation_uuid']];
    }

    private function assertTransactionActive(): void
    {
        if ($this->database->transDepth < 1) {
            throw new \LogicException('Change publication requires the owning transaction.');
        }
    }

    private function validate(ChangeCommand $command): void
    {
        $resourceId = strtolower($command->resourcePublicId);
        $validResource = in_array($command->resourceType, self::RESOURCE_TYPES, true);
        if ($command->tenantId < 1 || ! $validResource || ! Uuid::isV4($resourceId)) {
            throw new ApiException('CHANGE_CONTEXT_INVALID', 'The change context is invalid.', 422);
        }
        if ($command->operationId !== null && ! Uuid::isV4(strtolower($command->operationId))) {
            throw new ApiException('CHANGE_CONTEXT_INVALID', 'The change operation identifier is invalid.', 422);
        }
        if ($command->shopId === null) {
            return;
        }
        $validShop = $this->database->table('shops')->where([
            'id' => $command->shopId,
            'tenant_id' => $command->tenantId,
        ])->countAllResults() === 1;
        if (! $validShop) {
            throw new ApiException('CHANGE_CONTEXT_INVALID', 'The change context is invalid.', 422);
        }
    }
}
