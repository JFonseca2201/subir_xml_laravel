<?php

namespace App\Models\Employee;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EmployeeVacationBalance extends Model
{
    protected $table = 'employee_vacation_balances';

    public const DEFAULT_ASSIGNED_HOURS = 80.00; // 10 días x 8h
    public const DEFAULT_DAILY_HOURS = 8.00;

    protected $fillable = [
        'employee_id',
        'period_year',
        'assigned_hours',
        'adjustment_hours',
        'used_hours',
        'available_hours',
        'daily_hours_reference',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'period_year' => 'integer',
        'assigned_hours' => 'float',
        'adjustment_hours' => 'float',
        'used_hours' => 'float',
        'available_hours' => 'float',
        'daily_hours_reference' => 'float',
    ];

    protected $appends = [
        'total_entitled_hours',
        'is_depleted',
        'is_low_balance',
        'assigned_breakdown',
        'used_breakdown',
        'available_breakdown',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id')->withTrashed();
    }

    public function movements(): HasMany
    {
        return $this->hasMany(EmployeeVacationMovement::class, 'vacation_balance_id')
            ->orderByDesc('movement_date')
            ->orderByDesc('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function getTotalEntitledHoursAttribute(): float
    {
        return round((float) $this->assigned_hours + (float) $this->adjustment_hours, 2);
    }

    public function getIsDepletedAttribute(): bool
    {
        return (float) $this->available_hours <= 0.0001;
    }

    public function getIsLowBalanceAttribute(): bool
    {
        $avail = (float) $this->available_hours;

        return $avail > 0.0001 && $avail <= (float) ($this->daily_hours_reference ?: self::DEFAULT_DAILY_HOURS);
    }

    public function getAssignedBreakdownAttribute(): array
    {
        return self::formatHoursBreakdown($this->total_entitled_hours, (float) ($this->daily_hours_reference ?: self::DEFAULT_DAILY_HOURS));
    }

    public function getUsedBreakdownAttribute(): array
    {
        return self::formatHoursBreakdown((float) $this->used_hours, (float) ($this->daily_hours_reference ?: self::DEFAULT_DAILY_HOURS));
    }

    public function getAvailableBreakdownAttribute(): array
    {
        return self::formatHoursBreakdown((float) $this->available_hours, (float) ($this->daily_hours_reference ?: self::DEFAULT_DAILY_HOURS));
    }

    public static function formatHoursBreakdown(float $hours, float $dailyHours = 8.0): array
    {
        $daily = $dailyHours > 0 ? $dailyHours : 8.0;
        $safeHours = max(0, round($hours, 2));
        $days = (int) floor(($safeHours + 0.0001) / $daily);
        $remainingHours = round($safeHours - ($days * $daily), 2);
        if (abs($remainingHours) < 0.01) {
            $remainingHours = 0.0;
        }

        $hoursText = fmod($remainingHours, 1.0) === 0.0
            ? (string) (int) $remainingHours
            : rtrim(rtrim(number_format($remainingHours, 2, '.', ''), '0'), '.');

        return [
            'total_hours' => $safeHours,
            'days' => $days,
            'hours' => $remainingHours,
            'label' => "{$days}d {$hoursText}h",
        ];
    }
}
