<?php

namespace App\Livewire\Reports;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\Marketing\MktFarmSurvey;
use App\Models\Marketing\MktFollowup;
use App\Models\Marketing\MktParty;
use App\Models\Marketing\MktPartyProduct;
use App\Models\Marketing\MktVisit;
use App\Services\Erp\ErpLocalMasterDataReader;
use App\Services\Reports\GoogleMapsKey;
use App\Services\Reports\MarketingReportSupport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Livewire\Component;

/**
 * Read-only farm profile: contact card, geography, KPI strip, latest survey
 * figures, photo gallery, survey/visit/follow-up timeline, the farm surveys on
 * record and the product lines the farm is interested in.
 *
 * Only farm and farmer parties are reachable; every other party type aborts
 * with a 404 so the farms report cannot be used to peek at dealers.
 */
class MarketingFarmDetailPage extends Component
{
    use InteractsWithAccessControl;

    private const FARM_TYPES = ['farm', 'farmer'];

    private const LIST_LIMIT = 50;

    private const PHOTO_LIMIT = 24;

    public int $partyId = 0;

    public string $pageTitle = 'Farm';

    /** @var array<string, mixed> */
    public array $summary = [];

    /** @var list<array{label: string, value: string, href: string|null, copy: string|null}> */
    public array $contacts = [];

    /** @var array<string, mixed> */
    public array $geography = [];

    /** @var list<array<string, mixed>> */
    public array $kpis = [];

    /** @var array<string, mixed> */
    public array $latestSurvey = [];

    /** @var list<array<string, mixed>> */
    public array $timeline = [];

    /** @var list<array{url: string, caption: string|null}> */
    public array $photos = [];

    /** @var list<array<string, mixed>> */
    public array $related = [];

    /** @var list<array<string, mixed>> */
    public array $products = [];

    /** @var list<array{lat: float, lng: float, label: string, captured_at: string, accuracy_m: float|null}> */
    public array $mapPoints = [];

    public function mount(MktParty $party): void
    {
        $this->authorizePermission('reports.farms.view');

        abort_unless(in_array($this->partyType($party), self::FARM_TYPES, true), 404);

        $this->partyId = (int) $party->id;

        $this->loadParty($party);
    }

    public function render()
    {
        $this->authorizePermission('reports.farms.view');

        return view('livewire.reports.marketing-farm-detail-page', [
            'googleMapsKey' => app(GoogleMapsKey::class)->get(),
        ])->layout('layouts.app', ['title' => $this->pageTitle]);
    }

