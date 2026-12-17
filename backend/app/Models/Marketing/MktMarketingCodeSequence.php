<?php

namespace App\Models\Marketing;

use Illuminate\Database\DeadlockException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Monotonic per-(prefix, period) counter backing the mobile marketing codes.
 *
 * The mobile app asks for the next code when it opens a dealer / farm / market
 * form, then submits it with the record. Deriving that number client-side would
 * collide the moment two field officers opened a form in the same second, so
 * allocation happens here under a row lock instead.
 */
class MktMarketingCodeSequence extends Model
{
    protected $table = 'mkt_marketing_code_sequences';

    /**
     * The primary key is the (prefix, period) pair, and there is no `id`
     * column. Declaring the composite key explicitly is what stops Eloquent
     * from trying to insert or update an `id` it cannot find — without this,
     * `$model->save()` on an existing row fails with
     * "Undefined column: id".
     */
    protected $primaryKey = ['prefix', 'period'];

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'prefix',
        'period',
        'last_value',
    ];

    protected function casts(): array
    {
        return [
            'last_value' => 'integer',
        ];
    }

    /**
     * Reserve and return the next number for a prefix within a period.
     *
     * The period is normally month + 2-digit year (e.g. `0926`), so codes
     * restart at 1 every month. Kept as a caller-supplied string rather than
     * derived here so the period is decided once, by whoever formats the code.
     *
     * `lockForUpdate` serialises concurrent callers on the same row; without it
     * two officers could both read 41 and both be handed 42.
     */
    public static function nextValue(string $prefix, string $period): int
    {
        $attempts = 0;

        while (true) {
            $attempts++;

            try {
                return DB::transaction(fn () => self::bump($prefix, $period));
            } catch (UniqueConstraintViolationException|DeadlockException $e) {
                // Two distinct races, both resolved by simply trying again.
                //
                // Unique violation: a rival request created the (prefix, period)
                // row between our read and our insert. Postgres aborts the whole
                // transaction on that error, so the retry cannot happen inside
                // this one — DB::transaction has already rolled back by the time
                // control reaches the catch.
                //
                // Deadlock: the row lock contended and Postgres picked us as the
                // victim. Retrying is the documented remedy.
                if ($attempts >= 5) {
                    throw $e;
                }
            }
        }
    }

    /**
     * One allocation attempt. Must run inside a transaction.
     *
     * @throws UniqueConstraintViolationException when a rival created the row first
     */
    private static function bump(string $prefix, string $period): int
    {
        $row = static::query()
            ->where('prefix', $prefix)
            ->where('period', $period)
            ->lockForUpdate()
            ->first();

        if ($row === null) {
            static::query()->create([
                'prefix' => $prefix,
                'period' => $period,
                'last_value' => 1,
            ]);

            return 1;
        }

        $next = $row->last_value + 1;
        // A direct query rather than $row->save(): the row was read under a row
        // lock, so writing back through a fresh update keeps this to a single
        // statement and avoids re-deriving the composite key.
        static::query()
            ->where('prefix', $prefix)
            ->where('period', $period)
            ->update(['last_value' => $next, 'updated_at' => now()]);

        return $next;
    }
}