<?php

namespace App\Support\Reports;

use App\Models\Marketing\MktFarmSurvey;
use Illuminate\Support\Carbon;

/**
 * The single field list for a farm-visit record.
 *
 * The print page and the report's "view details" drawer both render this, so a
 * field can never exist on one and be missing from the other. That drift is
 * exactly why the drawer used to show eight values while the print page showed
 * forty.
 *
 * Labels are the printed labels, character for character: the parity test
 * compares them, so renaming one silently would hide a regression.
 */
final class FarmVisitReportFields
{
    /**
     * The record's header strip: what the print page puts in "Applied Filters".
     *
     * @return list<array{label: string, value: string}>
     */
    public static function header(MktFarmSurvey $survey): array
    {
        return [
            ['label' => 'Survey ID', 'value' => $survey->id ? '#'.$survey->id : '—'],
            ['label' => 'Farm code', 'value' => self::text($survey->party?->code)],
            ['label' => 'Survey date', 'value' => self::date($survey->survey_date)],
            ['label' => 'Status', 'value' => self::text($survey->status)],
        ];
    }

    /**
     * Grouped rows, in print order. `long` marks free text that needs the full
     * width instead of a half-width cell.
     *
     * @return list<array{title: string, rows: list<array{label: string, value: string, long: bool}>}>
     */
    public static function sections(MktFarmSurvey $survey, ?string $employeeName = null): array
    {
        $party = $survey->party;
        $dealer = $survey->dealerParty ?? $party?->parentParty;

        $officer = self::text($employeeName);
        if ($officer === '—' && $survey->employee_id) {
            $officer = 'Employee #'.$survey->employee_id;
        } elseif ($survey->employee_id && $officer !== '—') {
            $officer .= ' (#'.$survey->employee_id.')';
        }

        return [
            self::section('Identity', [
                ['Farm name', self::text($party?->trade_name ?: $party?->name)],
                ['Owner', self::text($party?->owner_name ?? $party?->contact_person)],
                ['Address', self::text($party?->address), true],
                ['Contact', self::contact($party?->phone, $party?->alt_phone)],
                ['Farming years', self::text($survey->farming_years ?? $party?->business_years)],
                ['Dealer name', self::text($dealer?->name ?? $dealer?->trade_name)],
                ['Dealer address', self::text($dealer?->address), true],
                ['Dealer contact', self::text($dealer?->phone)],
                ['Reporting officer', $officer],
            ]),

            self::section('Flock', [
                ['Hatch date', self::date($survey->hatch_date)],
                ['Receiving date', self::dateTime($survey->receiving_date, $survey->receiving_time)],
                ['Breed', self::text($survey->breed)],
                ['DOC company', self::text($survey->doc_company)],
                ['Feed company', self::text($survey->feed_company)],
                ['Quantity', self::text($survey->quantity)],
                ['Age (days)', self::text($survey->age_days)],
                ['Total mortality', self::text($survey->total_mortality)],
                ['Present mortality', self::text($survey->present_mortality)],
                ['Mortality %', self::text($survey->mortality_percent)],
                ['Rest of bird', self::text($survey->rest_of_birds)],
                ['Avg feed intake (g/bird)', self::text($survey->avg_feed_intake_kg)],
                ['Total feed (kg)', self::text($survey->total_feed_intake_kg)],
                ['Production% / FCR', self::productionAndFcr($survey)],
                ['Total body weight (kg)', self::text($survey->total_body_weight_kg)],
                ['Avg body weight (g)', self::text($survey->avg_body_weight_kg)],
                ['Per bag weight (kg)', self::text($survey->bag_weight_kg)],
            ]),

            self::section('Shed', [
                ['Shed design', self::text($survey->shed_design)],
                ['Curtain', self::text($survey->curtain_type)],
                ['Floor', self::text($survey->floor_type)],
                ['Feeder qty', self::text($survey->feeder_qty)],
                ['Drinker qty', self::text($survey->drinker_qty)],
                ['Avg temperature', self::text($survey->avg_temperature)],
                ['Space (sq ft)', self::text($survey->space_note)],
            ]),

            self::section('Ratings (1-5)', [
                ['Biosecurity', self::text($survey->biosecurity_rating)],
                ['Management', self::text($survey->management_rating)],
                ['Technical support', self::text($survey->technical_support_rating)],
                ['Economical solvency', self::text($survey->economic_solvency_rating)],
            ]),

            self::section('Diseases, Problems & Remarks', [
                ['Disease present', $survey->disease_present === null ? '—' : ($survey->disease_present ? 'Yes' : 'No')],
                ['Disease details', self::text($survey->disease_details), true],
                ['Problems', self::text($survey->problems), true],
                ['Remarks (notes)', self::text($survey->notes), true],
                ['Comments', self::text($survey->comments), true],
                ['Territory', self::text($survey->territory)],
                ['Zone', self::text($survey->zone)],
            ]),
        ];
    }

    /**
     * Every label the record renders, grouped or not — used by the parity test
     * and by the copy-to-clipboard payload.
     *
     * @return list<string>
     */
    public static function labels(MktFarmSurvey $survey, ?string $employeeName = null): array
    {
        $labels = array_column(self::header($survey), 'label');

        foreach (self::sections($survey, $employeeName) as $section) {
            foreach ($section['rows'] as $row) {
                $labels[] = $row['label'];
            }
        }

        return array_values(array_unique($labels));
    }

    /**
     * Flat "Label: value" pairs, for the copy-to-clipboard payload.
     *
     * @return list<array{label: string, value: string}>
     */
    public static function flat(MktFarmSurvey $survey, ?string $employeeName = null): array
    {
        $rows = self::header($survey);

        foreach (self::sections($survey, $employeeName) as $section) {
            foreach ($section['rows'] as $row) {
                $rows[] = ['label' => $row['label'], 'value' => $row['value']];
            }
        }

        return $rows;
    }

    /**
     * @param  list<array{0: string, 1: string, 2?: bool}>  $rows
     * @return array{title: string, rows: list<array{label: string, value: string, long: bool}>}
     */
    private static function section(string $title, array $rows): array
    {
        return [
            'title' => $title,
            'rows' => array_map(static fn (array $row): array => [
                'label' => $row[0],
                'value' => $row[1],
                'long' => (bool) ($row[2] ?? false),
            ], $rows),
        ];
    }

    private static function text(mixed $value): string
    {
        if ($value === null) {
            return '—';
        }

        $text = trim((string) $value);

        return $text === '' ? '—' : $text;
    }

    private static function date(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        try {
            return $value instanceof \DateTimeInterface
                ? $value->format('d-m-Y')
                : Carbon::parse((string) $value)->format('d-m-Y');
        } catch (\Throwable) {
            return self::text($value);
        }
    }

    private static function dateTime(mixed $date, mixed $time): string
    {
        $formatted = self::date($date);

        if ($formatted === '—') {
            return $formatted;
        }

        $suffix = trim((string) ($time ?? ''));

        return $suffix === '' ? $formatted : $formatted.' '.$suffix;
    }

    private static function contact(mixed $phone, mixed $alt): string
    {
        $first = trim((string) ($phone ?? ''));
        $second = trim((string) ($alt ?? ''));

        if ($first === '' && $second === '') {
            return '—';
        }

        return $first !== '' && $second !== '' ? $first.' / '.$second : ($first !== '' ? $first : $second);
    }

    private static function productionAndFcr(MktFarmSurvey $survey): string
    {
        $production = $survey->production_percent !== null ? (string) $survey->production_percent : '—';

        if ($survey->fcr === null) {
            return $production;
        }

        return $production.' / '.$survey->fcr;
    }
}