    private function loadParty(MktParty $party): void
    {
        $party->loadMissing(['attachments', 'market:id,name', 'parentParty:id,name,party_type']);
        $party->loadCount('visits');

        $profileReader = app(ErpLocalMasterDataReader::class);

        $this->pageTitle = $this->label($party->name) === '—' ? 'Farm' : (string) $party->name;

        $ownerPin = (int) ($party->owner_employee_id ?? 0);
        if ($ownerPin <= 0) {
            $ownerPin = (int) ($party->created_by_employee_id ?? 0);
        }

        $point = MarketingReportSupport::usableCoord($party->lat, $party->lng);

        $surveys = MktFarmSurvey::query()
            ->where('party_id', $party->id)
            ->with([
                'dealerParty:id,name',
                'visit:id,check_in_lat,check_in_lng',
                'attachments',
            ])
            ->orderByDesc('survey_date')
            ->orderByDesc('id')
            ->limit(self::LIST_LIMIT)
            ->get();

        $surveyTotal = MktFarmSurvey::query()->where('party_id', $party->id)->count();

        $visits = MktVisit::query()
            ->where('party_id', $party->id)
            ->with('attachments')
            ->orderByDesc('visit_date')
            ->orderByDesc('id')
            ->limit(self::LIST_LIMIT)
            ->get();

        $visitTotal = (int) ($party->visits_count ?? $visits->count());
        $visitsLast30 = MktVisit::query()
            ->where('party_id', $party->id)
            ->whereDate('visit_date', '>=', Carbon::now()->subDays(30)->toDateString())
            ->count();

        $followups = MktFollowup::query()
            ->where('party_id', $party->id)
            ->orderByDesc('due_date')
            ->orderByDesc('id')
            ->limit(self::LIST_LIMIT)
            ->get();

        $openFollowups = MktFollowup::query()
            ->where('party_id', $party->id)
            ->whereNotIn('status', ['completed', 'done', 'cancelled', 'closed'])
            ->count();

        $products = MktPartyProduct::query()
            ->where('party_id', $party->id)
            ->orderBy('product_name')
            ->limit(self::LIST_LIMIT)
            ->get();

        $pins = $visits->pluck('employee_id')
            ->merge($surveys->pluck('employee_id'))
            ->map(fn ($pin) => (int) $pin)
            ->push($ownerPin)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $profiles = $profileReader->profilesByPins($pins);
        $profileName = function (int $pin) use ($profiles): string {
            if ($pin <= 0) {
                return '—';
            }

            return (string) ($profiles[$pin]['name'] ?? 'Employee #'.$pin);
        };

        $status = $this->label($party->status);
        $code = $this->label($party->code);
        $ownerName = $profileName($ownerPin);
        $latestSurvey = $surveys->first();

        $this->summary = [
            'name' => $this->label($party->name),
            'code' => $code,
            'type' => $this->partyTypeLabel($party->party_type),
            'farm_type' => $this->label($party->farm_type),
            'visit_type' => \App\Support\Marketing\FarmType::label($party->visit_type),
            'status' => $status,
            'status_variant' => $this->statusVariant($party->status),
            'lead_status' => $this->label($party->lead_status),
            'lead_variant' => $this->statusVariant($party->lead_status),
            'description' => collect([
                $code !== '—' ? $code : null,
                $ownerName !== '—' ? 'Owner '.$ownerName : null,
                $status !== '—' ? $status : null,
            ])->filter()->implode(' · '),
            'owner' => $ownerName,
            'owner_designation' => (string) ($profiles[$ownerPin]['designation'] ?? ''),
            'owner_name' => $this->label($party->owner_name),
            'contact_person' => $this->label($party->contact_person),
            'market' => $this->label($party->market?->name),
            'zone' => $this->label($party->zone_name),
            'company' => $this->label($party->company_name),
            'sector' => $this->sectorLabel($party->sector_name, $party->sector_code),
            'capacity' => is_numeric($party->capacity) ? $this->amount($party->capacity) : '—',
            'capacity_limit' => is_numeric($party->capacity_limit) ? $this->amount($party->capacity_limit) : '—',
            'business_years' => is_numeric($party->business_years) ? number_format((float) $party->business_years, 1).' yrs' : '—',
            'parent' => $this->label($party->parentParty?->name),
            'dealer' => $this->label($latestSurvey?->dealerParty?->name),
            'notes' => trim((string) ($party->notes ?? '')),
            'surveys_total' => $surveyTotal,
            'visits_total' => $visitTotal,
            'visits_last_30' => $visitsLast30,
            'open_followups' => $openFollowups,
            'products_total' => $products->count(),
            'created_at' => $party->created_at?->format('M j, Y H:i') ?? '—',
            'updated_at' => $party->updated_at?->format('M j, Y H:i') ?? '—',
            'print_url' => Route::has('reports.farms.print')
                ? route('reports.farms.print', $party)
                : null,
            'market_url' => $party->market !== null && Route::has('reports.markets.show')
                ? route('reports.markets.show', $party->market)
                : null,
        ];

        $phone = trim((string) ($party->phone ?? ''));
        $altPhone = trim((string) ($party->alt_phone ?? ''));
        $email = trim((string) ($party->email ?? ''));

        $this->contacts = array_values(array_filter([
            $this->contact(
                'Phone',
                $phone,
                $phone !== '' ? 'tel:'.preg_replace('/[^0-9+]/', '', $phone) : null,
                $phone !== '' ? $phone : null,
            ),
            $this->contact(
                'Alternate phone',
                $altPhone,
                $altPhone !== '' ? 'tel:'.preg_replace('/[^0-9+]/', '', $altPhone) : null,
                $altPhone !== '' ? $altPhone : null,
            ),
            $this->contact('Email', $email, $email !== '' ? 'mailto:'.$email : null),
            $this->contact('Contact person', $party->contact_person),
            $this->contact('Owner', $party->owner_name),
            $this->contact('NID', $party->nid_no),
        ]));

        $this->geography = [
            'address' => trim((string) ($party->address ?? '')),
            'lat' => $point['lat'] ?? null,
            'lng' => $point['lng'] ?? null,
            'coords' => MarketingReportSupport::formatCoord($point['lat'] ?? null, $point['lng'] ?? null),
            'has_geo' => $point !== null,
            'google_maps_url' => $this->googleMapsUrl($point),
            'rows' => $this->rows([
                'Market' => $party->market?->name,
                'Zone' => $party->zone_name,
                'Farm type' => \App\Support\Marketing\FarmType::label($party->visit_type),
                'Farm category' => $party->farm_type,
                'Company' => $party->company_name,
                'Sector' => $this->sectorLabel($party->sector_name, $party->sector_code),
                'Dealer' => $latestSurvey?->dealerParty?->name,
            ]),
        ];

        $this->latestSurvey = $latestSurvey === null
            ? []
            : [
                'date' => $latestSurvey->survey_date?->toDateString() ?? '—',
                'type' => $latestSurvey->survey_type !== null ? $this->visitTypeLabel($latestSurvey->survey_type) : '—',
                'status' => $this->label($latestSurvey->status),
                'status_variant' => $this->statusVariant($latestSurvey->status),
                'breed' => $this->label($latestSurvey->breed),
                'quantity' => is_numeric($latestSurvey->quantity) ? $this->amount($latestSurvey->quantity) : '—',
                'age_days' => is_numeric($latestSurvey->age_days) ? (string) (int) $latestSurvey->age_days : '—',
                'mortality_percent' => is_numeric($latestSurvey->mortality_percent)
                    ? number_format((float) $latestSurvey->mortality_percent, 2).'%'
                    : '—',
                'production_percent' => is_numeric($latestSurvey->production_percent)
                    ? number_format((float) $latestSurvey->production_percent, 2).'%'
                    : '—',
                'fcr' => is_numeric($latestSurvey->fcr) ? number_format((float) $latestSurvey->fcr, 3) : '—',
                'current_birds' => is_numeric($latestSurvey->current_birds) ? $this->amount($latestSurvey->current_birds) : '—',
                'employee' => $profileName((int) $latestSurvey->employee_id),
                'disease_present' => (bool) $latestSurvey->disease_present,
                'problems' => trim((string) ($latestSurvey->problems ?? '')),
                'recommendation' => trim((string) ($latestSurvey->recommendation ?? '')),
                'url' => Route::has('reports.farms.visits.show')
                    ? route('reports.farms.visits.show', $latestSurvey)
                    : null,
            ];

        $this->kpis = [
            [
                'label' => 'Farm capacity',
                'value' => $this->summary['capacity'],
                'meta' => $this->summary['capacity_limit'] !== '—' ? 'limit '.$this->summary['capacity_limit'] : 'birds on record',
                'icon' => 'home',
                'accent' => 'brand',
            ],
            [
                'label' => 'Farm surveys',
                'value' => $surveyTotal,
                'meta' => $latestSurvey?->survey_date?->toDateString() !== null
                    ? 'latest '.$latestSurvey->survey_date->toDateString()
                    : 'none recorded',
                'icon' => 'wheat',
                'accent' => 'emerald',
            ],
            [
                'label' => 'Visits',
                'value' => $visitTotal,
                'meta' => $visitsLast30.' in the last 30 days',
                'icon' => 'route',
                'accent' => 'violet',
            ],
            [
                'label' => 'Open follow-ups',
                'value' => $openFollowups,
                'meta' => 'still awaiting action',
                'icon' => 'clipboard',
                'accent' => 'amber',
            ],
        ];

        $timeline = [];

        foreach ($surveys as $survey) {
            $date = $survey->survey_date?->toDateString() ?? '';

            $timeline[] = [
                'key' => 'survey-'.$survey->id,
                'kind' => 'survey',
                'kind_label' => 'Farm survey',
                'icon' => 'wheat',
                'date' => $date !== '' ? $date : '—',
                'time' => '',
                'title' => $survey->survey_type !== null ? $this->visitTypeLabel($survey->survey_type) : 'Farm survey',
                'subtitle' => collect([
                    $profileName((int) $survey->employee_id),
                    $this->label($survey->dealerParty?->name) !== '—' ? 'Dealer '.$this->label($survey->dealerParty?->name) : null,
                ])->filter(fn ($part) => filled($part) && $part !== '—')->implode(' · '),
                'status' => $this->label($survey->status),
                'status_variant' => $this->statusVariant($survey->status),
                'meta' => array_values(array_filter([
                    is_numeric($survey->quantity) ? 'Qty '.$this->amount($survey->quantity) : null,
                    is_numeric($survey->production_percent) ? 'Production '.number_format((float) $survey->production_percent, 1).'%' : null,
                    is_numeric($survey->fcr) ? 'FCR '.number_format((float) $survey->fcr, 3) : null,
                ])),
                'url' => Route::has('reports.farms.visits.show')
                    ? route('reports.farms.visits.show', $survey)
                    : null,
                'sort_at' => ($date !== '' ? $date : '0000-00-00').' 00:00:00',
            ];
        }

        foreach ($visits as $visit) {
            $date = $visit->visit_date?->toDateString() ?? '';
            $employee = $profileName((int) $visit->employee_id);

            $timeline[] = [
                'key' => 'visit-'.$visit->id,
                'kind' => 'visit',
                'kind_label' => 'Visit',
                'icon' => 'route',
                'date' => $date !== '' ? $date : '—',
                'time' => $visit->check_in_at?->format('H:i') ?? '',
                'title' => filled($visit->visit_no) ? (string) $visit->visit_no : 'Visit',
                'subtitle' => collect([
                    $this->visitTypeLabel($visit->visit_type),
                    $employee !== '—' ? $employee : null,
                ])->filter()->implode(' · '),
                'status' => $this->label($visit->status),
                'status_variant' => $this->statusVariant($visit->status),
                'meta' => array_values(array_filter([
                    filled($visit->outcome) ? 'Outcome: '.$visit->outcome : null,
                    is_numeric($visit->order_amount) ? 'Order '.$this->amount($visit->order_amount) : null,
                ])),
                'url' => null,
                'sort_at' => ($date !== '' ? $date : '0000-00-00').' '.($visit->check_in_at?->format('H:i:s') ?? '00:00:00'),
            ];
        }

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

        usort($timeline, fn (array $left, array $right) => strcmp($right['sort_at'], $left['sort_at']));

        $this->timeline = array_slice($timeline, 0, self::LIST_LIMIT);

        $photos = MarketingReportSupport::photos($party->attachments);

        foreach ($surveys as $survey) {
            foreach (MarketingReportSupport::photos($survey->attachments) as $photo) {
                if ($photo['caption'] === null) {
                    $photo['caption'] = trim('Survey '.($survey->survey_date?->toDateString() ?? ''), ' ·');
                }

                $photos[] = $photo;
            }
        }

        foreach ($visits as $visit) {
            foreach (MarketingReportSupport::photos($visit->attachments) as $photo) {
                if ($photo['caption'] === null) {
                    $photo['caption'] = trim('Visit '.$this->label($visit->visit_no).' · '.($visit->visit_date?->toDateString() ?? ''), ' ·');
                }

                $photos[] = $photo;
            }
        }

        $this->photos = array_slice($photos, 0, self::PHOTO_LIMIT);

        $this->related = $surveys
            ->map(fn (MktFarmSurvey $survey): array => [
                'id' => (int) $survey->id,
                'date' => $survey->survey_date?->toDateString() ?? '—',
                'type' => $survey->survey_type !== null ? $this->visitTypeLabel($survey->survey_type) : '—',
                'dealer' => $this->label($survey->dealerParty?->name),
                'breed' => $this->label($survey->breed),
                'quantity' => is_numeric($survey->quantity) ? $this->amount($survey->quantity) : '—',
                'production' => is_numeric($survey->production_percent)
                    ? number_format((float) $survey->production_percent, 2).'%'
                    : '—',
                'fcr' => is_numeric($survey->fcr) ? number_format((float) $survey->fcr, 3) : '—',
                'status' => $this->label($survey->status),
                'status_variant' => $this->statusVariant($survey->status),
                'employee' => $profileName((int) $survey->employee_id),
                'url' => Route::has('reports.farms.visits.show')
                    ? route('reports.farms.visits.show', $survey)
                    : null,
            ])
            ->values()
            ->all();

        $this->products = $products
            ->map(fn (MktPartyProduct $product): array => [
                'id' => (int) $product->id,
                'name' => $this->label($product->product_name),
                'brand' => $this->label($product->brand_name ?: $product->brand),
                'category' => $this->label($product->category_name),
                'unit' => $this->label($product->unit),
                'demand' => is_numeric($product->demand_qty) ? $this->amount($product->demand_qty) : '—',
                'price' => is_numeric($product->unit_price) ? $this->amount($product->unit_price) : '—',
                'competitor' => $this->label($product->competitor_brand ?: $product->competitor_company),
                'notes' => trim((string) ($product->notes ?? '')),
            ])
            ->values()
            ->all();

        $mapPoints = [];

        $partyMapPoint = MarketingReportSupport::mapPoint(
            $point,
            $this->pageTitle,
            $party->updated_at?->toDateTimeString() ?? '',
        );

        if ($partyMapPoint !== null) {
            $mapPoints[] = $partyMapPoint;
        }

        foreach ($surveys->take(10) as $survey) {
            $surveyPoint = MarketingReportSupport::usableCoord(
                $survey->visit?->check_in_lat,
                $survey->visit?->check_in_lng,
            );

            $surveyMapPoint = MarketingReportSupport::mapPoint(
                $surveyPoint,
                'Survey '.($survey->survey_date?->toDateString() ?? ''),
                $survey->survey_date?->toDateString() ?? '',
            );

            if ($surveyMapPoint !== null) {
                $mapPoints[] = $surveyMapPoint;
            }
        }

        $this->mapPoints = $mapPoints;
    }

    private function partyType(MktParty $party): string
    {
        return strtolower(trim((string) ($party->party_type ?? '')));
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

    private function sectorLabel(mixed $name, mixed $code): string
    {
        $label = trim((string) ($name ?? ''));
        $codeText = is_numeric($code) ? (string) (int) $code : trim((string) ($code ?? ''));

        if ($label === '') {
            return '—';
        }

        return $codeText !== '' ? $label.' ('.$codeText.')' : $label;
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
