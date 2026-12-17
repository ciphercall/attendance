<?php

namespace App\Livewire\Reports;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\Marketing\MktFollowup;
use App\Models\Marketing\MktFarmSurvey;
use App\Models\Marketing\MktParty;
use App\Models\Marketing\MktVisit;
use App\Models\Marketing\MktVisitProduct;
use App\Services\Erp\ErpLocalMasterDataReader;
use App\Services\Reports\GoogleMapsKey;
use App\Services\Reports\MarketingReportSupport;
use Illuminate\Support\Facades\Route;
use Livewire\Component;

/**
 * Read-only detail for one dealer visit: the dealer it belongs to, check-in and
 * check-out geography, findings and outcome, order and collection figures,
 * photos, follow-ups and the farm surveys captured during the visit.
 */
class MarketingDealerVisitDetailPage extends Component
{
    use InteractsWithAccessControl;

    private const LIST_LIMIT = 50;

    private const PHOTO_LIMIT = 24;

    public int $visitId = 0;

    public string $pageTitle = 'Dealer visit';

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

    /** @var list<array<string, mixed>> */
    public array $surveys = [];

    /** @var list<array{lat: float, lng: float, label: string, captured_at: string, accuracy_m: float|null}> */
    public array $mapPoints = [];

    public function mount(MktVisit $visit): void
    {
        $this->authorizePermission('reports.dealers.view');

        $this->visitId = (int) $visit->id;

        $this->loadVisit($visit);
    }

    public function render()
    {
        $this->authorizePermission('reports.dealers.view');

        return view('livewire.reports.marketing-dealer-visit-detail-page', [
            'googleMapsKey' => app(GoogleMapsKey::class)->get(),
        ])->layout('layouts.app', ['title' => $this->pageTitle]);
    }

