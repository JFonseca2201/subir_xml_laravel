<?php

namespace App\Models\Employee;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkSchedule extends Model
{
    protected $table = 'work_schedules';

    protected $fillable = [
        'employee_id',
        'day_of_week',
        'is_working_day',
        'expected_hours',
        'start_time',
        'end_time',
        'lunch_minutes',
        'late_tolerance_minutes',
    ];

    protected $casts = [
        'day_of_week' => 'integer',
        'is_working_day' => 'boolean',
        'expected_hours' => 'float',
        'lunch_minutes' => 'integer',
        'late_tolerance_minutes' => 'integer',
    ];

    public const DAY_LABELS = [
        1 => 'Lunes',
        2 => 'Martes',
        3 => 'Miércoles',
        4 => 'Jueves',
        5 => 'Viernes',
        6 => 'Sábado',
        7 => 'Domingo',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function getDayNameAttribute(): string
    {
        return self::DAY_LABELS[$this->day_of_week] ?? 'Día ' . $this->day_of_week;
    }
}
