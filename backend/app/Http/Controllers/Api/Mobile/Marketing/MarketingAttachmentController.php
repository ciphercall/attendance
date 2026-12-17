<?php

namespace App\Http\Controllers\Api\Mobile\Marketing;

use App\Http\Controllers\Controller;
use App\Models\Marketing\MktAttachment;
use App\Services\Marketing\MarketingAttachmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class MarketingAttachmentController extends Controller
{
    public function __construct(
        private readonly MarketingAttachmentService $attachmentService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'attachable_type' => 'required|string|in:party,market,visit,survey,followup',
            'attachable_id' => 'required|integer|min:1',
            'limit' => 'nullable|integer|min:1|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $class = $this->attachmentService->resolveAttachableClass($request->input('attachable_type'));
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        $records = MktAttachment::query()
            ->where('attachable_type', $class)
            ->where('attachable_id', (int) $request->input('attachable_id'))
            ->orderByDesc('id')
            ->limit((int) $request->input('limit', 100))
            ->get()
            ->map(fn (MktAttachment $row) => $this->transform($row));

        return response()->json([
            'success' => true,
            'message' => 'Attachments fetched successfully.',
            'records' => $records,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        // Accept legacy `photos[]`, plus `image` (single file) and `image[]`.
        $photos = $request->file('photos') ?? $request->file('image') ?? [];
        if ($photos instanceof UploadedFile) {
            $photos = [$photos];
        }

        $validator = Validator::make(
            array_merge($request->all(), ['photos' => $photos]),
            [
                'attachable_type' => 'required|string|in:party,market,visit,survey,followup',
                'attachable_id' => 'required|integer|min:1',
                'employee_id' => 'nullable|integer|min:1',
                'file_type' => 'nullable|string|max:40',
                'caption' => 'nullable|string|max:255',
                'photos' => 'required|array|min:1|max:20',
                'photos.*' => 'required|file|image|mimes:jpg,jpeg,png,webp|max:10240',
            ]
        );

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $created = [];
        $fileType = $request->input('file_type', 'photo');

        try {
            foreach ($photos as $photo) {
                $created[] = $this->attachmentService->store(
                    $request->input('attachable_type'),
                    (int) $request->input('attachable_id'),
                    $photo,
                    $request->filled('employee_id') ? (int) $request->input('employee_id') : null,
                    $request->input('caption'),
                    $fileType,
                );
            }
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'code' => 'INVALID_ATTACHMENT_TARGET',
                'message' => $e->getMessage(),
            ], 422);
        } catch (RuntimeException $e) {
            // A storage failure is not the client's fault: report it as 507 so
            // the app says "server could not store the file", not "upload failed".
            return response()->json([
                'success' => false,
                'code' => 'STORAGE_WRITE_FAILED',
                'message' => 'The server could not store the attachment (storage link missing or disk full). Nothing was saved.',
            ], 507);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'code' => 'SERVER_ERROR',
                'message' => 'The attachment could not be stored. Please try again.',
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => 'Attachments uploaded successfully.',
            'records' => collect($created)->map(fn (MktAttachment $row) => $this->transform($row))->values()->all(),
        ], 201);
    }

    public function destroy(int $id): JsonResponse
    {
        $attachment = MktAttachment::query()->find($id);

        if (! $attachment) {
            return response()->json([
                'success' => false,
                'message' => 'Attachment not found.',
            ], 404);
        }

        $this->attachmentService->destroy($attachment);

        return response()->json([
            'success' => true,
            'message' => 'Attachment deleted successfully.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function transform(MktAttachment $row): array
    {
        return [
            'id' => $row->id,
            'attachableType' => $row->attachable_type,
            'attachableId' => $row->attachable_id,
            'fileType' => $row->file_type ?? 'photo',
            'uploadedByEmployeeId' => $row->uploaded_by_employee_id,
            'disk' => $row->disk,
            'path' => $row->path,
            'url' => $row->url,
            'originalName' => $row->original_name,
            'mimeType' => $row->mime_type,
            'sizeBytes' => $row->size_bytes,
            'width' => $row->width,
            'height' => $row->height,
            'caption' => $row->caption,
            'createdAt' => $row->created_at?->format('Y-m-d H:i:s'),
        ];
    }
}
