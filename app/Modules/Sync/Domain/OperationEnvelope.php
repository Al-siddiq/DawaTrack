<?php

declare(strict_types=1);

namespace App\Modules\Sync\Domain;

use App\Exceptions\ApiException;
use App\Modules\Device\Application\DeviceInput;

/** Restricted JCS subset. All object keys are fixed ASCII, numbers are small integers. */
final readonly class OperationEnvelope
{
    private function __construct(public array $command, public string $evidence, public string $hash, public ?self $linked) {}

    private static function check(bool $condition): void
    {
        if (!$condition) {
            throw new ApiException('INVALID_COMMAND', 'Check the saved record and app version.', 422);
        }
    }

    public static function read(string $raw): self
    {
        self::check(strlen($raw) <= 131072);
        $input = json_decode($raw, false, 8);
        self::check(is_object($input) && is_object($input->command ?? null) && is_object($input->command->payload ?? null));
        $cmd = (array) $input->command;
        if (in_array($cmd['type'] ?? '', ['money.expense','money.withdraw','money.introduce'], true)) self::check(strlen($raw) <= 32768);
        $payload = (array) $cmd['payload'];
        // Count object keys before decoding can hide duplicates, including escaped aliases.
        preg_match_all('~"(?:[^"\\\\]++|\\\\.)*+"\s*:?~s', $raw, $tokens);
        $count = count(array_filter($tokens[0], static fn ($token) => str_ends_with($token, ':')));
        self::check($count === self::keys($input));
        self::shape((array) $input, ($cmd['type'] ?? null) === 'customer.credit_create'
            ? ['command','grant_evidence','linked_sale'] : ['command','grant_evidence']);
        self::check(is_string($input->grant_evidence ?? null) && $input->grant_evidence !== '');
        $ids = ['operation_id','resource_id','device_id','provision_id','generation'];
        $keys = [...$ids, 'protocol','version','type','provision_version','client_sequence','client_occurred_at',
            'device_local_offset_minutes','depends_on','payload'];
        self::check(count($cmd) === count($keys) && !array_diff($keys, array_keys($cmd)));
        self::check($cmd['protocol'] === 1 && $cmd['version'] === 1 && is_string($cmd['type']));
        foreach ($ids as $field) {
            DeviceInput::uuid($cmd[$field]);
        }
        foreach (['client_sequence','provision_version'] as $field) {
            $n = $cmd[$field];
            self::check(is_string($n) && preg_match('/^[1-9][0-9]{0,19}$/D', $n)
                && (strlen($n) < 20 || strcmp($n, '18446744073709551615') <= 0));
        }
        $date = $cmd['client_occurred_at'];
        self::check(is_string($date) && preg_match('/^[1-9]\d{3}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{6}$/D', $date)
            && (\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $date, new \DateTimeZone('UTC')) ?: null)?->format('Y-m-d H:i:s.u') === $date);
        self::check(is_int($cmd['device_local_offset_minutes']) && abs($cmd['device_local_offset_minutes']) <= 840);
        self::check(is_array($cmd['depends_on']) && count($cmd['depends_on']) <= 200);
        $previous = '';
        foreach ($cmd['depends_on'] as $id) {
            self::check(strcmp(DeviceInput::uuid($id), $previous) > 0 && $id !== $cmd['operation_id']);
            $previous = $id;
        }
        self::payload($cmd, $payload);
        $cmd = self::sorted($cmd);
        $linked = null;
        if ($cmd['type'] === 'customer.credit_create') {
            self::check(is_object($input->linked_sale ?? null) && ($input->linked_sale->type ?? null) === 'sale.complete');
            $linked = self::read(json_encode(['command' => $input->linked_sale, 'grant_evidence' => $input->grant_evidence], JSON_THROW_ON_ERROR));
            $sale = $linked->command;
            foreach (['device_id','provision_id','provision_version','generation','client_occurred_at','device_local_offset_minutes'] as $field) {
                self::check($cmd[$field] === $sale[$field]);
            }
            self::check($sale['operation_id'] === $payload['linked_sale_operation_id']
                && $sale['depends_on'] === [$cmd['operation_id']]
                && ($sale['payload']['customer_public_id'] ?? null) === $cmd['resource_id']
                && $sale['client_sequence'] === (string) ((int) $cmd['client_sequence'] + 1));
        }
        $bytes = json_encode($cmd, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
        return new self($cmd, $input->grant_evidence, hash('sha256', $bytes, true), $linked);
    }

    private static function shape(array $data, array $required, array $optional = []): void
    {
        self::check(!array_diff($required, array_keys($data)));
        DeviceInput::only($data, [...$required, ...$optional]);
    }

    private static function amount(mixed $text, bool $signed = false): void
    {
        self::check(is_string($text) && preg_match('/^(0|[1-9][0-9]{0,16})\.[0-9]{2}$/D',
            $signed && str_starts_with($text, '-') ? substr($text, 1) : $text));
    }

    private static function payload(array $cmd, array $p): void
    {
        switch ($cmd['type']) {
            case 'intake.receive':
                self::shape($p, ['intake_kind','items'], ['reference','notes']);
                self::check($p['intake_kind'] === 'RECEIPT' && is_array($p['items']) && count($p['items']) >= 1 && count($p['items']) <= 200);
                foreach (['reference','notes'] as $key) {
                    if (array_key_exists($key, $p)) self::check(is_string($p[$key]));
                }
                foreach ($p['items'] as $i => $item) {
                    self::check(is_object($item));
                    $line = (array) $item;
                    self::shape($line, ['line_number','product_public_id','observed_unit','quantity','unit_cost'], ['observed_version']);
                    self::check($line['line_number'] === $i + 1 && is_string($line['unit_cost'])
                        && preg_match('/^(0|[1-9][0-9]{0,12})\.[0-9]{6}$/D', $line['unit_cost']));
                    self::stock($line);
                }
                break;
            case 'stock.remove':
                self::shape($p, ['movement_type','product_public_id','observed_unit','quantity','reason'], ['observed_version']);
                self::check(in_array($p['movement_type'], ['DAMAGED','EXPIRED','OWNER_WITHDRAWAL'], true) && is_string($p['reason']));
                self::stock($p);
                break;
            case 'money.withdraw':
            case 'money.introduce':
            case 'money.expense':
                ExpenseEnvelope::validate($p);
                break;
            case 'customer.credit_create':
                self::shape($p, ['display_name','linked_sale_operation_id'], ['phone','notes']);
                DeviceInput::uuid($p['linked_sale_operation_id']);
                self::check(!$cmd['depends_on']);
                foreach ($p as $value) self::check(is_string($value));
                break;
            case 'sale.complete':
                self::shape($p, ['items','cash_amount','transfer_amount'], ['customer_public_id','due_date']);
                self::amount($p['cash_amount']);
                self::amount($p['transfer_amount']);
                if (array_key_exists('customer_public_id', $p)) DeviceInput::uuid($p['customer_public_id']);
                if (array_key_exists('due_date', $p)) self::check(is_string($p['due_date']));
                self::check(is_array($p['items']) && count($p['items']) > 0 && count($p['items']) <= 200);
                $seen = [];
                foreach ($p['items'] as $i => $item) {
                    self::check(is_object($item));
                    $line = (array) $item;
                    self::shape($line, ['public_id','line_number','product_public_id','observed_unit','observed_price',
                        'unit_selling_price','quantity'], ['observed_version']);
                    $id = DeviceInput::uuid($line['public_id']);
                    DeviceInput::uuid($line['product_public_id']);
                    self::check(!isset($seen[$id]) && $line['line_number'] === $i + 1 && is_string($line['observed_unit']));
                    $seen[$id] = true;
                    if (array_key_exists('observed_version', $line)) self::check(is_string($line['observed_version']));
                    self::amount($line['observed_price']);
                    self::amount($line['unit_selling_price']);
                    self::check(is_string($line['quantity']) && preg_match('/^(0|[1-9][0-9]{0,14})\.[0-9]{4}$/D', $line['quantity']));
                }
                break;
            case 'debt.collect':
                self::shape($p, ['customer_public_id','channel','amount','allocation_mode','allocations','reviewed_bills'], ['external_reference']);
                DeviceInput::uuid($p['customer_public_id']);
                self::amount($p['amount']);
                self::check(is_string($p['channel']) && is_string($p['allocation_mode']) && !empty($p['reviewed_bills']));
                if (array_key_exists('external_reference', $p)) self::check(is_string($p['external_reference']));
                foreach (['allocations','reviewed_bills'] as $key) {
                    self::check(is_array($p[$key]) && count($p[$key]) <= 200);
                    foreach ($p[$key] as $bill) {
                        self::check(is_object($bill));
                        $bill = (array) $bill;
                        $ref = isset($bill['sale_operation_id']) ? 'sale_operation_id' : 'receivable_public_id';
                        self::shape($bill, $key === 'allocations' ? [$ref,'amount'] :
                            [$ref,'outstanding_amount','adjustment_delta','collected_amount','due_date','applied_amount']);
                        DeviceInput::uuid($bill[$ref]);
                        if ($ref === 'sale_operation_id') self::check(in_array($bill[$ref], $cmd['depends_on'], true));
                        foreach ($bill as $field => $value) {
                            if ($field === 'due_date') self::check(is_null($value) || is_string($value));
                            elseif ($field !== $ref) self::amount($value, $field === 'adjustment_delta');
                        }
                    }
                }
                break;
            default:
                self::check(false);
        }
    }

    private static function stock(array $line): void
    {
        DeviceInput::uuid($line['product_public_id']);
        self::check(is_string($line['observed_unit']) && trim($line['observed_unit']) !== '');
        if (array_key_exists('observed_version', $line)) self::check(is_string($line['observed_version']));
        self::check(is_string($line['quantity']) && preg_match('/^(0|[1-9][0-9]{0,14})\.[0-9]{4}$/D', $line['quantity']));
    }

    private static function keys(mixed $value): int
    {
        if (!is_object($value) && !is_array($value)) return 0;
        $count = is_object($value) ? count((array) $value) : 0;
        foreach ($value as $child) $count += self::keys($child);
        return $count;
    }

    private static function sorted(mixed $value): mixed
    {
        if (is_object($value)) $value = (array) $value;
        if (!is_array($value)) return $value;
        if (!array_is_list($value)) ksort($value, SORT_STRING);
        return array_map(self::sorted(...), $value);
    }

    public function permissions(): array
    {
        $p = $this->command['payload'];
        return match ($this->command['type']) {
            'intake.receive' => ['inventory.intake'],
            'stock.remove' => ['inventory.adjust'],
            'money.withdraw', 'money.introduce', 'money.expense' => ['financial.view','financial.record'],
            'customer.credit_create' => ['customer.view','customer.manage','sale.view','sale.record',
                ...((isset($p['phone']) || isset($p['notes'])) ? ['customer.private'] : [])],
            'sale.complete' => ['sale.view','sale.record'],
            'debt.collect' => ['customer.view','debt.view','debt.payment.record',
                ...($p['allocation_mode'] === 'EXPLICIT' ? ['debt.payment.allocate'] : [])],
        };
    }
}
