<?php

namespace App\Livewire\Reports;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\Marketing\MktFollowup;
use App\Models\Marketing\MktMarket;
use App\Models\Marketing\MktParty;
use App\Models\Marketing\MktVisit;
use App\Services\Erp\ErpLocalMasterDataReader;
use App\Services\Reports\GoogleMapsKey;
use App\Services\Reports\MarketingReportSupport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Livewire\Component;

/**
 * Read-only market profile: contacts, geography, KPI strip, photo gallery,
 * visits/follow-up timeline and the dealers and farms registered in the market.
 *
 * The record is loaded once in mount() into plain arrays so the view never
 * touches an Eloquent model and the page performs no writes.
 */
class MarketingMarketDetailPage extends Component
{
    use InteractsWithAccessControl;

    private const PARTY_LIMIT = 50;

    private const ACTIVITY_LIMIT = 50;

    private const PHOTO_LIMIT = 24;

    public int $marketId = 0;

    public string $pageTitle = 'Market';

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

    public function mount(MktMarket $market): void
    {
        $this->authorizePermission('reports.markets.view');

        $this->marketId = (int) $market->id;

        $this->loadMarket($market);
    }

    public function render()
    {
        $this->authorizePermission('reports.markets.view');

        return view('livewire.reports.marketing-market-detail-page', [
            'googleMapsKey' => app(GoogleMapsKey::class)->get(),
        ])->layout('layouts.app', ['title' => $this->pageTitle]);
    }

