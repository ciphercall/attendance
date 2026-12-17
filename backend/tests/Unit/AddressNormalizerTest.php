<?php

namespace Tests\Unit;

use App\Services\Geo\AddressNormalizer;
use Tests\TestCase;

/**
 * Display-time GPS address cleanup. No database is touched: the normalizer is a
 * pure value object, so every rule can be asserted directly.
 */
class AddressNormalizerTest extends TestCase
{
    private AddressNormalizer $normalizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->normalizer = new AddressNormalizer;
    }

    public function test_leading_plus_code_is_stripped(): void
    {
        $this->assertSame(
            'Jummapara Rd, Rangpur',
            $this->normalizer->clean('Q734+4J4, Jummapara Rd, Rangpur'),
        );
    }

    public function test_plus_code_without_a_trailing_street_leaves_nothing(): void
    {
        $this->assertNull($this->normalizer->clean('Q734+4J4'));
    }

    public function test_plain_street_address_is_returned_untouched(): void
    {
        $this->assertSame(
            '12 Jummapara Rd, Rangpur',
            $this->normalizer->clean('12 Jummapara Rd, Rangpur'),
        );

        $this->assertSame(
            'House 3, Road 2, Maghbazar, Dhaka-1217, Bangladesh',
            $this->normalizer->clean('House 3, Road 2, Maghbazar, Dhaka-1217, Bangladesh'),
        );
    }

    public function test_from_geocoder_results_prefers_the_street_led_result(): void
    {
        $value = $this->normalizer->fromGeocoderResults([
            ['formatted_address' => 'Q734+4J4, Rangpur'],
            ['formatted_address' => 'Jummapara Rd, Rangpur'],
        ]);

        $this->assertSame('Jummapara Rd, Rangpur', $value);
    }

    public function test_from_geocoder_results_falls_back_to_the_first_formatted_address(): void
    {
        $value = $this->normalizer->fromGeocoderResults([
            ['formatted_address' => 'Q734+4J4, Rangpur'],
        ]);

        // The only result is a Plus Code, so the code is stripped and the
        // remaining locality is still better than nothing.
        $this->assertSame('Rangpur', $value);
    }

    public function test_from_geocoder_results_handles_empty_input(): void
    {
        $this->assertNull($this->normalizer->fromGeocoderResults(null));
        $this->assertNull($this->normalizer->fromGeocoderResults([]));
    }

    public function test_geocoder_junk_values_are_null(): void
    {
        foreach (['location address', 'Unnamed Road', 'null', 'N/A', '—'] as $junk) {
            $this->assertNull(
                $this->normalizer->clean($junk),
                "Expected [{$junk}] to be treated as junk.",
            );
        }
    }

    public function test_junk_detection_ignores_case_and_padding(): void
    {
        $this->assertTrue($this->normalizer->isJunk('  LOCATION ADDRESS '));
        $this->assertTrue($this->normalizer->isJunk('unnamed road'));
        $this->assertFalse($this->normalizer->isJunk('Jummapara Rd, Rangpur'));
    }

    public function test_empty_values_are_null(): void
    {
        $this->assertNull($this->normalizer->clean(null));
        $this->assertNull($this->normalizer->clean(''));
        $this->assertNull($this->normalizer->clean('   '));
        $this->assertNull($this->normalizer->clean(' , '));
    }

    public function test_coordinate_only_strings_are_null(): void
    {
        $this->assertNull($this->normalizer->clean('23.8103, 90.4125'));
        $this->assertNull($this->normalizer->clean('23.8103;90.4125'));
        $this->assertNull($this->normalizer->clean('-23.8103, -90.4125'));
        $this->assertNull($this->normalizer->clean('23°48\'37"N'));
    }

    public function test_postal_only_values_are_null(): void
    {
        $this->assertNull($this->normalizer->clean('1207'));
        $this->assertNull($this->normalizer->clean('BD-1207'));
    }

    public function test_format_coords_renders_lat_lng_pair(): void
    {
        $this->assertSame('23.8103, 90.4125', $this->normalizer->formatCoords(23.8103, 90.4125));
        $this->assertSame('23.8103, 90.4125', $this->normalizer->formatCoords('23.8103', '90.4125'));
        $this->assertSame('23.810312, 90.412568', $this->normalizer->formatCoords(23.8103123, 90.4125678));
    }

    public function test_format_coords_rejects_zero_zero_and_invalid_values(): void
    {
        $this->assertNull($this->normalizer->formatCoords(0, 0));
        $this->assertNull($this->normalizer->formatCoords(0.0, 0.0));
        $this->assertNull($this->normalizer->formatCoords(null, null));
        $this->assertNull($this->normalizer->formatCoords(23.8103, null));
        $this->assertNull($this->normalizer->formatCoords('north', 'east'));
        $this->assertNull($this->normalizer->formatCoords(91.0, 90.4125));
        $this->assertNull($this->normalizer->formatCoords(23.8103, 181.0));
    }

    public function test_display_prefers_the_geocoded_street_address(): void
    {
        $display = $this->normalizer->display(
            'Stored address, Rangpur',
            [['formatted_address' => 'Jummapara Rd, Rangpur']],
            23.8103,
            90.4125,
        );

        $this->assertSame('Jummapara Rd, Rangpur', $display);
    }

    public function test_display_prefers_the_stored_address_over_components(): void
    {
        $geocoderResults = [[
            'formatted_address' => 'Q734+4J4',
            'address_components' => [
                ['long_name' => 'Jummapara Rd', 'types' => ['route']],
                ['long_name' => 'Rangpur', 'types' => ['locality']],
            ],
        ]];

        $display = $this->normalizer->display('Stored Rd, Rangpur', $geocoderResults, 23.8103, 90.4125);

        $this->assertSame('Stored Rd, Rangpur', $display);
    }

    public function test_display_rebuilds_the_address_from_components(): void
    {
        $geocoderResults = [[
            'formatted_address' => null,
            'address_components' => [
                ['long_name' => 'Jummapara Rd', 'types' => ['route']],
                ['long_name' => 'Rangpur', 'types' => ['locality']],
                ['long_name' => 'Rangpur Division', 'types' => ['administrative_area_level_1']],
                ['long_name' => 'Bangladesh', 'types' => ['country']],
            ],
        ]];

        $display = $this->normalizer->display(null, $geocoderResults, 23.8103, 90.4125);

        $this->assertSame('Jummapara Rd, Rangpur, Rangpur Division, Bangladesh', $display);
    }

    public function test_display_falls_back_to_coordinates(): void
    {
        $this->assertSame('23.8103, 90.4125', $this->normalizer->display(null, null, 23.8103, 90.4125));
        $this->assertSame('23.8103, 90.4125', $this->normalizer->display('location address', null, 23.8103, 90.4125));
        $this->assertSame('23.8103, 90.4125', $this->normalizer->display('Q734+4J4', [], 23.8103, 90.4125));
    }

    public function test_display_returns_null_when_nothing_is_usable(): void
    {
        $this->assertNull($this->normalizer->display(null, null, null, null));
        $this->assertNull($this->normalizer->display('Unnamed Road', null, 0, 0));
    }
}
