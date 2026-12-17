<?php

namespace App\Support\Marketing;

/**
 * The farm classification captured on the mobile "Add farm" form.
 *
 * Stored on `mkt_parties.visit_type` — the column name predates the label.
 * The UI calls it "Farm type"; `mkt_parties.farm_type` (broiler/layer/color)
 * is the separate "Farm category".
 */
final class FarmType
{
    public const REGULAR = 'regular_farm';

    public const MODEL = 'model_farm';

    public const OTHER = 'other_farm';

    public const VALUES = [self::REGULAR, self::MODEL, self::OTHER];

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            self::REGULAR => 'Regular farm',
            self::MODEL => 'Model farm',
            self::OTHER => 'Other farm',
        ];
    }

    public static function isValid(?string $value): bool
    {
        return in_array((string) $value, self::VALUES, true);
    }

    public static function label(?string $value, string $fallback = '—'): string
    {
        $value = (string) $value;

        return self::labels()[$value] ?? ($value !== '' ? $value : $fallback);
    }

    /**
     * Dropdown options. `all` is the no-filter sentinel, `none` selects the
     * rows written before the column existed.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        $options = [['value' => 'all', 'label' => 'All farm types']];

        foreach (self::labels() as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }

        $options[] = ['value' => 'none', 'label' => 'Not set'];

        return $options;
    }

    public static function badgeTone(?string $value): string
    {
        return match ((string) $value) {
            self::REGULAR => 'info',
            self::MODEL => 'success',
            self::OTHER => 'warning',
            default => 'muted',
        };
    }
}
