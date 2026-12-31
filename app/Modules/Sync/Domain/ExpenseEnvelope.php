<?php

declare(strict_types=1);

namespace App\Modules\Sync\Domain;

use App\Exceptions\ApiException;
use App\Modules\Device\Application\DeviceInput;

/** Restricted JCS subset. All object keys are fixed ASCII, numbers are small integers. */
final readonly class ExpenseEnvelope
{
    private static function check(bool $condition): void
    {
        if (!$condition) {
            throw new ApiException('INVALID_COMMAND', 'Check the saved record and app version.', 422);
        }
    }

    public static function validate(array $payload): void
    {
        DeviceInput::only($payload, ['amount','channel','description','external_reference']);
        self::check(!array_diff(['amount','channel','description'], array_keys($payload)));
        foreach ($payload as $value) {
            self::check(is_string($value));
        }
        self::check((bool) preg_match('/^(0|[1-9][0-9]{0,16})\.[0-9]{2}$/D', $payload['amount']));
    }
}
