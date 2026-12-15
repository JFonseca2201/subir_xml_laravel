<?php

namespace App\Models\Employee;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class EmployeeAttendance extends Model
{
    use SoftDeletes;

    protected $table = 'employee_attendances';

    public const STATUS_PRESENTE = 'presente';
    public const STATUS_VACACIONES_PARCIALES = 'vacaciones_parciales';
    public const STATUS_VACACIONES_COMPLETAS = 'vacaciones_completas';
    public const STATUS_FALTA = 'falta';
    public const STATUS_JUSTIFICADO = 'justificado';

    public const VALID_STATUSES = [
        self::STATUS_PRESENTE,
        self::STATUS_VACACIONES_PARCIALES,
        self::STATUS_VACACIONES_COMPLETAS,
        self::STATUS_FALTA,
        self::STATUS_JUSTIFICADO,
    ];

    protected $fillable = [
        'employee_id',
        'attendance_date',
        'check_in',
        'lunch_out',
        'lunch_in',
        'check_out',
        'expected_hours',
        'worked_hours',
        'vacation_hours_used',
        'late_minutes',
        'status',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'attendance_date' => 'date:Y-m-d',
        'expected_hours' => 'float',
        'worked_hours' => 'float',
        'vacation_hours_used' => 'float',
        'late_minutes' => 'integer',
    ];

    protected $appends = [
        'covered_hours',
        'is_shift_covered',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id')->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function vacationMovements(): HasMany
    {
        return $this->hasMany(EmployeeVacationMovement::class, 'attendance_id');
    }

    public function getCoveredHoursAttribute(): float
    {
        return round((float) $this->worked_hours + (float) $this->vacation_hours_used, 2);
    }

    public function getIsShiftCoveredAttribute(): bool
    {
        $expected = (float) $this->expected_hours;
        if ($expected <= 0) {
            return true;
        }
        if ($this->status === self::STATUS_JUSTIFICADO) {
            return true;
        }

        return ($this->covered_hours + 0.01) >= $expected;
    }
}