    private function loadVisit(MktVisit $visit): void
    {
        $visit->loadMissing([
            'party:id,name,party_type,phone,contact_person,address,lat,lng,market_id',
            'market:id,name',
            'attachments',
        ]);

        $this->pageTitle = filled($visit->visit_no) ? (string) $visit->visit_no : 'Dealer visit';

        $profiles = app(ErpLocalMasterDataReader::class)->profilesByPins([(int) $visit->employee_id]);
        $employeeName = (int) $visit->employee_id > 0
            ? (string) ($profiles[(int) $visit->employee_id]['name'] ?? 'Employee #'.$visit->employee_id)
            : '—';

        $party = $visit->party;
        $partyPoint = $party !== null
            ? MarketingReportSupport::usableCoord($party->lat, $party->lng)
            : null;
        $checkIn = MarketingReportSupport::usableCoord($visit->check_in_lat, $visit->check_in_lng);
        $checkOut = MarketingReportSupport::usableCoord($visit->check_out_lat, $visit->check_out_lng);

        $products = MktVisitProduct::query()
            ->where('visit_id', $visit->id)
            ->orderBy('id')
            ->limit(self::LIST_LIMIT)
            ->get();

        $followups = MktFollowup::query()
            ->where('visit_id', $visit->id)
            ->orderByDesc('due_date')
            ->orderByDesc('id')
            ->limit(self::LIST_LIMIT)
            ->get();

        $surveys = MktFarmSurvey::query()
            ->where('visit_id', $visit->id)
            ->with(['party:id,name', 'attachments'])
            ->orderByDesc('survey_date')
            ->orderByDesc('id')
            ->limit(self::LIST_LIMIT)
            ->get();

        $visitDate = $visit->visit_date?->toDateString() ?? '';
        $status = $this->label($visit->status);
        $visitType = $this->visitTypeLabel($visit->visit_type);

        $this->summary = [
            'visit_no' => $this->label($visit->visit_no),
            'date' => $visitDate !== '' ? $visitDate : '—',
            'type' => $visitType,
            'status' => $status,
            'status_variant' => $this->statusVariant($visit->status),
            'description' => collect([
                $this->label($visit->visit_no) !== '—' ? $this->label($visit->visit_no) : null,
                $visitType,
                $this->label($party?->name) !== '—' ? $this->label($party?->name) : null,
                $status !== '—' ? $status : null,
            ])->filter()->implode(' · '),
            'geo_verified' => (bool) $visit->geo_verified,
            'purpose' => trim((string) ($visit->purpose ?? '')),
            'objective' => trim((string) ($visit->objective ?? '')),
            'findings' => trim((string) ($visit->findings ?? '')),
            'feed_findings' => trim((string) ($visit->feed_findings ?? '')),
            'chicks_findings' => trim((string) ($visit->chicks_findings ?? '')),
            'result' => trim((string) ($visit->result ?? '')),
            'outcome' => trim((string) ($visit->outcome ?? '')),
            'next_plan' => trim((string) ($visit->next_plan ?? '')),
            'next_visit_date' => $visit->next_visit_date?->toDateString() ?? '',
            'order_amount' => $this->amount($visit->order_amount),
            'collection_amount' => $this->amount($visit->collection_amount),
            'employee' => $employeeName,
            'employee_designation' => (string) ($profiles[(int) $visit->employee_id]['designation'] ?? ''),
            'party_name' => $this->label($party?->name),
            'party_type' => $this->partyTypeLabel($party?->party_type),
            'market_name' => $this->label($visit->market?->name),
            'zone' => $this->label($visit->zone_name),
            'notes' => trim((string) ($visit->notes ?? '')),
            'created_at' => $visit->created_at?->format('M j, Y H:i') ?? '—',
            'updated_at' => $visit->updated_at?->format('M j, Y H:i') ?? '—',
            'print_url' => Route::has('reports.dealers.visits.print')
                ? route('reports.dealers.visits.print', $visit)
                : null,
            'party_url' => $this->partyUrl($party),
            'market_url' => $visit->market !== null && Route::has('reports.markets.show')
                ? route('reports.markets.show', $visit->market)
                : null,
        ];

        $partyPhone = trim((string) ($party->phone ?? ''));

        $this->contacts = array_values(array_filter([
            $this->contact(
                'Dealer phone',
                $partyPhone,
                $partyPhone !== '' ? 'tel:'.preg_replace('/[^0-9+]/', '', $partyPhone) : null,
                $partyPhone !== '' ? $partyPhone : null,
            ),
            $this->contact('Contact person', $party?->contact_person),
            $this->contact('Visited by', $employeeName === '—' ? null : $employeeName),
            $this->contact('Designation', $profiles[(int) $visit->employee_id]['designation'] ?? null),
        ]));

        $this->geography = [
            'address' => trim((string) ($party?->address ?? '')),
            'lat' => $checkIn['lat'] ?? $partyPoint['lat'] ?? null,
            'lng' => $checkIn['lng'] ?? $partyPoint['lng'] ?? null,
            'coords' => MarketingReportSupport::formatCoord(
                $checkIn['lat'] ?? $partyPoint['lat'] ?? null,
                $checkIn['lng'] ?? $partyPoint['lng'] ?? null,
            ),
            'has_geo' => $checkIn !== null || $checkOut !== null || $partyPoint !== null,
            'google_maps_url' => $this->googleMapsUrl($checkIn ?? $partyPoint),
            'rows' => $this->rows([
                'Dealer' => $party?->name,
                'Market' => $visit->market?->name,
                'Zone' => $visit->zone_name,
                'Check-in' => $visit->check_in_at?->format('M j, Y H:i'),
                'Check-out' => $visit->check_out_at?->format('M j, Y H:i'),
                'Check-in GPS' => MarketingReportSupport::formatCoord($checkIn['lat'] ?? null, $checkIn['lng'] ?? null),
                'Check-out GPS' => MarketingReportSupport::formatCoord($checkOut['lat'] ?? null, $checkOut['lng'] ?? null),
            ]),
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

        foreach ($surveys as $survey) {
            $surveyDate = $survey->survey_date?->toDateString() ?? '';

            $timeline[] = [
                'key' => 'survey-'.$survey->id,
                'kind' => 'survey',
                'kind_label' => 'Farm survey',
                'icon' => 'wheat',
                'date' => $surveyDate !== '' ? $surveyDate : '—',
                'time' => '',
                'title' => $this->label($survey->party?->name),
                'subtitle' => collect([
                    filled($survey->survey_type) ? $this->visitTypeLabel($survey->survey_type) : null,
                    filled($survey->farm_type) ? $survey->farm_type : null,
                ])->filter()->implode(' · '),
                'status' => $this->label($survey->status),
                'status_variant' => $this->statusVariant($survey->status),
                'meta' => array_values(array_filter([
                    is_numeric($survey->quantity) ? 'Qty '.$this->amount($survey->quantity) : null,
                    is_numeric($survey->production_percent) ? 'Production '.number_format((float) $survey->production_percent, 1).'%' : null,
                ])),
                'url' => Route::has('reports.farms.visits.show')
                    ? route('reports.farms.visits.show', $survey)
                    : null,
                'sort_at' => ($surveyDate !== '' ? $surveyDate : '0000-00-00').' 00:00:00',
            ];
        }

        $this->timeline = $timeline;

        $photos = MarketingReportSupport::photos($visit->attachments);

        foreach ($surveys as $survey) {
            foreach (MarketingReportSupport::photos($survey->attachments) as $photo) {
                $photos[] = $photo;
            }
        }

        $this->photos = array_slice($photos, 0, self::PHOTO_LIMIT);

        $this->related = $products
            ->map(fn (MktVisitProduct $product): array => [
                'id' => (int) $product->id,
                'name' => $this->label($product->product_name),
                'brand' => $this->label($product->brand_name),
                'observation' => $product->observation_type !== null
                    ? $this->visitTypeLabel($product->observation_type)
                    : '—',
                'unit' => $this->label($product->unit),
                'quantity' => is_numeric($product->quantity) ? $this->amount($product->quantity) : '—',
                'order_qty' => is_numeric($product->order_qty) ? $this->amount($product->order_qty) : '—',
                'price' => is_numeric($product->price) ? $this->amount($product->price) : '—',
                'amount' => is_numeric($product->amount) ? $this->amount($product->amount) : '—',
                'competitor' => $this->label($product->competitor_company),
                'notes' => trim((string) ($product->notes ?? '')),
            ])
            ->values()
            ->all();

        $this->surveys = $surveys
            ->map(fn (MktFarmSurvey $survey): array => [
                'id' => (int) $survey->id,
                'farm' => $this->label($survey->party?->name),
                'date' => $survey->survey_date?->toDateString() ?? '—',
                'type' => $survey->survey_type !== null ? $this->visitTypeLabel($survey->survey_type) : '—',
                'farm_type' => $this->label($survey->farm_type),
                'quantity' => is_numeric($survey->quantity) ? $this->amount($survey->quantity) : '—',
                'status' => $this->label($survey->status),
                'status_variant' => $this->statusVariant($survey->status),
                'url' => Route::has('reports.farms.visits.show')
                    ? route('reports.farms.visits.show', $survey)
                    : null,
            ])
            ->values()
            ->all();

        $duration = '—';
        if ($visit->check_in_at !== null && $visit->check_out_at !== null) {
            $minutes = (int) round(max(0, $visit->check_in_at->diffInMinutes($visit->check_out_at)));
            $duration = intdiv($minutes, 60).'h '.($minutes % 60).'m';
        }

        $this->kpis = [
            [
                'label' => 'Time on site',
                'value' => $duration,
                'meta' => $visit->check_in_at?->format('M j, H:i') ?? 'No check-in',
                'icon' => 'clock',
                'accent' => 'brand',
            ],
            [
                'label' => 'Order value',
                'value' => $this->amount($visit->order_amount),
                'meta' => $products->count().' product lines',
                'icon' => 'receipt',
                'accent' => 'emerald',
            ],
            [
                'label' => 'Collection',
                'value' => $this->amount($visit->collection_amount),
                'meta' => 'cash and recovery',
                'icon' => 'credit-card',
                'accent' => 'cyan',
            ],
            [
                'label' => 'Photos',
                'value' => count($this->photos),
                'meta' => $followups->count().' follow-up'.($followups->count() === 1 ? '' : 's'),
                'icon' => 'camera',
                'accent' => 'violet',
            ],
        ];

        $mapPoints = [];

        $checkInPoint = MarketingReportSupport::mapPoint(
            $checkIn,
            'Check-in',
            $visit->check_in_at?->toDateTimeString() ?? $visitDate,
        );

        if ($checkInPoint !== null) {
            $mapPoints[] = $checkInPoint;
        }

        $checkOutPoint = MarketingReportSupport::mapPoint(
            $checkOut,
            'Check-out',
            $visit->check_out_at?->toDateTimeString() ?? $visitDate,
        );

        if ($checkOutPoint !== null) {
            $mapPoints[] = $checkOutPoint;
        }

        $partyMapPoint = MarketingReportSupport::mapPoint(
            $partyPoint,
            'Location of '.$this->label($party?->name),
            $visitDate,
        );

        if ($partyMapPoint !== null) {
            $mapPoints[] = $partyMapPoint;
        }

        $this->mapPoints = $mapPoints;
    }

    private function partyUrl(?MktParty $party): ?string
    {
        if ($party === null) {
            return null;
        }

        $type = strtolower(trim((string) ($party->party_type ?? '')));

        if (in_array($type, ['dealer', 'outlet'], true) && Route::has('reports.dealers.show')) {
            return route('reports.dealers.show', $party);
        }

        if (in_array($type, ['farm', 'farmer'], true) && Route::has('reports.farms.show')) {
            return route('reports.farms.show', $party);
        }

        return null;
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

    private function partyTypeLabel(mixed $type): string
    {
        $value = strtolower(trim((string) ($type ?? '')));

        if ($value === '') {
            return '—';
        }

        return ucfirst(str_replace('_', ' ', $value));
    }

    private function visitTypeLabel(mixed $type): string
    {
        $value = strtolower(trim((string) ($type ?? '')));

        if ($value === '') {
            return 'Visit';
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
