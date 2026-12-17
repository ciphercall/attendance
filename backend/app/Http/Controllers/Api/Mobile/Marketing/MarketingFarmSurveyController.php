<?php

namespace App\Http\Controllers\Api\Mobile\Marketing;

use App\Http\Controllers\Controller;
use App\Models\Marketing\MktFarmSurvey;
use App\Models\Marketing\MktParty;
use App\Models\Marketing\MktSurveyValue;
use App\Models\Marketing\MktVisit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class MarketingFarmSurveyController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'employee_id' => 'nullable|integer|min:1',
            'party_id' => 'nullable|integer|min:1',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'limit' => 'nullable|integer|min:1|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $query = MktFarmSurvey::query()
            ->with(['party', 'dealerParty', 'values', 'attachments'])
            ->orderByDesc('survey_date')
            ->orderByDesc('id');

        if ($request->filled('employee_id')) {
            $query->where('employee_id', (int) $request->input('employee_id'));
        }

        if ($request->filled('party_id')) {
            $query->where('party_id', (int) $request->input('party_id'));
        }

        if ($request->filled('from') && $request->filled('to')) {
            $query->whereBetween('survey_date', [
                $request->input('from'),
                $request->input('to'),
            ]);
        }

        $records = $query
            ->limit((int) $request->input('limit', 100))
            ->get()
            ->map(fn (MktFarmSurvey $row) => $this->transform($row, true));

        return response()->json([
            'success' => true,
            'message' => 'Farm surveys fetched successfully.',
            'records' => $records,
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $survey = MktFarmSurvey::query()
            ->with(['party', 'dealerParty', 'values', 'attachments'])
            ->find($id);

        if (! $survey) {
            return response()->json([
                'success' => false,
                'message' => 'Farm survey not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Farm survey fetched successfully.',
            'data' => $this->transform($survey, true),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->storeRules());

        $validator->after(function ($v) use ($request) {
            foreach ($request->input('metrics', []) as $index => $metric) {
                if (empty($metric['metric_key']) && empty($metric['metric_code'])) {
                    $v->errors()->add("metrics.$index.metric_key", 'Either metric_key or metric_code is required.');
                }
            }
        });

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $survey = DB::transaction(function () use ($request) {
            $visitId = $request->input('visit_id');
            if (empty($visitId)) {
                $party = MktParty::query()->find((int) $request->input('party_id'));
                $visit = MktVisit::query()->create([
                    'party_id' => (int) $request->input('party_id'),
                    'employee_id' => (int) $request->input('employee_id'),
                    'market_id' => $party?->market_id,
                    'visit_date' => $request->input('survey_date'),
                    'visit_type' => 'survey',
                    'check_in_at' => now(),
                    'check_out_at' => now(),
                    'check_in_lat' => $request->input('check_in_lat'),
                    'check_in_lng' => $request->input('check_in_lng'),
                    'geo_verified' => $request->boolean('geo_verified'),
                    'purpose' => 'Farm visit report',
                    'objective' => 'Farm visit report',
                    'status' => 'completed',
                ]);
                $visitId = $visit->id;
            }

            $survey = MktFarmSurvey::query()->create([
                'party_id' => (int) $request->input('party_id'),
                'dealer_party_id' => $request->input('dealer_party_id'),
                'visit_id' => $visitId,
                'employee_id' => (int) $request->input('employee_id'),
                'survey_date' => $request->input('survey_date'),
                'survey_type' => $request->input('survey_type', 'poultry'),
                'hatch_date' => $request->input('hatch_date'),
                'receiving_date' => $request->input('receiving_date'),
                'receiving_time' => $request->input('receiving_time'),
                'breed' => $request->input('breed'),
                'doc_company' => $request->input('doc_company'),
                'feed_company' => $request->input('feed_company'),
                'farming_years' => $request->input('farming_years'),
                'farm_type' => $request->input('farm_type'),
                'age_days' => $request->input('age_days'),
                'quantity' => $request->input('quantity'),
                'quantity_unit_id' => $request->input('quantity_unit_id'),
                'chicks_product_id' => $request->input('chicks_product_id'),
                'chicks_brand' => $request->input('chicks_brand'),
                'mortality_quantity' => $request->input('mortality_quantity', $request->input('total_mortality')),
                'total_mortality' => $request->input('total_mortality', $request->input('mortality_quantity')),
                'present_mortality' => $request->input('present_mortality'),
                'mortality_percent' => $request->input('mortality_percent'),
                'rest_of_birds' => $request->input('rest_of_birds', $request->input('current_birds')),
                'feed_product_id' => $request->input('feed_product_id'),
                'bird_capacity' => $request->input('bird_capacity'),
                'current_birds' => $request->input('current_birds', $request->input('rest_of_birds')),
                'housing_type' => $request->input('housing_type', $request->input('shed_design')),
                'shed_design' => $request->input('shed_design'),
                'curtain_type' => $request->input('curtain_type'),
                'floor_type' => $request->input('floor_type'),
                'feeder_qty' => $request->input('feeder_qty'),
                'drinker_qty' => $request->input('drinker_qty'),
                'avg_temperature' => $request->input('avg_temperature'),
                'space_note' => $request->input('space_note'),
                'feed_brand' => $request->input('feed_brand', $request->input('feed_company')),
                'total_feed_intake_kg' => $request->input('total_feed_intake_kg'),
                'avg_feed_intake_kg' => $request->input('avg_feed_intake_kg'),
                'production_percent' => $request->input('production_percent'),
                'fcr' => $request->input('fcr'),
                'avg_body_weight_kg' => $request->input('avg_body_weight_kg'),
                'total_body_weight_kg' => $request->input('total_body_weight_kg'),
                'bag_weight_kg' => $request->input('bag_weight_kg'),
                'uniformity_percent' => $request->input('uniformity_percent'),
                'biosecurity_rating' => $request->input('biosecurity_rating'),
                'management_rating' => $request->input('management_rating'),
                'disease_present' => $request->exists('disease_present')
                    ? $request->boolean('disease_present')
                    : null,
                'disease_details' => $request->input('disease_details'),
                'technical_support_rating' => $request->input('technical_support_rating'),
                'economic_solvency_rating' => $request->input('economic_solvency_rating'),
                'problems' => $request->input('problems'),
                'recommendation' => $request->input('recommendation'),
                'notes' => $request->input('notes'),
                'comments' => $request->input('comments'),
                'territory' => $request->input('territory'),
                'zone' => $request->input('zone'),
                'extra_data' => $request->input('extra_data'),
                'status' => $request->input('status', 'submitted'),
            ]);

            foreach ($request->input('metrics', []) as $metric) {
                $metricKey = $metric['metric_key'] ?? $metric['metric_code'] ?? null;
                $metricCode = $metric['metric_code'] ?? $metric['metric_key'] ?? null;
                if (empty($metricKey) && empty($metricCode)) {
                    continue;
                }

                MktSurveyValue::query()->create([
                    'farm_survey_id' => $survey->id,
                    'metric_code' => $metricCode,
                    'metric_key' => $metricKey,
                    'metric_label' => $metric['metric_label'] ?? null,
                    'value_text' => $metric['value_text'] ?? null,
                    'value_number' => $metric['value_number'] ?? null,
                    'boolean_value' => array_key_exists('boolean_value', $metric)
                        ? (bool) $metric['boolean_value']
                        : null,
                    'date_value' => $metric['date_value'] ?? null,
                    'unit' => $metric['unit'] ?? null,
                    'unit_id' => $metric['unit_id'] ?? null,
                    'remarks' => $metric['remarks'] ?? null,
                ]);
            }

            return $survey->load(['party', 'dealerParty', 'values']);
        });

        return response()->json([
            'success' => true,
            'message' => 'Farm survey created successfully.',
            'data' => $this->transform($survey),
        ], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function storeRules(): array
    {
        return [
            'employee_id' => 'required|integer|min:1',
            'party_id' => 'required|integer|min:1|exists:mkt_parties,id',
            'dealer_party_id' => 'nullable|integer|min:1|exists:mkt_parties,id',
            'visit_id' => 'nullable|integer|min:1|exists:mkt_visits,id',
            'survey_date' => 'required|date',
            'survey_type' => 'nullable|string|max:80',
            'hatch_date' => 'nullable|date',
            'receiving_date' => 'nullable|date',
            'receiving_time' => 'nullable|string|max:8',
            'breed' => 'nullable|string|max:120',
            'doc_company' => 'nullable|string|max:160',
            'feed_company' => 'nullable|string|max:160',
            'farming_years' => 'nullable|numeric|min:0',
            'farm_type' => 'nullable|string|max:80',
            'age_days' => 'nullable|integer|min:0',
            'quantity' => 'nullable|numeric|min:0',
            'quantity_unit_id' => 'nullable|integer|min:1',
            'chicks_product_id' => 'nullable|integer|min:1',
            'chicks_brand' => 'nullable|string|max:120',
            'mortality_quantity' => 'nullable|numeric|min:0',
            'total_mortality' => 'nullable|numeric|min:0',
            'present_mortality' => 'nullable|numeric|min:0',
            'mortality_percent' => 'nullable|numeric|min:0|max:100',
            'rest_of_birds' => 'nullable|numeric|min:0',
            'feed_product_id' => 'nullable|integer|min:1',
            'bird_capacity' => 'nullable|numeric|min:0',
            'current_birds' => 'nullable|numeric|min:0',
            'housing_type' => 'nullable|string|max:80',
            'shed_design' => 'nullable|string|max:80',
            'curtain_type' => 'nullable|string|max:80',
            'floor_type' => 'nullable|string|max:80',
            'feeder_qty' => 'nullable|numeric|min:0',
            'drinker_qty' => 'nullable|numeric|min:0',
            'avg_temperature' => 'nullable|numeric',
            'space_note' => 'nullable|string|max:160',
            'feed_brand' => 'nullable|string|max:120',
            'total_feed_intake_kg' => 'nullable|numeric|min:0',
            'avg_feed_intake_kg' => 'nullable|numeric|min:0',
            'production_percent' => 'nullable|numeric|min:0|max:100',
            'fcr' => 'nullable|numeric|min:0',
            'avg_body_weight_kg' => 'nullable|numeric|min:0',
            'total_body_weight_kg' => 'nullable|numeric|min:0',
            'bag_weight_kg' => 'nullable|numeric|min:0',
            'uniformity_percent' => 'nullable|numeric|min:0|max:100',
            'biosecurity_rating' => 'nullable|integer|between:1,5',
            'management_rating' => 'nullable|integer|between:1,5',
            'disease_present' => 'nullable|boolean',
            'disease_details' => 'nullable|string',
            'technical_support_rating' => 'nullable|integer|between:1,5',
            'economic_solvency_rating' => 'nullable|integer|between:1,5',
            'problems' => 'nullable|string',
            'recommendation' => 'nullable|string',
            'notes' => 'nullable|string',
            'comments' => 'nullable|string',
            'territory' => 'nullable|string|max:120',
            'zone' => 'nullable|string|max:120',
            'check_in_lat' => 'nullable|numeric|between:-90,90',
            'check_in_lng' => 'nullable|numeric|between:-180,180',
            'geo_verified' => 'nullable|boolean',
            'extra_data' => 'nullable|array',
            'status' => 'nullable|string|max:30',
            'metrics' => 'nullable|array',
            'metrics.*.metric_key' => 'nullable|string|max:80',
            'metrics.*.metric_code' => 'nullable|string|max:80',
            'metrics.*.metric_label' => 'nullable|string|max:160',
            'metrics.*.value_text' => 'nullable|string|max:500',
            'metrics.*.value_number' => 'nullable|numeric',
            'metrics.*.boolean_value' => 'nullable|boolean',
            'metrics.*.date_value' => 'nullable|date',
            'metrics.*.unit' => 'nullable|string|max:40',
            'metrics.*.unit_id' => 'nullable|integer|min:1',
            'metrics.*.remarks' => 'nullable|string',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function transform(MktFarmSurvey $row, bool $withAttachments = false): array
    {
        $receivingTime = $row->receiving_time;
        if ($receivingTime instanceof \DateTimeInterface) {
            $receivingTime = $receivingTime->format('H:i:s');
        }

        $data = [
            'id' => $row->id,
            'publicId' => $row->public_id,
            'partyId' => $row->party_id,
            'partyName' => $row->party?->name,
            'dealerPartyId' => $row->dealer_party_id,
            'dealerPartyName' => $row->dealerParty?->name,
            'visitId' => $row->visit_id,
            'employeeId' => $row->employee_id,
            'surveyDate' => $row->survey_date?->format('Y-m-d'),
            'surveyType' => $row->survey_type,
            'hatchDate' => $row->hatch_date?->format('Y-m-d'),
            'receivingDate' => $row->receiving_date?->format('Y-m-d'),
            'receivingTime' => $receivingTime,
            'breed' => $row->breed,
            'docCompany' => $row->doc_company,
            'feedCompany' => $row->feed_company,
            'farmingYears' => $row->farming_years !== null ? (float) $row->farming_years : null,
            'farmType' => $row->farm_type,
            'ageDays' => $row->age_days,
            'quantity' => $row->quantity !== null ? (float) $row->quantity : null,
            'quantityUnitId' => $row->quantity_unit_id,
            'chicksProductId' => $row->chicks_product_id,
            'chicksBrand' => $row->chicks_brand,
            'mortalityQuantity' => $row->mortality_quantity !== null ? (float) $row->mortality_quantity : null,
            'totalMortality' => $row->total_mortality !== null ? (float) $row->total_mortality : null,
            'presentMortality' => $row->present_mortality !== null ? (float) $row->present_mortality : null,
            'mortalityPercent' => $row->mortality_percent !== null ? (float) $row->mortality_percent : null,
            'restOfBirds' => $row->rest_of_birds !== null ? (float) $row->rest_of_birds : null,
            'feedProductId' => $row->feed_product_id,
            'birdCapacity' => $row->bird_capacity !== null ? (float) $row->bird_capacity : null,
            'currentBirds' => $row->current_birds !== null ? (float) $row->current_birds : null,
            'housingType' => $row->housing_type,
            'shedDesign' => $row->shed_design,
            'curtainType' => $row->curtain_type,
            'floorType' => $row->floor_type,
            'feederQty' => $row->feeder_qty !== null ? (float) $row->feeder_qty : null,
            'drinkerQty' => $row->drinker_qty !== null ? (float) $row->drinker_qty : null,
            'avgTemperature' => $row->avg_temperature !== null ? (float) $row->avg_temperature : null,
            'spaceNote' => $row->space_note,
            'feedBrand' => $row->feed_brand,
            'totalFeedIntakeKg' => $row->total_feed_intake_kg !== null ? (float) $row->total_feed_intake_kg : null,
            'avgFeedIntakeKg' => $row->avg_feed_intake_kg !== null ? (float) $row->avg_feed_intake_kg : null,
            'productionPercent' => $row->production_percent !== null ? (float) $row->production_percent : null,
            'fcr' => $row->fcr !== null ? (float) $row->fcr : null,
            'avgBodyWeightKg' => $row->avg_body_weight_kg !== null ? (float) $row->avg_body_weight_kg : null,
            'totalBodyWeightKg' => $row->total_body_weight_kg !== null ? (float) $row->total_body_weight_kg : null,
            'bagWeightKg' => $row->bag_weight_kg !== null ? (float) $row->bag_weight_kg : null,
            'uniformityPercent' => $row->uniformity_percent !== null ? (float) $row->uniformity_percent : null,
            'biosecurityRating' => $row->biosecurity_rating,
            'managementRating' => $row->management_rating,
            'diseasePresent' => $row->disease_present,
            'diseaseDetails' => $row->disease_details,
            'technicalSupportRating' => $row->technical_support_rating,
            'economicSolvencyRating' => $row->economic_solvency_rating,
            'problems' => $row->problems,
            'recommendation' => $row->recommendation,
            'notes' => $row->notes,
            'comments' => $row->comments,
            'territory' => $row->territory,
            'zone' => $row->zone,
            'extraData' => $row->extra_data,
            'status' => $row->status,
            'metrics' => $row->relationLoaded('values')
                ? $row->values->map(fn (MktSurveyValue $v) => [
                    'id' => $v->id,
                    'metricCode' => $v->metric_code,
                    'metricKey' => $v->metric_key,
                    'metricLabel' => $v->metric_label,
                    'valueText' => $v->value_text,
                    'valueNumber' => $v->value_number !== null ? (float) $v->value_number : null,
                    'booleanValue' => $v->boolean_value,
                    'dateValue' => $v->date_value?->format('Y-m-d'),
                    'unit' => $v->unit,
                    'unitId' => $v->unit_id,
                    'remarks' => $v->remarks,
                ])->values()->all()
                : [],
            'createdAt' => $row->created_at?->format('Y-m-d H:i:s'),
            'updatedAt' => $row->updated_at?->format('Y-m-d H:i:s'),
        ];

        if ($withAttachments && $row->relationLoaded('attachments')) {
            $data['attachments'] = $row->attachments->map(fn ($a) => [
                'id' => $a->id,
                'fileType' => $a->file_type,
                'url' => $a->url,
                'path' => $a->path,
                'mimeType' => $a->mime_type,
                'caption' => $a->caption,
            ])->values()->all();
        }

        return $data;
    }
}
