<?php

namespace App\Http\Controllers\Api\Mobile\Marketing;

use App\Http\Controllers\Controller;
use App\Models\Marketing\MktFollowup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class MarketingFollowupController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $status = $this->normalizeStatus($request->input('status'));

        $validator = Validator::make(array_merge($request->all(), ['status' => $status]), [
            'employee_id' => 'nullable|integer|min:1',
            'party_id' => 'nullable|integer|min:1',
            'status' => 'nullable|string|in:open,in_progress,completed,cancelled',
            'limit' => 'nullable|integer|min:1|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $query = MktFollowup::query()
            ->with(['party', 'attachments'])
            ->orderByDesc('id');

        if ($request->filled('employee_id')) {
            $employeeId = (int) $request->input('employee_id');
            $query->where(function ($builder) use ($employeeId) {
                $builder->where('employee_id', $employeeId)
                    ->orWhere('assigned_to_employee_id', $employeeId);
            });
        }

        if ($request->filled('party_id')) {
            $query->where('party_id', (int) $request->input('party_id'));
        }

        if ($status) {
            $query->where('status', $status);
        }

        $records = $query
            ->limit((int) $request->input('limit', 100))
            ->get()
            ->map(fn (MktFollowup $row) => $this->transform($row, true));

        return response()->json([
            'success' => true,
            'message' => 'Follow-ups fetched successfully.',
            'records' => $records,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $payload = $request->all();
        $payload['priority'] = $this->normalizePriority($request->input('priority'));
        $payload['status'] = $this->normalizeStatus($request->input('status', 'open')) ?? 'open';

        $validator = Validator::make($payload, [
            'employee_id' => 'required|integer|min:1',
            'party_id' => 'required|integer|min:1|exists:mkt_parties,id',
            'visit_id' => 'nullable|integer|min:1|exists:mkt_visits,id',
            'assigned_to_employee_id' => 'nullable|integer|min:1',
            'due_date' => 'nullable|date',
            'action_type' => 'nullable|string|max:80',
            'title' => 'nullable|string|max:200',
            'description' => 'nullable|string',
            'priority' => 'nullable|string|in:low,medium,high,urgent',
            'status' => 'nullable|string|in:open,in_progress,completed,cancelled',
            'notes' => 'nullable|string',
            'completion_note' => 'nullable|string',
        ]);

        $validator->after(function ($v) use ($payload) {
            if (empty($payload['title']) && empty($payload['action_type'])) {
                $v->errors()->add('title', 'The title field is required when action_type is empty.');
            }
        });

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $status = $payload['status'];
        $title = $payload['title'] ?? null;
        if (empty($title)) {
            $title = $payload['action_type'] ?? 'Follow-up';
        }

        $followup = MktFollowup::query()->create([
            'party_id' => (int) $request->input('party_id'),
            'visit_id' => $request->input('visit_id'),
            'employee_id' => (int) $request->input('employee_id'),
            'assigned_to_employee_id' => $request->input('assigned_to_employee_id'),
            'due_date' => $request->input('due_date'),
            'action_type' => $request->input('action_type'),
            'title' => $title,
            'description' => $request->input('description'),
            'priority' => $payload['priority'] ?? 'medium',
            'status' => $status,
            'notes' => $request->input('notes'),
            'completion_note' => $request->input('completion_note'),
            'completed_at' => $status === 'completed' ? now() : null,
        ]);

        $followup->load('party');

        return response()->json([
            'success' => true,
            'message' => 'Follow-up created successfully.',
            'data' => $this->transform($followup),
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $followup = MktFollowup::query()->find($id);

        if (! $followup) {
            return response()->json([
                'success' => false,
                'message' => 'Follow-up not found.',
            ], 404);
        }

        $payload = $request->all();
        if ($request->exists('priority')) {
            $payload['priority'] = $this->normalizePriority($request->input('priority'));
        }
        if ($request->exists('status')) {
            $payload['status'] = $this->normalizeStatus($request->input('status'));
        }

        $validator = Validator::make($payload, [
            'status' => 'nullable|string|in:open,in_progress,completed,cancelled',
            'notes' => 'nullable|string',
            'completion_note' => 'nullable|string',
            'description' => 'nullable|string',
            'title' => 'nullable|string|max:200',
            'priority' => 'nullable|string|in:low,medium,high,urgent',
            'due_date' => 'nullable|date',
            'assigned_to_employee_id' => 'nullable|integer|min:1',
            'action_type' => 'nullable|string|max:80',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        foreach (['title', 'description', 'notes', 'completion_note', 'due_date', 'assigned_to_employee_id', 'action_type'] as $field) {
            if ($request->exists($field)) {
                $followup->{$field} = $request->input($field);
            }
        }

        if ($request->exists('priority')) {
            $followup->priority = $payload['priority'];
        }

        if ($request->exists('status')) {
            $status = $payload['status'];
            $followup->status = $status;

            if ($status === 'completed') {
                if (! $followup->completed_at) {
                    $followup->completed_at = now();
                }
            } else {
                $followup->completed_at = null;
            }
        }

        $followup->save();
        $followup->load('party');

        return response()->json([
            'success' => true,
            'message' => 'Follow-up updated successfully.',
            'data' => $this->transform($followup),
        ]);
    }

    private function normalizePriority(?string $priority): ?string
    {
        if ($priority === null || $priority === '') {
            return null;
        }

        return $priority === 'normal' ? 'medium' : $priority;
    }

    private function normalizeStatus(?string $status): ?string
    {
        if ($status === null || $status === '') {
            return null;
        }

        return $status === 'done' ? 'completed' : $status;
    }

    /**
     * @return array<string, mixed>
     */
    private function transform(
        MktFollowup $row,
        bool $withAttachments = false
    ): array {
        $data = [
            'id' => $row->id,
            'partyId' => $row->party_id,
            'partyName' => $row->party?->name,
            'visitId' => $row->visit_id,
            'employeeId' => $row->employee_id,
            'assignedToEmployeeId' => $row->assigned_to_employee_id,
            'dueDate' => $row->due_date?->format('Y-m-d'),
            'actionType' => $row->action_type,
            'title' => $row->title,
            'description' => $row->description,
            'priority' => $row->priority,
            'status' => $row->status,
            'notes' => $row->notes,
            'completionNote' => $row->completion_note,
            'completedAt' => $row->completed_at?->format('Y-m-d H:i:s'),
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
