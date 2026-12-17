<?php

namespace App\Livewire\Reports;

use App\Livewire\Concerns\InteractsWithAccessControl;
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
 * Read-only dealer profile: contact card, geography, KPI strip, photo gallery,
 * visit and follow-up timeline, the farms attached to the dealer and the
 * product lines it carries.
 *
 * Only dealer (and retailer/outlet) parties are reachable; every other party
 * type aborts with a 404 so the dealers report cannot be used to peek at farms.
 */
class MarketingDealerDetailPage extends Component
{
    use InteractsWithAccessControl;

    private const DEALER_TYPES = ['dealer', 'outlet'];

    private const LIST_LIMIT = 50;

    private const PHOTO_LIMIT = 24;

    public int $partyId = 0;

    public string $pageTitle = 'Dealer';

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
    public array $products = [];

    /** @var list<array{lat: float, lng: float, label: string, captured_at: string, accuracy_m: float|null}> */
    public array $mapPoints = [];

    public function mount(MktParty $party): void
    {
        $this->authorizePermission('reports.dealers.view');

        abort_unless(in_array($this->partyType($party), self::DEALER_TYPES, true), 404);

        $this->partyId = (int) $party->id;

        $this->loadParty($party);
    }

    public function render()
    {
        $this->authorizePermission('reports.dealers.view');

        return view('livewire.reports.marketing-dealer-detail-page', [
            'googleMapsKey' => app(GoogleMapsKey::class)->get(),
        ])->layout('layouts.app', ['title' => $this->pageTitle]);
    }

