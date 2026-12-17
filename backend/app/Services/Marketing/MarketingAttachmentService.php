<?php

namespace App\Services\Marketing;

use App\Models\Marketing\MktAttachment;
use App\Models\Marketing\MktFarmSurvey;
use App\Models\Marketing\MktFollowup;
use App\Models\Marketing\MktMarket;
use App\Models\Marketing\MktParty;
use App\Models\Marketing\MktVisit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class MarketingAttachmentService
{
    /** @var array<string, class-string<Model>> */
    public const ATTACHABLE_MAP = [
        'party' => MktParty::class,
        'market' => MktMarket::class,
        'visit' => MktVisit::class,
        'survey' => MktFarmSurvey::class,
        'followup' => MktFollowup::class,
    ];

    public function __construct(
        private readonly WebpImageConverter $converter,
    ) {}

    /**
     * Resolve whitelist alias (party|visit|survey|followup) to morph class.
     *
     * @return class-string<Model>
     */
    public function resolveAttachableClass(string $type): string
    {
        $key = strtolower(trim($type));
        if (! isset(self::ATTACHABLE_MAP[$key])) {
            throw new InvalidArgumentException(
                'Invalid attachable_type. Allowed: '
                    .implode(', ', array_keys(self::ATTACHABLE_MAP)).'.'
            );
        }

        return self::ATTACHABLE_MAP[$key];
    }

    public function store(
        string $attachableTypeAlias,
        int $attachableId,
        UploadedFile $file,
        ?int $employeeId = null,
        ?string $caption = null,
        ?string $fileType = null,
    ): MktAttachment {
        $class = $this->resolveAttachableClass($attachableTypeAlias);

        /** @var Model|null $parent */
        $parent = $class::query()->find($attachableId);
        if (! $parent) {
            throw new InvalidArgumentException("Attachable {$attachableTypeAlias} #{$attachableId} not found.");
        }

        $converted = $this->converter->convert($file);
        $uuid = (string) Str::uuid();
        $path = "marketing/{$attachableTypeAlias}/{$attachableId}/{$uuid}.webp";
        $disk = 'public';

        // With 'throw' => false a broken/detached storage link makes put() return
        // false while the row is still committed, producing an attachment whose
        // URL 404s. Refuse to persist a file that was not written.
        $written = Storage::disk($disk)->put($path, $converted['binary']);

        if ($written === false || ! Storage::disk($disk)->exists($path)) {
            throw new RuntimeException("Attachment could not be written to the '{$disk}' disk (storage link missing or not writable).");
        }

        return MktAttachment::query()->create([
            'attachable_type' => $class,
            'attachable_id' => $attachableId,
            'file_type' => $fileType ?: 'photo',
            'uploaded_by_employee_id' => $employeeId,
            'disk' => $disk,
            'path' => $path,
            'url' => Storage::disk($disk)->url($path),
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $converted['mime'],
            'size_bytes' => strlen($converted['binary']),
            'width' => $converted['width'],
            'height' => $converted['height'],
            'caption' => $caption,
        ]);
    }

    public function destroy(MktAttachment $attachment): void
    {
        if ($attachment->path) {
            Storage::disk($attachment->disk ?: 'public')->delete($attachment->path);
        }
        $attachment->delete();
    }
}
