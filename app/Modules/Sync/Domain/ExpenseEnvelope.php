<?php

declare(strict_types=1);

namespace App\Modules\Sync\Domain;

use App\Exceptions\ApiException;
use App\Modules\Device\Application\DeviceInput;

/** Restricted JCS subset. All object keys are fixed ASCII, numbers are small integers. */
final readonly class ExpenseEnvelope
{
    private function __construct(public array $command, public string $evidence, public string $hash) {}

    private static function check(bool $condition): void
    {
        if (!$condition) {
            throw new ApiException('INVALID_COMMAND', 'Check the saved record and app version.', 422);
        }
    }

    public static function read(string $raw): self
    {
        self::check(strlen($raw) <= 32768);
        $input = json_decode($raw, false, 8);
        self::check(is_object($input) && is_object($input->command ?? null) && is_object($input->command->payload ?? null));
        $cmd = (array) $input->command;
        $payload = (array) $cmd['payload'];
        // Count object keys before decoding can hide duplicates, including escaped aliases.
        preg_match_all('~"(?:[^"\\\\]++|\\\\.)*+"\s*:?~s', $raw, $tokens);
        $count = count(array_filter($tokens[0], static fn ($token) => str_ends_with($token, ':')));
        self::check($count === 2 + count($cmd) + count($payload) && count((array) $input) === 2);
        self::check(is_string($input->grant_evidence ?? null) && $input->grant_evidence !== '');
        $ids = ['operation_id','resource_id','device_id','provision_id','generation'];
        $keys = [...$ids, 'protocol','version','type','provision_version','client_sequence','client_occurred_at',
            'device_local_offset_minutes','depends_on','payload'];
        self::check(count($cmd) === count($keys) && !array_diff($keys, array_keys($cmd)));
        self::check($cmd['protocol'] === 1 && $cmd['version'] === 1 && $cmd['type'] === 'money.expense');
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
        DeviceInput::only($payload, ['amount','channel','description','external_reference']);
        self::check(!array_diff(['amount','channel','description'], array_keys($payload)));
        foreach ($payload as $value) {
            self::check(is_string($value));
        }
        self::check((bool) preg_match('/^(0|[1-9][0-9]{0,16})\.[0-9]{2}$/D', $payload['amount']));
        ksort($payload, SORT_STRING);
        $cmd['payload'] = $payload;
        ksort($cmd, SORT_STRING);
        $bytes = json_encode($cmd, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
        return new self($cmd, $input->grant_evidence, hash('sha256', $bytes, true));
    }
}