    private function loadParty(MktParty $party): void
    {
        $party->loadMissing(['attachments', 'market:id,name', 'parentParty:id,name,party_type']);
        $party->loadCount('visits');

        $profileReader = app(ErpLocalMasterDataReader::class);

        $this->pageTitle = $this->label($party->name) === '—'
            ? 'Dealer'
            : (string) ($party->trade_name ?: $party->name);

        $ownerPin = (int) ($party->owner_employee_id ?? 0);
        if ($ownerPin <= 0) {
            $ownerPin = (int) ($party->created_by_employee_id ?? 0);
        }

        $point = MarketingReportSupport::usableCoord($party->lat, $party->lng);

        $visits = MktVisit::query()
            ->where('party_id', $party->id)
            ->with('attachments')
            ->orderByDesc('visit_date')
            ->orderByDesc('id')
            ->limit(self::LIST_LIMIT)
            ->get();

        $followups = MktFollowup::query()
            ->where('party_id', $party->id)
            ->orderByDesc('due_date')
            ->orderByDesc('id')
            ->limit(self::LIST_LIMIT)
            ->get();

        $totals = MktVisit::query()
            ->where('party_id', $party->id)
            ->selectRaw('count(*) as total, sum(order_amount) as order_total, sum(collection_amount) as collection_total')
            ->first();

        $visitTotal = (int) ($totals->total ?? $party->visits_count ?? 0);
        $orderTotal = $totals->order_total ?? null;
        $collectionTotal = $totals->collection_total ?? null;

        $visitsLast30 = MktVisit::query()
            ->where('party_id', $party->id)
            ->whereDate('visit_date', '>=', Carbon::now()->subDays(30)->toDateString())
            ->count();

        $openFollowups = MktFollowup::query()
            ->where('party_id', $party->id)
            ->whereNotIn('status', ['completed', 'done', 'cancelled', 'closed'])
            ->count();

        $children = MktParty::query()
            ->where('parent_party_id', $party->id)
            ->orderBy('name')
            ->limit(self::LIST_LIMIT)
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

        $products = MktPartyProduct::query()
            ->where('party_id', $party->id)
            ->orderBy('product_name')
            ->limit(self::LIST_LIMIT)
            ->get();

        $pins = $visits->pluck('employee_id')
            ->merge($children->pluck('owner_employee_id'))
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

        $this->summary = [
            'name' => $this->label($party->name),
            'trade_name' => $this->label($party->trade_name),
            'code' => $code,
            'type' => $this->partyTypeLabel($party->party_type),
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
            'business_years' => is_numeric($party->business_years) ? number_format((float) $party->business_years, 1).' yrs' : '—',
            'credit_limit' => is_numeric($party->credit_limit) ? $this->amount($party->credit_limit) : '—',
            'payment_mode' => $this->label($party->payment_mode),
            'customer_type' => $this->label($party->customer_type),
            'business_type' => $this->label($party->business_type),
            'gelender' => $this->label($party->gelender),
            'parent' => $this->label($party->parentParty?->name),
            'notes' => trim((string) ($party->notes ?? '')),
            'visits_total' => $visitTotal,
            'visits_last_30' => $visitsLast30,
            'open_followups' => $openFollowups,
            'farms_under' => $children->count(),
            'products_total' => $products->count(),
            'created_at' => $party->created_at?->format('M j, Y H:i') ?? '—',
            'updated_at' => $party->updated_at?->format('M j, Y H:i') ?? '—',
            'print_url' => Route::has('reports.dealers.print')
                ? route('reports.dealers.print', $party)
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
            $this->contact('Trade licence', $party->trade_license_no),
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
                'Company' => $party->company_name,
                'Sector' => $this->sectorLabel($party->sector_name, $party->sector_code),
                'Customer type' => $party->customer_type,
                'Business type' => $party->business_type,
            ]),
        ];

        $this->kpis = [
            [
                'label' => 'Visits',
                'value' => $visitTotal,
                'meta' => $visitsLast30.' in the last 30 days',
                'icon' => 'route',
                'accent' => 'brand',
            ],
            [
                'label' => 'Open follow-ups',
                'value' => $openFollowups,
                'meta' => 'still awaiting action',
                'icon' => 'clipboard',
                'accent' => 'amber',
            ],
            [
                'label' => 'Farms attached',
                'value' => $children->count(),
                'meta' => 'farms and outlets under this dealer',
                'icon' => 'wheat',
                'accent' => 'emerald',
            ],
            [
                'label' => 'Order value',
                'value' => $this->amount($orderTotal),
                'meta' => 'collected '.$this->amount($collectionTotal),
                'icon' => 'receipt',
                'accent' => 'violet',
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
                'title' => $this->label($visit->visit_no),
                'subtitle' => collect([
                    $this->visitTypeLabel($visit->visit_type),
                    $employee !== '—' ? $employee : null,
                ])->filter()->implode(' · '),
                'status' => $this->label($visit->status),
                'status_variant' => $this->statusVariant($visit->status),
                'meta' => array_values(array_filter([
                    filled($visit->outcome) ? 'Outcome: '.$visit->outcome : null,
                    is_numeric($visit->order_amount) ? 'Order '.$this->amount($visit->order_amount) : null,
                    is_numeric($visit->collection_amount) ? 'Collection '.$this->amount($visit->collection_amount) : null,
                ])),
                'url' => Route::has('reports.dealers.visits.show')
                    ? route('reports.dealers.visits.show', $visit)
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
                    filled($followup->priority) ? 'Priority '.$followup->priority : null,
                    filled($followup->assigned_to_employee_id) ? 'Assigned to #'.$followup->assigned_to_employee_id : null,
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

        foreach ($visits as $visit) {
            foreach (MarketingReportSupport::photos($visit->attachments) as $photo) {
                if ($photo['caption'] === null) {
                    $photo['caption'] = trim('Visit '.$this->label($visit->visit_no).' · '.($visit->visit_date?->toDateString() ?? ''), ' ·');
                }

                $photos[] = $photo;
            }
        }

        $this->photos = array_slice($photos, 0, self::PHOTO_LIMIT);

        $this->related = $children
            ->map(function (MktParty $child) use ($profileName): array {
                $childPoint = MarketingReportSupport::usableCoord($child->lat, $child->lng);
                $type = $this->partyType($child);

                return [
                    'id' => (int) $child->id,
                    'name' => $this->label($child->name),
                    'type' => $this->partyTypeLabel($child->party_type),
                    'phone' => $this->label($child->phone),
                    'farm_type' => $this->label($child->farm_type),
                    'capacity' => is_numeric($child->capacity) ? $this->amount($child->capacity) : '—',
                    'owner' => $profileName((int) ($child->owner_employee_id ?? 0)),
                    'status' => $this->label($child->status),
                    'status_variant' => $this->statusVariant($child->status),
                    'address' => trim((string) ($child->address ?? '')),
                    'lat' => $childPoint['lat'] ?? null,
                    'lng' => $childPoint['lng'] ?? null,
                    'coords' => MarketingReportSupport::formatCoord($childPoint['lat'] ?? null, $childPoint['lng'] ?? null),
                    'url' => in_array($type, ['farm', 'farmer'], true) && Route::has('reports.farms.show')
                        ? route('reports.farms.show', $child)
                        : null,
                ];
            })
            ->values()
            ->all();

        $this->products = $products
            ->map(fn (MktPartyProduct $product): array => [
                'id' => (int) $product->id,
                'name' => $this->label($product->product_name),
                'brand' => $this->label($product->brand_name ?: $product->brand),
                'category' => $this->label($product->category_name),
                'unit' => $this->label($product->unit),
                'price' => is_numeric($product->unit_price) ? $this->amount($product->unit_price) : '—',
                'stock' => is_numeric($product->stock_qty) ? $this->amount($product->stock_qty) : '—',
                'competitor' => $this->label($product->competitor_brand ?: $product->competitor_company),
                'notes' => trim((string) ($product->notes ?? '')),
            ])
            ->values()
            ->all();

        $mapPoints = [];

        $partyPoint = MarketingReportSupport::mapPoint(
            $point,
            $this->pageTitle,
            $party->updated_at?->toDateTimeString() ?? '',
        );

        if ($partyPoint !== null) {
            $mapPoints[] = $partyPoint;
        }

        foreach ($visits->take(20) as $visit) {
            $visitPoint = MarketingReportSupport::usableCoord($visit->check_in_lat, $visit->check_in_lng)
                ?? MarketingReportSupport::usableCoord($visit->check_out_lat, $visit->check_out_lng);

            $visitMapPoint = MarketingReportSupport::mapPoint(
                $visitPoint,
                'Visit '.$this->label($visit->visit_no),
                $visit->check_in_at?->toDateTimeString() ?? ($visit->visit_date?->toDateString() ?? ''),
            );

            if ($visitMapPoint !== null) {
                $mapPoints[] = $visitMapPoint;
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
