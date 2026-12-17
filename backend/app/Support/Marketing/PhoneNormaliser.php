<?php

namespace App\Support\Marketing;

use Illuminate\Database\Eloquent\Model;

/**
 * Canonical stored form of a phone number.
 *
 * `01712345678`, `+8801712345678`, `008801712345678` and `01712-345678` are all
 * the same number. The `phone` columns carry **unique indexes**, and those
 * compare raw strings — so without normalisation the same subscriber could be
 * registered several times by writing their number differently.
 *
 * What lands in the column is a **canonical national form**: formatting removed,
 * country code dropped, and a single leading trunk `0` restored. That keeps the
 * stored value something a person can read back and dial — `1712345678` is not,
 * and the app's detail screens display this column verbatim.
 *
 * The trunk zero is re-added deliberately. Stripping it (`1712345678`) is the
 * most compact canonical form, but it is not what anyone expects to see, and
 * normalising is not a licence to change what the officer typed into a field
 * the app then shows back to them.
 *
 * Applied on write by both `MktParty` and `MktMarket`, which is what makes the
 * unique index meaningful. The app applies the same rule client-side to warn
 * before submitting, but the server is the authority: a request that skips the
 * app still gets normalised here.
 */
final class PhoneNormaliser
{
    /** Longest number accepted, guard against junk pasted into the field. */
    private const MAX_DIGITS = 15;

    /**
     * Strip formatting and the country code, then restore the national trunk
     * prefix.
     *
     * Returns null for anything unusable, so a blank or non-numeric value never
     * occupies the unique column.
     */
    public static function digits(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        // Keep digits and a leading plus only; the plus marks a country code.
        $value = preg_replace('/[^\d+]/', '', $phone) ?? '';

        if ($value === '') {
            return null;
        }

        if (str_starts_with($value, '+88')) {
            $value = substr($value, 3);
        } elseif (str_starts_with($value, '0088')) {
            $value = substr($value, 4);
        }

        if ($value === '') {
            return null;
        }

        if (strlen($value) > self::MAX_DIGITS) {
            return null;
        }

        // Restore the national trunk prefix the country-code form dropped.
        return str_starts_with($value, '0') ? $value : '0'.$value;
    }

    /**
     * Normalise the model's `phone` attribute in place.
     *
     * Used from a `saving` hook so it also covers `PUT` updates, not just
     * creates — otherwise editing a dealer to reformat their number would
     * write a spelling that no longer matches the index.
     */
    public static function applyTo(Model $model, string $attribute = 'phone'): void
    {
        $normalised = self::digits($model->getAttribute($attribute));

        if ($normalised !== $model->getAttribute($attribute)) {
            $model->setAttribute($attribute, $normalised);
        }
    }
}