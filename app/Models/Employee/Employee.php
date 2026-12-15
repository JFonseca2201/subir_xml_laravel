<?php

namespace App\Models\Employee;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\User;

class Employee extends Model

{
    use SoftDeletes;

    protected $fillable = [
        'identification',
        'first_name',
        'last_name',
        'email',
        'phone',
        'position',
        'salary',
        'hired_at',
        'created_by',
    ];

    protected $casts = [
        'salary' => 'decimal:2',
        'hired_at' => 'date',
    ];

    // Mutators para guardar en mayúsculas
    public function setFirstNameAttribute($value)
    {
        $this->attributes['first_name'] = strtoupper(trim($value));
    }

    public function setLastNameAttribute($value)
    {
        $this->attributes['last_name'] = strtoupper(trim($value));
    }

    public function setPositionAttribute($value)
    {
        $this->attributes['position'] = strtoupper(trim($value));
    }

    public function setEmailAttribute($value)
    {
        $this->attributes['email'] = strtolower(trim($value));
    }

    public function setIdentificationAttribute($value)
    {
        $this->attributes['identification'] = trim($value);
    }

    public function setPhoneAttribute($value)
    {
        $this->attributes['phone'] = trim($value);
    }

    // Relación con el usuario que creó el empleado
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class , 'created_by');
    }

    public function getFullNameAttribute(): string
    {
        return trim(($this->first_name ?? '') . ' ' . ($this->last_name ?? ''));
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(EmployeeAttendance::class, 'employee_id');
    }

    public function vacationBalances(): HasMany
    {
        return $this->hasMany(EmployeeVacationBalance::class, 'employee_id');
    }

    public function vacationMovements(): HasMany
    {
        return $this->hasMany(EmployeeVacationMovement::class, 'employee_id');
    }

    public function workSchedules(): HasMany
    {
        return $this->hasMany(WorkSchedule::class, 'employee_id');
    }

    public function novelties(): HasMany
    {
        return $this->hasMany(EmployeeNovelty::class, 'employee_id');
    }
}
