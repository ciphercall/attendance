<?php

namespace App\Livewire\Reports;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\Marketing\MktFarmSurvey;
use App\Models\Marketing\MktFollowup;
use App\Models\Marketing\MktSurveyValue;
use App\Models\Marketing\MktVisit;
use App\Services\Erp\ErpLocalMasterDataReader;
use App\Services\Reports\GoogleMapsKey;
use App\Services\Reports\MarketingReportSupport;
use Illuminate\Support\Facades\Route;
use Livewire\Component;

/**
 * Read-only detail for one farm survey ("farm visit"): the farm and dealer it
 * belongs to, the flock figures captured during the survey, the visit's
 * check-in/check-out geography, photos, follow-ups and every extra survey
 * metric stored in mkt_survey_values.
 */
class MarketingFarmVisitDetailPage extends Component
{
    use InteractsWithAccessControl;

    private const LIST_LIMIT = 50;

    private const PHOTO_LIMIT = 24;

    public int $surveyId = 0;

    public string $pageTitle = 'Farm survey';

    /** @var array<string, mixed> */
    public array $summary = [];

    /** @var list<array{label: string, value: string, href: string|null, copy: string|null}> */
    public array $contacts = [];

    /** @var array<string, mixed> */
    public array $geography = [];

    /** @var list<array<string, mixed>> */
    public array $kpis = [];

    /** @var list<array<string, mixed>> */
    public array $timeline = [];

    /** @var list<array{url: string, caption: string|null}> */
    public array $photos = [];

    /** @var list<array<string, mixed>> */
    public array $related = [];

    /** @var list<array{lat: float, lng: float, label: string, captured_at: string, accuracy_m: float|null}> */
    public array $mapPoints = [];

    public function mount(MktFarmSurvey $survey): void
    {
        $this->authorizePermission('reports.farms.view');

        $this->surveyId = (int) $survey->id;

        $this->loadSurvey($survey);
    }

    public function render()
    {
        $this->authorizePermission('reports.farms.view');

        return view('livewire.reports.marketing-farm-visit-detail-page', [
            'googleMapsKey' => app(GoogleMapsKey::class)->get(),
        ])->layout('layouts.app', ['title' => $this->pageTitle]);
    }

