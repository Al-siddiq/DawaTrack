<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Exceptions\ApiException;
use App\Modules\Device\Application\DeviceInput;
use App\Modules\Device\Application\OfflineTrust;
use App\Modules\Device\Application\DeviceService;
use App\Modules\Device\Infrastructure\DeviceQuery;
use App\Modules\Sync\Application\ShopDownload;
use App\Modules\Reconciliation\Application\{CashControlInput, ControlService, CountReadiness, ReadinessProof};
use Config\Services;

final class DeviceController extends CommercialController
{
    private function query(): DeviceQuery
    {
        return new DeviceQuery(db_connect());
    }

    private function deviceService(): DeviceService
    {
        return new DeviceService(db_connect(), $this->access(), Services::auditService(), Services::changeSequenceService());
    }

    private function cookieName(): string
    {
        return ENVIRONMENT === 'production' ? '__Host-dt_device' : 'dt_device';
    }

    private function proof(): ?string
    {
        $value = $this->request->getCookie($this->cookieName());
        return is_string($value) ? $value : null;
    }

    private function result(array $result)
    {
        if (isset($result['cookie_value'])) {
            $this->response->setCookie([
                'name' => $this->cookieName(), 'value' => $result['cookie_value'], 'expire' => 31536000,
                'path' => '/', 'domain' => '', 'prefix' => '', 'secure' => ENVIRONMENT !== 'development' || $this->request->isSecure(),
                'httponly' => true, 'samesite' => 'Strict',
            ]);
            unset($result['cookie_value']);
        }
        return $this->ok($result);
    }

    public function index()
    {
        return $this->execute(function ($context) {
            $page = $this->request->getGet('page') ?? '1';
            $size = $this->request->getGet('per_page') ?? '20';
            if (!is_scalar($page) || !is_scalar($size) || !preg_match('/^[1-9][0-9]{0,5}$/D', (string) $page)
                || !preg_match('/^[1-9][0-9]?$/D', (string) $size) || (int) $size > 50) {
                throw new ApiException('VALIDATION_FAILED', 'Choose a valid Device page and page size of at most 50.', 422);
            }
            $data = $this->query()->history($context, (int) $page, (int) $size);
            return $this->ok(['devices' => $data['devices']], meta: ['pagination' => $data['pagination']]);
        });
    }

    public function current()
    {
        return $this->execute(function ($context) {
            $query = $this->query();
            $query->requireRead($context);
            $row = $query->authenticated($context, $this->proof());
            return $this->ok(['device' => $row ? DeviceQuery::safe($row) : null]);
        });
    }

    private function trust(): OfflineTrust
    {
        return new OfflineTrust(db_connect(), $this->access(), Services::auditService());
    }

    private function reviews(): \App\Modules\Sync\Application\ExceptionReview
    {
        if (!db_connect()->tableExists('sync_resolutions') || !db_connect()->fieldExists('reported_at','device_sync_cursors')) {
            throw new ApiException('REVIEW_SETUP_REQUIRED', 'Complete the shop update to check saved records.', 503);
        }
        return new \App\Modules\Sync\Application\ExceptionReview(db_connect(), $this->access(), Services::auditService(),
            Services::changeSequenceService(), Services::requestContext());
    }

    public function exceptions()
    {
        return $this->execute(function ($context) {
            $this->query()->requireRead($context, true);
            return $this->ok($this->reviews()->queue($context, (int) ($this->request->getGet('page') ?? 1)));
        });
    }

    public function resolve()
    {
        return $this->execute(function ($context) {
            $input = $this->input();
            if (($input['decision'] ?? null) === 'CORRECT' && !$this->tradingPilot()) {
                throw new ApiException('UNSUPPORTED_COMMAND', 'Sales are unavailable here.', 409);
            }
            return $this->ok($this->reviews()->decide($context, $input));
        });
    }

