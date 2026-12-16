<?php

namespace App\Models\Employee;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class EmployeeNovelty extends Model
{
    use SoftDeletes;

    protected $table = 'employee_novelties';

    public const TYPE_PERMISO_VACACIONES_HORAS = 'permiso_vacaciones_horas';
    public const TYPE_VACACIONES_DIA_COMPLETO = 'vacaciones_dia_completo';
    public const TYPE_ENFERMEDAD_COMPROBANTE = 'enfermedad_comprobante';
    public const TYPE_PERMISO_SIN_GOCE = 'permiso_sin_goce';
    public const TYPE_CALAMIDAD_JUSTIFICADA = 'calamidad_justificada';
    public const TYPE_FALTA_INJUSTIFICADA = 'falta_injustificada';
    public const TYPE_CREDITO_AJUSTE_VACACIONES = 'credito_ajuste_vacaciones';

    public const VALID_TYPES = [
        self::TYPE_PERMISO_VACACIONES_HORAS,
        self::TYPE_VACACIONES_DIA_COMPLETO,
        self::TYPE_ENFERMEDAD_COMPROBANTE,
        self::TYPE_PERMISO_SIN_GOCE,
        self::TYPE_CALAMIDAD_JUSTIFICADA,
        self::TYPE_FALTA_INJUSTIFICADA,
        self::TYPE_CREDITO_AJUSTE_VACACIONES,
    ];

    public const ENTRY_MODE_HOURS = 'hours';
    public const ENTRY_MODE_TIME_RANGE = 'time_range';
    public const ENTRY_MODE_FULL_DAY = 'full_day';

    public const VALID_ENTRY_MODES = [
        self::ENTRY_MODE_HOURS,
        self::ENTRY_MODE_TIME_RANGE,
        self::ENTRY_MODE_FULL_DAY,
    ];

    protected $fillable = [
        'employee_id',
        'attendance_id',
        'vacation_movement_id',
        'novelty_date',
        'period_year',
        'novelty_type',
        'entry_mode',
        'start_time',
        'end_time',
        'hours',
        'deducts_vacation',
        'has_voucher',
        'voucher_reference',
        'voucher_path',
        'voucher_original_name',
        'voucher_due_date',
        'converted_to_vacation_at',
        'original_novelty_type',
        'reason',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'novelty_date' => 'date:Y-m-d',
        'period_year' => 'integer',
        'hours' => 'float',
        'deducts_vacation' => 'boolean',
        'has_voucher' => 'boolean',
        'voucher_due_date' => 'date:Y-m-d',
        'converted_to_vacation_at' => 'datetime',
    ];

    public static function deductsVacationByType(string $type): bool
    {
        return in_array($type, [
            self::TYPE_PERMISO_VACACIONES_HORAS,
            self::TYPE_VACACIONES_DIA_COMPLETO,
        ], true);
    }

    public static function creditsVacationByType(string $type): bool
    {
        return $type === self::TYPE_CREDITO_AJUSTE_VACACIONES;
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id')->withTrashed();
    }

    public function attendance(): BelongsTo
    {
        return $this->belongsTo(EmployeeAttendance::class, 'attendance_id')->withTrashed();
    }

    public function vacationMovement(): BelongsTo
    {
        return $this->belongsTo(EmployeeVacationMovement::class, 'vacation_movement_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
