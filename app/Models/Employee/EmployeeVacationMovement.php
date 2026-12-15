<?php

namespace App\Models\Employee;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeVacationMovement extends Model
{
    protected $table = 'employee_vacation_movements';

    public const TYPE_ASIGNACION_INICIAL = 'asignacion_inicial';
    public const TYPE_DEBITO_PERMISO = 'debito_permiso';
    public const TYPE_DEBITO_DIA_COMPLETO = 'debito_dia_completo';
    public const TYPE_CREDITO_AJUSTE = 'credito_ajuste';
    public const TYPE_REVERSO = 'reverso';

    protected $fillable = [
        'vacation_balance_id',
        'employee_id',
        'attendance_id',
        'novelty_id',
        'movement_date',
        'movement_type',
        'hours',
        'balance_before',
        'balance_after',
        'reason',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'movement_date' => 'date:Y-m-d',
        'hours' => 'float',
        'balance_before' => 'float',
        'balance_after' => 'float',
    ];

    public function balance(): BelongsTo
    {
        return $this->belongsTo(EmployeeVacationBalance::class, 'vacation_balance_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id')->withTrashed();
    }

    public function attendance(): BelongsTo
    {
        return $this->belongsTo(EmployeeAttendance::class, 'attendance_id')->withTrashed();
    }

    public function novelty(): BelongsTo
    {
        return $this->belongsTo(EmployeeNovelty::class, 'novelty_id')->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
