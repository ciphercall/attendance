<?php

namespace Tests\Feature;

use App\Models\Marketing\MktCompany;
use Database\Seeders\MarketingCompanySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The curated Bangladesh feed and chicks master.
 *
 * The source sheet is not clean data and the seeder has to be honest about that:
 * a placeholder row with no SL, one cell carrying an en-dash that must render as
 * an em-dash, and capability flags that are not booleans at all.
 */
class MarketingCompanySeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(MarketingCompanySeeder::class);
    }

    public function test_all_ninety_three_companies_load(): void
    {
        $this->assertSame(93, MktCompany::query()->count());
    }

    public function test_the_placeholder_row_is_excluded(): void
    {
        // Every sheet ends with an "Others New Compnay" row that has no SL. It
        // is a placeholder for future entries, not a company.
        $this->assertFalse(MktCompany::query()->where('name', 'like', '%Others New%')->exists());
    }

    public function test_the_rows_span_the_three_categories(): void
    {
        $counts = MktCompany::query()
            ->selectRaw('category, count(*) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        $this->assertSame(19, (int) $counts['both']);
        $this->assertSame(58, (int) $counts['feed']);
        $this->assertSame(16, (int) $counts['chicks']);
    }

    public function test_an_unknown_flag_stays_null_rather_than_becoming_false(): void
    {
        // SL 13 Padma Feed & Chicks records breeder = "Unknown". Storing that as
        // false would assert the company does not breed, which is the opposite of
        // what the source research said.
        $padma = MktCompany::query()->where('source_id', 13)->firstOrFail();

        $this->assertNull($padma->breeder);
        $this->assertTrue($padma->feed);
        $this->assertTrue($padma->chicks);
    }

    public function test_an_explicit_no_is_still_stored_as_false(): void
    {
        $aleya = MktCompany::query()->where('source_id', 20)->firstOrFail();

        $this->assertTrue($aleya->feed);
        $this->assertFalse($aleya->chicks);
        $this->assertFalse($aleya->breeder);
    }

    public function test_a_not_verified_flag_is_null_and_the_qualifier_is_kept(): void
    {
        // BRAC Poultry is the messiest row in the sheet: feed "Not verified",
        // chicks and breeder "Historical/Verify".
        $brac = MktCompany::query()->where('name', 'BRAC Poultry')->firstOrFail();

        $this->assertNull($brac->feed);
        $this->assertNull($brac->chicks);
        $this->assertNull($brac->breeder);
        $this->assertStringContainsString('Not verified', (string) $brac->notes);
        $this->assertStringContainsString('Historical/Verify', (string) $brac->notes);
    }

    public function test_the_damaged_name_is_repaired_with_an_em_dash(): void
    {
        // SL 47 arrived with an en-dash (U+2013) where the separator belongs. It
        // is normalised to an em-dash (U+2014) on the way in.
        $paragon = MktCompany::query()->where('source_id', 47)->firstOrFail();

        $emDash = json_decode('"\u2014"');

        $this->assertSame(
            'Paragon Agro & Dairy Ltd. '.$emDash.' Feed Division',
            $paragon->name,
        );
        $this->assertStringNotContainsString(json_decode('"\ufffd"'), $paragon->name);
        // The en-dash it arrived with must be gone, not merely joined by more.
        $this->assertStringNotContainsString(json_decode('"\u2013"'), $paragon->name);
    }

    public function test_the_apostrophe_spelling_of_a_curated_company_name_is_preserved(): void
    {
        // SL 19 spells it with an apostrophe — the app's default-company match
        // has to cope with both spellings, so the stored name must not be
        // normalised.
        $company = MktCompany::query()->where('source_id', 19)->firstOrFail();

        $this->assertSame("People's Poultry & Hatchery Ltd.", $company->name);
    }

    public function test_every_row_is_curated_so_a_sync_cannot_overwrite_it(): void
    {
        $this->assertSame(0, MktCompany::query()->where('source', '!=', 'manual')->count());
    }

    public function test_reseeding_is_idempotent(): void
    {
        $before = MktCompany::query()->count();

        $this->seed(MarketingCompanySeeder::class);

        $this->assertSame($before, MktCompany::query()->count());
    }

    public function test_reseeding_does_not_retire_a_disabled_company(): void
    {
        // `is_active` is an editorial decision. Re-seeding after a sheet update
        // must not silently put a company an officer stopped seeing back on.
        $aleya = MktCompany::query()->where('source_id', 20)->firstOrFail();
        $aleya->update(['is_active' => false]);

        $this->seed(MarketingCompanySeeder::class);

        $this->assertFalse(
            MktCompany::query()->where('source_id', 20)->firstOrFail()->is_active,
        );
    }
}