    public function counting(string $action)
    {
        return $this->execute(function ($context) use ($action) {
            $input = $this->input();
            $access = $this->access();
            $changes = Services::changeSequenceService();
            $gate = new CountReadiness(db_connect(),$changes);
            if ($action === 'count-hold') {
                return $this->ok($access->mutate($context, [], fn () =>
                    $gate->transition($context,$this->trust(),$this->proof(),$input)));
            }
            $scope = $input['scope'] ?? null;
            if (!in_array($scope,['CASH','STOCK','FULL'],true)) {
                throw new ApiException('VALIDATION_FAILED','Choose a shop check.',422);
            }
            $secret = (string)config('Encryption')->key;
            $proof = new ReadinessProof($secret);
            if ($action === 'count-plan') {
                CashControlInput::only($input,['scope','id']);
                return $this->ok($access->mutate($context,['reconciliation.view','reconciliation.start'],fn () =>
                    $gate->plan($context,$scope,CashControlInput::uuid($input['id'] ?? null),$proof)));
            }
            if (!CountReadiness::sheetsEnabled()) {
                throw new ApiException('UNSUPPORTED_COMMAND','Use the online count in this shop.',409);
            }
            $service = new ControlService(db_connect(),$access,Services::auditService(),$changes,$secret,$scope);
            return $this->ok($service->sheet($context,$this->proof(),$input,$action === 'count-upload'));
        });
    }

    public function checkWork()
    {
        return $this->execute(function ($context) {
            $check = new \App\Modules\Sync\Application\RecoveryCheck(db_connect(), $this->access(),
                $this->trust(), Services::changeSequenceService());
            return $this->ok($check->run($context, $this->proof(), $this->input()) + [
                'trading' => $this->tradingPilot(), 'movements' => $this->movementPilot(),
                'expense' => $this->expensePilot() || $this->movementPilot(),
            ]);
        });
    }

    public function progress()
    {
        return $this->execute(fn ($context) => $this->ok($this->reviews()->report($context, $this->proof(), $this->input())));
    }

    private function expensePilot(): bool
    {
        return in_array(ENVIRONMENT, ['development', 'testing'], true)
            && filter_var(env('offline.expensePilot', false), FILTER_VALIDATE_BOOLEAN);
    }

    private function tradingPilot(): bool
    {
        return in_array(ENVIRONMENT, ['development', 'testing'], true)
            && filter_var(env('offline.tradingPilot', false), FILTER_VALIDATE_BOOLEAN);
    }

    private function movementPilot(): bool
    {
        return in_array(ENVIRONMENT, ['development', 'testing'], true)
            && filter_var(env('offline.movementPilot', false), FILTER_VALIDATE_BOOLEAN);
    }

    public function exchange(string $action)
    {
        return $this->execute(function ($context) use ($action) {
            if (!$this->expensePilot() && !$this->tradingPilot() && !$this->movementPilot()) {
                throw new ApiException('UNSUPPORTED_COMMAND', 'This shop still needs internet to record transactions.', 409);
            }
            $message = \App\Modules\Sync\Domain\OperationEnvelope::read($this->request->getBody());
            $db = db_connect();
            $type = $message->command['type'];
            $allowed = match ($type) {
                'money.expense' => $this->expensePilot() || $this->movementPilot(),
                'money.withdraw', 'money.introduce', 'intake.receive', 'stock.remove' => $this->movementPilot(),
                default => $this->tradingPilot(),
            };
            if (!$allowed) {
                throw new ApiException('UNSUPPORTED_COMMAND', 'This type of record is unavailable here.', 409);
            }
            if (str_starts_with($type, 'money.')) (new \App\Modules\FinancialMovement\Infrastructure\FinancialMovementSchema($db))->requireReady();
            $audit = Services::auditService();
            $changes = Services::changeSequenceService();
            $participant = new \App\Modules\FinancialMovement\Application\MovementRecordingService(
                $db, $this->access(), $audit, $changes, Services::requestContext()
            );
            $exchange = new \App\Modules\Sync\Application\OperationExchange($db, $audit, $changes, $participant,
                new \App\Modules\Sync\Application\TradingOperations($db, $this->access(), $audit, $changes, Services::requestContext()));
            return $this->ok($exchange->run($context, $this->proof(), $message, $action === 'outcome'));
        });
    }

