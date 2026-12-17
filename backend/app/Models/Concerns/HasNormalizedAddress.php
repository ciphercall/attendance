<?php

namespace App\Models\Concerns;

use App\Services\Geo\AddressNormalizer;
use Illuminate\Database\Eloquent\Casts\Attribute;

/**
 * Display-time GPS address cleanup. The raw column stays untouched so the
 * original device payload can still be audited.
 */
trait HasNormalizedAddress
{
    protected function displayAddress(): Attribute
    {
        return Attribute::make(
            get: fn () => app(AddressNormalizer::class)->clean($this->address ?? null),
        );
    }

    protected function displayCoordinates(): Attribute
    {
        return Attribute::make(
            get: fn () => app(AddressNormalizer::class)->formatCoords(
                $this->lat ?? null,
                $this->lng ?? null,
            ),
        );
    }
}