    private function loadSurvey(MktFarmSurvey $survey): void
    {
        $survey->loadMissing([
            'party:id,name,party_type,phone,contact_person,address,lat,lng,market_id,farm_type,visit_type',
            'party.market:id,name',
            'dealerParty:id,name,phone',
            'visit:id,visit_no,visit_date,check_in_at,check_out_at,check_in_lat,check_in_lng,check_out_lat,check_out_lng,geo_verified,status,outcome',
            'attachments',
            'values',
        ]);

        $this->pageTitle = 'Survey '.($survey->survey_date?->toDateString() ?? '#'.$survey->id);

        $farm = $survey->party;
        $dealer = $survey->dealerParty;
        $visit = $survey->visit;

        $visitDate = $survey->survey_date?->toDateString() ?? '';
        $surveyType = $survey->survey_type !== null ? $this->visitTypeLabel($survey->survey_type) : 'Survey';
        $status = $this->label($survey->status);
        $farmName = $this->label($farm?->name);

        $profiles = app(ErpLocalMasterDataReader::class)->profilesByPins([(int) $survey->employee_id]);
        $employeeName = (int) $survey->employee_id > 0
            ? (string) ($profiles[(int) $survey->employee_id]['name'] ?? 'Employee #'.$survey->employee_id)
            : '—';

        $farmPoint = $farm !== null
            ? MarketingReportSupport::usableCoord($farm->lat, $farm->lng)
            : null;
        $checkIn = $visit !== null
            ? MarketingReportSupport::usableCoord($visit->check_in_lat, $visit->check_in_lng)
            : null;
        $checkOut = $visit !== null
            ? MarketingReportSupport::usableCoord($visit->check_out_lat, $visit->check_out_lng)
            : null;

        $followups = $visit instanceof MktVisit
            ? MktFollowup::query()
                ->where('visit_id', $visit->id)
                ->orderByDesc('due_date')
                ->orderByDesc('id')
                ->limit(self::LIST_LIMIT)
                ->get()
            : collect();

        $this->summary = [
            'date' => $visitDate !== '' ? $visitDate : '—',
            'type' => $surveyType,
            'status' => $status,
            'status_variant' => $this->statusVariant($survey->status),
            'description' => collect([
                $surveyType,
                $farmName !== '—' ? $farmName : null,
                $visitDate !== '' ? $visitDate : null,
                $status !== '—' ? $status : null,
            ])->filter()->implode(' · '),
            'farm_name' => $farmName,
            'farm_type' => $this->label($survey->farm_type),
            'visit_type' => \App\Support\Marketing\FarmType::label($farm?->visit_type),
            'farm_market' => $this->label($farm?->market?->name),
            'dealer_name' => $this->label($dealer?->name),
            'employee' => $employeeName,
            'employee_designation' => (string) ($profiles[(int) $survey->employee_id]['designation'] ?? ''),
            'breed' => $this->label($survey->breed),
            'hatch_date' => $survey->hatch_date?->toDateString() ?? '',
            'receiving_date' => $survey->receiving_date?->toDateString() ?? '',
            'receiving_time' => $this->label($survey->receiving_time),
            'age_days' => is_numeric($survey->age_days) ? (string) (int) $survey->age_days : '—',
            'farming_years' => is_numeric($survey->farming_years) ? number_format((float) $survey->farming_years, 1).' yrs' : '—',
            'quantity' => is_numeric($survey->quantity) ? $this->amount($survey->quantity) : '—',
            'capacity' => is_numeric($survey->bird_capacity) ? $this->amount($survey->bird_capacity) : '—',
            'current_birds' => is_numeric($survey->current_birds) ? $this->amount($survey->current_birds) : '—',
            'rest_of_birds' => is_numeric($survey->rest_of_birds) ? $this->amount($survey->rest_of_birds) : '—',
            'mortality' => is_numeric($survey->mortality_percent)
                ? number_format((float) $survey->mortality_percent, 2).'%'
                : '—',
            'total_mortality' => is_numeric($survey->total_mortality) ? $this->amount($survey->total_mortality) : '—',
            'production_percent' => is_numeric($survey->production_percent)
                ? number_format((float) $survey->production_percent, 2).'%'
                : '—',
            'fcr' => is_numeric($survey->fcr) ? number_format((float) $survey->fcr, 3) : '—',
            'uniformity' => is_numeric($survey->uniformity_percent)
                ? number_format((float) $survey->uniformity_percent, 2).'%'
                : '—',
            'avg_body_weight' => is_numeric($survey->avg_body_weight_kg) ? $this->amount($survey->avg_body_weight_kg).' kg' : '—',
            'total_feed_intake' => is_numeric($survey->total_feed_intake_kg) ? $this->amount($survey->total_feed_intake_kg).' kg' : '—',
            'avg_feed_intake' => is_numeric($survey->avg_feed_intake_kg) ? $this->amount($survey->avg_feed_intake_kg).' kg' : '—',
            'feed_brand' => $this->label($survey->feed_brand),
            'doc_company' => $this->label($survey->doc_company),
            'feed_company' => $this->label($survey->feed_company),
            'housing' => $this->label($survey->housing_type),
            'shed_design' => $this->label($survey->shed_design),
            'curtain_type' => $this->label($survey->curtain_type),
            'floor_type' => $this->label($survey->floor_type),
            'temperature' => is_numeric($survey->avg_temperature)
                ? number_format((float) $survey->avg_temperature, 1).' °C'
                : '—',
            'disease_present' => (bool) $survey->disease_present,
            'disease_details' => trim((string) ($survey->disease_details ?? '')),
            'problems' => trim((string) ($survey->problems ?? '')),
            'recommendation' => trim((string) ($survey->recommendation ?? '')),
            'notes' => trim((string) ($survey->notes ?? '')),
            'comments' => trim((string) ($survey->comments ?? '')),
            'territory' => $this->label($survey->territory),
            'zone' => $this->label($survey->zone),
            'visit_no' => $visit?->visit_no !== null ? $this->label($visit->visit_no) : '—',
            'visit_status' => $visit !== null ? $this->label($visit->status) : '—',
            'visit_variant' => $this->statusVariant($visit?->status),
            'visit_outcome' => trim((string) ($visit->outcome ?? '')),
            'visit_geo_verified' => (bool) ($visit?->geo_verified ?? false),
            'visit_check_in' => $visit?->check_in_at?->format('M j, Y H:i'),
            'visit_check_out' => $visit?->check_out_at?->format('M j, Y H:i'),
            'created_at' => $survey->created_at?->format('M j, Y H:i') ?? '—',
            'updated_at' => $survey->updated_at?->format('M j, Y H:i') ?? '—',
            'print_url' => Route::has('reports.farms.visits.print')
                ? route('reports.farms.visits.print', $survey)
                : null,
            'farm_url' => $farm !== null && Route::has('reports.farms.show')
                ? route('reports.farms.show', $farm)
                : null,
            'dealer_url' => $dealer !== null && Route::has('reports.dealers.show')
                ? route('reports.dealers.show', $dealer)
                : null,
            'ratings' => $this->rows([
                'Biosecurity' => $survey->biosecurity_rating,
                'Management' => $survey->management_rating,
                'Technical support' => $survey->technical_support_rating,
                'Economic solvency' => $survey->economic_solvency_rating,
            ]),
            'context' => $this->rows([
                'Breed' => $survey->breed,
                'Farm type' => \App\Support\Marketing\FarmType::label($farm?->visit_type),
                'Farm category' => $survey->farm_type ?: $farm?->farm_type,
                'Age' => is_numeric($survey->age_days) ? (string) (int) $survey->age_days.' days' : null,
                'Farming' => is_numeric($survey->farming_years) ? number_format((float) $survey->farming_years, 1).' yrs' : null,
                'Housing' => $survey->housing_type,
                'Shed design' => $survey->shed_design,
                'Curtain' => $survey->curtain_type,
                'Floor' => $survey->floor_type,
                'Feed brand' => $survey->feed_brand,
                'DOC company' => $survey->doc_company,
                'Feed company' => $survey->feed_company,
                'Temperature' => is_numeric($survey->avg_temperature) ? number_format((float) $survey->avg_temperature, 1).' °C' : null,
                'Territory' => $survey->territory,
                'Zone' => $survey->zone,
            ]),
        ];

        $farmPhone = trim((string) ($farm->phone ?? ''));
        $dealerPhone = trim((string) ($dealer->phone ?? ''));

        $this->contacts = array_values(array_filter([
            $this->contact(
                'Farm phone',
                $farmPhone,
                $farmPhone !== '' ? 'tel:'.preg_replace('/[^0-9+]/', '', $farmPhone) : null,
                $farmPhone !== '' ? $farmPhone : null,
            ),
            $this->contact('Farm contact', $farm?->contact_person),
            $this->contact(
                'Dealer phone',
                $dealerPhone,
                $dealerPhone !== '' ? 'tel:'.preg_replace('/[^0-9+]/', '', $dealerPhone) : null,
                $dealerPhone !== '' ? $dealerPhone : null,
            ),
            $this->contact('Surveyed by', $employeeName === '—' ? null : $employeeName),
            $this->contact('Designation', $profiles[(int) $survey->employee_id]['designation'] ?? null),
        ]));

        $this->geography = [
            'address' => trim((string) ($farm?->address ?? '')),
            'lat' => $checkIn['lat'] ?? $farmPoint['lat'] ?? null,
            'lng' => $checkIn['lng'] ?? $farmPoint['lng'] ?? null,
            'coords' => MarketingReportSupport::formatCoord(
                $checkIn['lat'] ?? $farmPoint['lat'] ?? null,
                $checkIn['lng'] ?? $farmPoint['lng'] ?? null,
            ),
            'has_geo' => $checkIn !== null || $checkOut !== null || $farmPoint !== null,
            'google_maps_url' => $this->googleMapsUrl($checkIn ?? $farmPoint),
            'rows' => $this->rows([
                'Farm' => $farm?->name,
                'Market' => $farm?->market?->name,
                'Dealer' => $dealer?->name,
                'Visit no' => $visit?->visit_no,
                'Check-in' => $visit?->check_in_at?->format('M j, Y H:i'),
                'Check-out' => $visit?->check_out_at?->format('M j, Y H:i'),
                'Check-in GPS' => MarketingReportSupport::formatCoord($checkIn['lat'] ?? null, $checkIn['lng'] ?? null),
                'Check-out GPS' => MarketingReportSupport::formatCoord($checkOut['lat'] ?? null, $checkOut['lng'] ?? null),
            ]),
        ];

        $this->kpis = [
            [
                'label' => 'Birds now',
                'value' => $this->summary['current_birds'],
                'meta' => 'capacity '.$this->summary['capacity'],
                'icon' => 'layers',
                'accent' => 'brand',
            ],
            [
                'label' => 'Mortality',
                'value' => $this->summary['mortality'],
                'meta' => 'total '.$this->summary['total_mortality'],
                'icon' => 'trending-down',
                'accent' => 'rose',
            ],
            [
                'label' => 'Production',
                'value' => $this->summary['production_percent'],
                'meta' => 'uniformity '.$this->summary['uniformity'],
                'icon' => 'trending-up',
                'accent' => 'emerald',
            ],
            [
                'label' => 'FCR',
                'value' => $this->summary['fcr'],
                'meta' => 'avg weight '.$this->summary['avg_body_weight'],
                'icon' => 'activity',
                'accent' => 'violet',
            ],
        ];

        $timeline = [];

        foreach ($followups as $followup) {
            $due = $followup->due_date?->toDateString() ?? '';

            $timeline[] = [
                'key' => 'followup-'.$followup->id,
                'kind' => 'followup',
                'kind_label' => 'Follow-up',
                'icon' => 'clipboard',
                'date' => $due !== '' ? $due : '—',
                'time' => '',
                'title' => $this->label($followup->title ?: $followup->action_type),
                'subtitle' => collect([
                    filled($followup->priority) ? 'Priority '.$followup->priority : null,
                    filled($followup->status) ? 'Status '.$followup->status : null,
                ])->filter()->implode(' · '),
                'status' => $this->label($followup->status),
                'status_variant' => $this->statusVariant($followup->status),
                'meta' => array_values(array_filter([
                    filled($followup->action_type) ? 'Action: '.$followup->action_type : null,
                    $followup->completed_at !== null ? 'Completed '.$followup->completed_at->format('M j, Y') : null,
                ])),
                'url' => null,
                'sort_at' => ($due !== '' ? $due : '0000-00-00').' 00:00:00',
            ];
        }

        $this->timeline = $timeline;

        $photos = MarketingReportSupport::photos($survey->attachments);

        if ($visit !== null) {
            foreach (MarketingReportSupport::photos($visit->attachments) as $photo) {
                if ($photo['caption'] === null) {
                    $photo['caption'] = 'Visit '.$this->label($visit->visit_no);
                }

                $photos[] = $photo;
            }
        }

        $this->photos = array_slice($photos, 0, self::PHOTO_LIMIT);

        $this->related = $survey->values
            ->sortBy(fn (MktSurveyValue $value) => (string) ($value->metric_label ?? $value->metric_key ?? $value->metric_code ?? ''))
            ->map(function (MktSurveyValue $value): array {
                $label = $value->metric_label ?? $value->metric_key ?? $value->metric_code;
                $text = trim((string) ($value->value_text ?? ''));

                if ($text === '' && is_numeric($value->value_number)) {
                    $text = $this->amount($value->value_number);
                }

                if ($text === '' && $value->boolean_value !== null) {
                    $text = $value->boolean_value ? 'Yes' : 'No';
                }

                if ($text === '' && $value->date_value !== null) {
                    $text = $value->date_value->toDateString();
                }

                return [
                    'id' => (int) $value->id,
                    'label' => $this->label($label),
                    'value' => $text !== '' ? $text : '—',
                    'unit' => $this->label($value->unit),
                    'remarks' => trim((string) ($value->remarks ?? '')),
                ];
            })
            ->values()
            ->all();

        $mapPoints = [];

        $checkInPoint = MarketingReportSupport::mapPoint(
            $checkIn,
            'Survey check-in',
            $visit?->check_in_at?->toDateTimeString() ?? $visitDate,
        );

        if ($checkInPoint !== null) {
            $mapPoints[] = $checkInPoint;
        }

        $checkOutPoint = MarketingReportSupport::mapPoint(
            $checkOut,
            'Survey check-out',
            $visit?->check_out_at?->toDateTimeString() ?? $visitDate,
        );

        if ($checkOutPoint !== null) {
            $mapPoints[] = $checkOutPoint;
        }

        $farmMapPoint = MarketingReportSupport::mapPoint($farmPoint, 'Farm: '.$farmName, $visitDate);

        if ($farmMapPoint !== null) {
            $mapPoints[] = $farmMapPoint;
        }

        $this->mapPoints = $mapPoints;
    }