    public function download(string $action)
    {
        return $this->execute(function ($context) use ($action) {
            $service = new ShopDownload(db_connect(), $this->access(), $this->trust(), Services::changeSequenceService());
            $page = $service->run($context, $this->proof(), $action, $this->input());
            if (!empty($page['complete'])) {
                $page['reviews'] = db_connect()->tableExists('sync_resolutions') && db_connect()->fieldExists('reported_at','device_sync_cursors');
                $page['trading'] = $this->tradingPilot();
                $page['movements'] = $this->movementPilot();
            }
            return $this->ok($page);
        });
    }

    public function trustStatus()
    {
        return $this->execute(function ($context) {
            $status = $this->trust()->status($context, $this->proof());
            $device = $this->query()->authenticated($context,$this->proof());
            $status['generation'] = db_connect()->table('sync_generations')->where('status', 'ACTIVE')
                ->get()->getRowArray()['generation_uuid'] ?? null;
            $status['device'] = $device['public_id'] ?? null;
            $active = db_connect()->table('reconciliation_sessions')->select('public_id,status')->where([
                'tenant_id'=>$context->tenantId,'shop_id'=>$context->shopId,'control_kind'=>'STANDARD',
            ])->whereIn('status',['COUNTING','COUNTS_COMMITTED','REVIEW'])->get()->getResultArray();
            $status['count_active'] = (bool)$active;
            $status['counting'] = array_values(array_map(static fn ($row) => hash('sha256',$row['public_id']),
                array_filter($active,static fn ($row) => $row['status'] === 'COUNTING')));
            $status['expense_pilot'] = $this->expensePilot();
            $status['view'] = Services::changeSequenceService()->viewStamp($context->tenantId, $context->shopId);
            return $this->ok($status);
        });
    }

    public function provision()
    {
        return $this->confirmOffline(false);
    }

    public function renew()
    {
        return $this->confirmOffline(true);
    }

    private function confirmOffline(bool $renew)
    {
        return $this->execute(function ($context) use ($renew) {
            $input = $this->input();
            DeviceInput::only($input, $renew ? ['password', 'provision_id'] : ['password']);
            $id = $renew ? DeviceInput::uuid($input['provision_id'] ?? null) : null;
            $password = $input['password'] ?? null;
            $user = auth()->user();
            if (!$user || !$user->active || !is_string($password) || $password === ''
                || !auth()->check(['email' => $user->email, 'password' => $password])->isOK()) {
                throw new ApiException('REAUTH_REQUIRED', 'Confirm your current account password.', 403);
            }
            return $this->ok($this->trust()->issue($context, $this->proof(), $id));
        });
    }

    public function register()
    {
        return $this->execute(fn($context) => $this->result($this->deviceService()->register($context, $this->input(), $this->proof())));
    }

    public function validateCurrent()
    {
        return $this->execute(function ($context) {
            \App\Modules\Device\Application\DeviceInput::only($this->input(), []);
            return $this->result($this->deviceService()->validateCurrent($context, $this->proof()));
        });
    }

    public function rename(string $id)
    {
        return $this->execute(fn($context) => $this->result($this->deviceService()->rename($context, $id, $this->input())));
    }

    public function revoke(string $id)
    {
        return $this->execute(fn($context) => $this->result($this->deviceService()->revoke($context, $id, $this->input())));
    }

    public function recover(string $id)
    {
        return $this->execute(fn($context) => $this->result($this->deviceService()->recover($context, $id, $this->input())));
    }
}