    private function loadMarket(MktMarket $market): void
    {
        $market->loadMissing('attachments');
        $market->loadCount('parties');

        $profileReader = app(ErpLocalMasterDataReader::class);

        $this->pageTitle = $this->label($market->name) === '—' ? 'Market' : (string) $market->name;

        // The creator is the owner; a market written before that column existed
        // falls back to whoever last updated it — the same ladder the markets
        // report uses.
        $ownerPin = (int) ($market->created_by_employee_id ?? 0);
        if ($ownerPin <= 0) {
            $ownerPin = (int) ($market->updated_by_employee_id ?? 0);
        }

        $point = MarketingReportSupport::usableCoord($market->lat, $market->lng);

        $typeCounts = MktParty::query()
            ->where('market_id', $market->id)
            ->selectRaw('party_type, count(*) as total')
            ->groupBy('party_type')
            ->pluck('total', 'party_type');

        $dealerCount = (int) ($typeCounts['dealer'] ?? 0) + (int) ($typeCounts['outlet'] ?? 0);
        $farmCount = (int) ($typeCounts['farm'] ?? 0) + (int) ($typeCounts['farmer'] ?? 0);

        $parties = MktParty::query()
            ->where('market_id', $market->id)
            ->orderBy('name')
            ->limit(self::PARTY_LIMIT)
            ->get([
                'id',
                'name',
                'party_type',
                'phone',
                'status',
                'farm_type',
                'capacity',
                'address',
                'lat',
                'lng',
                'owner_employee_id',
            ]);

        $visitScope = function ($query) use ($market): void {
            $query->where('market_id', $market->id)
                ->orWhereHas('party', fn ($party) => $party->where('market_id', $market->id));
        };

        $visitBase = MktVisit::query()->where($visitScope);
        $visitTotal = (clone $visitBase)->count();
        $visitsLast30 = (clone $visitBase)
            ->whereDate('visit_date', '>=', Carbon::now()->subDays(30)->toDateString())
            ->count();

        $visits = (clone $visitBase)
            ->with(['party:id,name,party_type', 'attachments'])
            ->orderByDesc('visit_date')
            ->orderByDesc('id')
            ->limit(self::ACTIVITY_LIMIT)
            ->get();

        $followupBase = MktFollowup::query()
            ->whereHas('party', fn ($party) => $party->where('market_id', $market->id));

        $openFollowups = (clone $followupBase)
            ->whereNotIn('status', ['completed', 'done', 'cancelled', 'closed'])
            ->count();

        $followups = (clone $followupBase)
            ->with('party:id,name')
            ->orderByDesc('due_date')
            ->orderByDesc('id')
            ->limit(self::ACTIVITY_LIMIT)
            ->get();

        $pins = $visits->pluck('employee_id')
            ->merge($parties->pluck('owner_employee_id'))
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

        $status = $this->label($market->status);
        $code = $this->label($market->code);
        $ownerName = $profileName($ownerPin);

        $this->summary = [
            'name' => $this->pageTitle,
            'code' => $code,
            'status' => $status,
            'status_variant' => $this->statusVariant($market->status),
            'owner' => $ownerName,
            'owner_designation' => (string) ($profiles[$ownerPin]['designation'] ?? ''),
            'description' => collect([
                $code !== '—' ? $code : null,
                $ownerName !== '—' ? 'Owner '.$ownerName : null,
                $status !== '—' ? $status : null,
            ])->filter()->implode(' · '),
            'company' => $this->label($market->company_name),
            'sector' => $this->sectorLabel($market->sector_name, $market->sector_code),
            'zone' => $this->label($market->zone_name),
            'product_types' => $this->stringList($market->product_types),
            'competitors' => $this->stringList($market->competitor_companies),
            'feed_share' => is_numeric($market->feed_share_percent) ? (float) $market->feed_share_percent : null,
            'chicks_share' => is_numeric($market->chicks_share_percent) ? (float) $market->chicks_share_percent : null,
            'dealer_total' => $dealerCount,
            'farm_total' => $farmCount,
            'party_total' => (int) ($market->parties_count ?? $parties->count()),
            'farm_counts' => [
                ['label' => 'Broiler', 'value' => (int) ($market->broiler_farm_count ?? 0)],
                ['label' => 'Layer', 'value' => (int) ($market->layer_farm_count ?? 0)],
                ['label' => 'Color', 'value' => (int) ($market->color_farm_count ?? 0)],
                ['label' => 'Cock', 'value' => (int) ($market->cock_farm_count ?? 0)],
            ],
            'feed_dealer_count' => is_numeric($market->feed_dealer_count) ? (int) $market->feed_dealer_count : null,
            'chicks_dealer_count' => is_numeric($market->chicks_dealer_count) ? (int) $market->chicks_dealer_count : null,
            'notes' => trim((string) ($market->notes ?? '')),
            'created_at' => $market->created_at?->format('M j, Y H:i') ?? '—',
            'updated_at' => $market->updated_at?->format('M j, Y H:i') ?? '—',
            'print_url' => Route::has('reports.markets.print')
                ? route('reports.markets.print', $market)
                : null,
        ];

        $phone = trim((string) ($market->phone ?? ''));

        $this->contacts = array_values(array_filter([
            $this->contact(
                'Phone',
                $phone,
                $phone !== '' ? 'tel:'.preg_replace('/[^0-9+]/', '', $phone) : null,
                $phone !== '' ? $phone : null,
            ),
            $this->contact('Owner', $ownerName === '—' ? null : $ownerName),
            $this->contact('Company', $market->company_name),
            $this->contact('Sector', $this->sectorLabel($market->sector_name, $market->sector_code)),
            $this->contact('Zone', $market->zone_name),
        ]));

        $this->geography = [
            'address' => trim((string) ($market->address ?? '')),
            'lat' => $point['lat'] ?? null,
            'lng' => $point['lng'] ?? null,
            'coords' => MarketingReportSupport::formatCoord($point['lat'] ?? null, $point['lng'] ?? null),
            'has_geo' => $point !== null,
            'google_maps_url' => $this->googleMapsUrl($point),
            'rows' => $this->rows([
                'Division' => $market->division_name,
                'District' => $market->district,
                'Upazila' => $market->upazila,
                'Union' => $market->union_name,
                'Village' => $market->village_name,
                'Zone' => $market->zone_name,
            ]),
        ];

        $this->kpis = [
            [
                'label' => 'Dealers',
                'value' => $dealerCount,
                'meta' => 'dealers & outlets on record',
                'icon' => 'store',
                'accent' => 'brand',
            ],
            [
                'label' => 'Farms',
                'value' => $farmCount,
                'meta' => 'farms & farmers on record',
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
                'title' => $this->label($visit->party?->name),
                'subtitle' => collect([$this->visitTypeLabel($visit->visit_type), $employee !== '—' ? $employee : null])
                    ->filter()
                    ->implode(' · '),
                'status' => $this->label($visit->status),
                'status_variant' => $this->statusVariant($visit->status),
                'meta' => array_values(array_filter([
                    filled($visit->visit_no) ? 'No '.$visit->visit_no : null,
                    filled($visit->outcome) ? 'Outcome: '.$visit->outcome : null,
                    is_numeric($visit->order_amount) ? 'Order '.$this->amount($visit->order_amount) : null,
                ])),
                'url' => Route::has('reports.markets.visits.show')
                    ? route('reports.markets.visits.show', $visit)
                    : null,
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
                    $this->label($followup->party?->name),
                    filled($followup->priority) ? 'Priority '.$followup->priority : null,
                ])->filter(fn ($part) => filled($part) && $part !== '—')->implode(' · '),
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

        $this->timeline = array_slice($timeline, 0, self::ACTIVITY_LIMIT);

        $photos = MarketingReportSupport::photos($market->attachments);

        foreach ($visits as $visit) {
            foreach (MarketingReportSupport::photos($visit->attachments) as $photo) {
                if ($photo['caption'] === null) {
                    $photo['caption'] = trim('Visit '.$this->label($visit->visit_no).' · '.($visit->visit_date?->toDateString() ?? ''), ' ·');
                }

                $photos[] = $photo;
            }
        }

        $this->photos = array_slice($photos, 0, self::PHOTO_LIMIT);

        $this->related = $parties
            ->map(function (MktParty $party) use ($profileName): array {
                $partyPoint = MarketingReportSupport::usableCoord($party->lat, $party->lng);
                $type = strtolower(trim((string) ($party->party_type ?? '')));

                return [
                    'id' => (int) $party->id,
                    'name' => $this->label($party->name),
                    'type' => $this->partyTypeLabel($party->party_type),
                    'phone' => $this->label($party->phone),
                    'farm_type' => $this->label($party->farm_type),
                    'owner' => $profileName((int) ($party->owner_employee_id ?? 0)),
                    'status' => $this->label($party->status),
                    'status_variant' => $this->statusVariant($party->status),
                    'lat' => $partyPoint['lat'] ?? null,
                    'lng' => $partyPoint['lng'] ?? null,
                    'coords' => MarketingReportSupport::formatCoord($partyPoint['lat'] ?? null, $partyPoint['lng'] ?? null),
                    'url' => $this->partyUrl($party, $type),
                ];
            })
            ->values()
            ->all();

        $mapPoints = [];

        $marketPoint = MarketingReportSupport::mapPoint(
            $point,
            $this->pageTitle,
            $market->updated_at?->toDateTimeString() ?? '',
        );

        if ($marketPoint !== null) {
            $mapPoints[] = $marketPoint;
        }

        foreach ($visits->take(20) as $visit) {
            $visitPoint = MarketingReportSupport::usableCoord($visit->check_in_lat, $visit->check_in_lng)
                ?? MarketingReportSupport::usableCoord($visit->check_out_lat, $visit->check_out_lng);

            $mapVisitPoint = MarketingReportSupport::mapPoint(
                $visitPoint,
                trim('Visit '.$this->label($visit->visit_no).' · '.$this->label($visit->party?->name), ' ·'),
                $visit->check_in_at?->toDateTimeString() ?? ($visit->visit_date?->toDateString() ?? ''),
            );

            if ($mapVisitPoint !== null) {
                $mapPoints[] = $mapVisitPoint;
            }
        }

        $this->mapPoints = $mapPoints;
    }

    private function partyUrl(MktParty $party, string $type): ?string
    {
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

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return collect($value)
            ->filter(fn ($item) => is_scalar($item) && trim((string) $item) !== '')
            ->map(fn ($item) => trim((string) $item))
            ->unique()
            ->values()
            ->all();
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