    /**
     * @return list<array{label: string, value: string}>
     */
    private function rows(array $values): array
    {
        $rows = [];

        foreach ($values as $label => $value) {
            $text = $this->label($value);

            if ($text === '—') {
                continue;
            }

            $rows[] = ['label' => (string) $label, 'value' => $text];
        }

        return $rows;
    }

    private function contact(string $label, mixed $value, ?string $href = null, ?string $copy = null): ?array
    {
        $text = trim((string) ($value ?? ''));

        if ($text === '' || $text === '—') {
            return null;
        }

        return [
            'label' => $label,
            'value' => $text,
            'href' => $href,
            'copy' => $copy,
        ];
    }

    private function visitTypeLabel(mixed $type): string
    {
        $value = strtolower(trim((string) ($type ?? '')));

        if ($value === '') {
            return 'Survey';
        }

        return ucfirst(str_replace('_', ' ', $value));
    }

    private function amount(mixed $value): string
    {
        if (! is_numeric($value)) {
            return '—';
        }

        return number_format((float) $value, 2);
    }

    private function statusVariant(mixed $status): string
    {
        return match (strtolower(trim((string) ($status ?? '')))) {
            'active', 'completed', 'complete', 'done', 'closed', 'approved', 'verified', 'converted' => 'success',
            'pending', 'open', 'new', 'draft', 'in_progress', 'planned', 'scheduled' => 'warning',
            'inactive', 'cancelled', 'canceled', 'rejected', 'failed', 'lost', 'overdue', 'expired' => 'danger',
            'lead', 'prospect' => 'info',
            '' => 'neutral',
            default => 'brand',
        };
    }

    /**
     * @param  array{lat: float, lng: float}|null  $point
     */
    private function googleMapsUrl(?array $point): ?string
    {
        if ($point === null) {
            return null;
        }

        return 'https://www.google.com/maps/search/?api=1&query='.$point['lat'].','.$point['lng'];
    }

    private function label(mixed $value): string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? '—' : $text;
    }
}
