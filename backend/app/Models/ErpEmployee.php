<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ErpEmployee extends Model
{
    protected $table = 'erp_employees';

    protected $primaryKey = 'erp_employee_id';

    public $incrementing = false;

    protected $keyType = 'int';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_TERMINATED = 'terminated';

    protected $fillable = [
        'erp_employee_id',
        'emp_id',
        'pin',
        'name',
        'employment_status',
        'status_changed_at',
        'sector_id',
        'department_name',
        'designation_name',
        'department_id',
        'designation_id',
        'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'erp_employee_id' => 'integer',
            'pin' => 'integer',
            'sector_id' => 'integer',
            'department_id' => 'integer',
            'designation_id' => 'integer',
            'synced_at' => 'datetime',
            'status_changed_at' => 'datetime',
        ];
    }

    /**
     * The only employees that may exist on a terminal.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('employment_status', self::STATUS_APPROVED);
    }

    public function isActive(): bool
    {
        return ($this->employment_status ?? self::STATUS_APPROVED) === self::STATUS_APPROVED;
    }

    /**
     * Name pushed to the terminals and shown in the sync UI: the employee id is
     * appended to the name so the per-device control panel and the device
     * itself show which ERP employee each user is.
     *
     * `Abdul Karim (233)` — the emp code with any `emp-` prefix stripped. The
     * internal employee id is used when no emp code is on record.
     */
    public function deviceDisplayName(): string
    {
        $name = trim((string) ($this->name ?? ''));
        $number = $this->deviceEmployeeNumber();

        if ($name === '') {
            return 'Employee ('.$number.')';
        }

        return $name.' ('.$number.')';
    }

    /**
     * The digits shown in parentheses: the emp code without its prefix, falling
     * back to the internal id when the emp code carries no digits.
     */
    public function deviceEmployeeNumber(): string
    {
        $digits = preg_replace('/\D+/', '', (string) ($this->emp_id ?? '')) ?? '';
        $digits = ltrim($digits, '0');

        if ($digits !== '') {
            return $digits;
        }

        return (string) (int) $this->erp_employee_id;
    }

    public function sector(): BelongsTo
    {
        return $this->belongsTo(ErpSector::class, 'sector_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(ErpDepartment::class, 'department_id');
    }

    public function designation(): BelongsTo
    {
        return $this->belongsTo(ErpDesignation::class, 'designation_id');
    }

    /**
     * @return array{name: string, designation: string|null, department: string|null, erp_employee_id: int|null, emp_id: string|null, sector_id: int|null}
     */
    public function toProfileArray(): array
    {
        return [
            'name' => trim((string) ($this->name ?? '')),
            'designation' => filled($this->designation_name) ? (string) $this->designation_name : null,
            'department' => filled($this->department_name) ? (string) $this->department_name : null,
            'erp_employee_id' => (int) $this->erp_employee_id,
            'emp_id' => $this->emp_id,
            'sector_id' => $this->sector_id ? (int) $this->sector_id : null,
        ];
    }
}
