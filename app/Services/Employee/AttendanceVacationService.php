<?php

namespace App\Services\Employee;

use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeAttendance;
use App\Models\Employee\EmployeeNovelty;
use App\Models\Employee\EmployeeVacationBalance;
use App\Models\Employee\EmployeeVacationMovement;
use App\Models\Employee\WorkSchedule;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AttendanceVacationService
{
    public const DEFAULT_SCHEDULES = [
        1 => ['is_working_day' => true, 'expected_hours' => 8.00, 'start_time' => '08:00:00', 'end_time' => '17:00:00', 'lunch_minutes' => 60, 'late_tolerance_minutes' => 10],
        2 => ['is_working_day' => true, 'expected_hours' => 8.00, 'start_time' => '08:00:00', 'end_time' => '17:00:00', 'lunch_minutes' => 60, 'late_tolerance_minutes' => 10],
        3 => ['is_working_day' => true, 'expected_hours' => 8.00, 'start_time' => '08:00:00', 'end_time' => '17:00:00', 'lunch_minutes' => 60, 'late_tolerance_minutes' => 10],
        4 => ['is_working_day' => true, 'expected_hours' => 8.00, 'start_time' => '08:00:00', 'end_time' => '17:00:00', 'lunch_minutes' => 60, 'late_tolerance_minutes' => 10],
        5 => ['is_working_day' => true, 'expected_hours' => 8.00, 'start_time' => '08:00:00', 'end_time' => '17:00:00', 'lunch_minutes' => 60, 'late_tolerance_minutes' => 10],
        6 => ['is_working_day' => true, 'expected_hours' => 6.00, 'start_time' => '09:00:00', 'end_time' => '16:00:00', 'lunch_minutes' => 60, 'late_tolerance_minutes' => 10],
        7 => ['is_working_day' => false, 'expected_hours' => 0.00, 'start_time' => null, 'end_time' => null, 'lunch_minutes' => 0, 'late_tolerance_minutes' => 0],
    ];

    /**
     * Devuelve el horario semanal general (o específico del empleado si existe).
     */
    public function getWeeklySchedules(?int $employeeId = null): Collection
    {
        $this->ensureDefaultGeneralSchedules();

        $general = WorkSchedule::whereNull('employee_id')
            ->orderBy('day_of_week')
            ->get()
            ->keyBy('day_of_week');

        $overrides = collect();
        if ($employeeId) {
            $overrides = WorkSchedule::where('employee_id', $employeeId)
                ->orderBy('day_of_week')
                ->get()
                ->keyBy('day_of_week');
        }

        $result = collect();
        for ($day = 1; $day <= 7; $day++) {
            $schedule = $overrides->get($day) ?? $general->get($day);
            $result->push([
                'id' => $schedule?->id,
                'employee_id' => $schedule?->employee_id,
                'day_of_week' => $day,
                'day_name' => WorkSchedule::DAY_LABELS[$day] ?? "Día {$day}",
                'is_working_day' => (bool) ($schedule?->is_working_day ?? self::DEFAULT_SCHEDULES[$day]['is_working_day']),
                'expected_hours' => (float) ($schedule?->expected_hours ?? self::DEFAULT_SCHEDULES[$day]['expected_hours']),
                'start_time' => $schedule?->start_time ? substr($schedule->start_time, 0, 5) : (self::DEFAULT_SCHEDULES[$day]['start_time'] ? substr(self::DEFAULT_SCHEDULES[$day]['start_time'], 0, 5) : null),
                'end_time' => $schedule?->end_time ? substr($schedule->end_time, 0, 5) : (self::DEFAULT_SCHEDULES[$day]['end_time'] ? substr(self::DEFAULT_SCHEDULES[$day]['end_time'], 0, 5) : null),
                'lunch_minutes' => (int) ($schedule?->lunch_minutes ?? self::DEFAULT_SCHEDULES[$day]['lunch_minutes']),
                'late_tolerance_minutes' => (int) ($schedule?->late_tolerance_minutes ?? self::DEFAULT_SCHEDULES[$day]['late_tolerance_minutes']),
            ]);
        }

        return $result;
    }

    /**
     * Asegura que existan los 7 días de jornada general por defecto en BD.
     */
    public function ensureDefaultGeneralSchedules(): void
    {
        $existingDays = WorkSchedule::whereNull('employee_id')
            ->pluck('day_of_week')
            ->all();

        foreach (self::DEFAULT_SCHEDULES as $day => $cfg) {
            if (!in_array($day, $existingDays, true)) {
                WorkSchedule::create(array_merge($cfg, [
                    'employee_id' => null,
                    'day_of_week' => $day,
                ]));
            }
        }
    }

    /**
     * Actualiza la configuración de jornada semanal (general o de un empleado).
     */
    public function updateWorkSchedules(array $schedules, ?int $employeeId = null): Collection
    {
        DB::transaction(function () use ($schedules, $employeeId) {
            foreach ($schedules as $row) {
                $day = (int) $row['day_of_week'];
                $isWorking = (bool) ($row['is_working_day'] ?? false);
                $startTime = $isWorking && !empty($row['start_time']) ? $this->normalizeTime($row['start_time']) : null;
                $endTime = $isWorking && !empty($row['end_time']) ? $this->normalizeTime($row['end_time']) : null;
                $lunchMinutes = $isWorking ? max(0, (int) ($row['lunch_minutes'] ?? 0)) : 0;
                $tolerance = $isWorking ? max(0, (int) ($row['late_tolerance_minutes'] ?? 0)) : 0;
                $expectedHours = $isWorking ? max(0, round((float) ($row['expected_hours'] ?? 0), 2)) : 0.00;

                WorkSchedule::updateOrCreate(
                    [
                        'employee_id' => $employeeId,
                        'day_of_week' => $day,
                    ],
                    [
                        'is_working_day' => $isWorking,
                        'expected_hours' => $expectedHours,
                        'start_time' => $startTime,
                        'end_time' => $endTime,
                        'lunch_minutes' => $lunchMinutes,
                        'late_tolerance_minutes' => $tolerance,
                    ]
                );
            }
        });

        return $this->getWeeklySchedules($employeeId);
    }

    /**
     * Obtiene la configuración de jornada esperada para un empleado y fecha concreta.
     */
    public function getScheduleForDate(int $employeeId, Carbon $date): array
    {
        $dayOfWeek = (int) $date->dayOfWeekIso; // 1 = Lunes ... 7 = Domingo
        $weekly = $this->getWeeklySchedules($employeeId)->keyBy('day_of_week');

        return $weekly->get($dayOfWeek) ?? array_merge(self::DEFAULT_SCHEDULES[$dayOfWeek], [
            'day_of_week' => $dayOfWeek,
            'day_name' => WorkSchedule::DAY_LABELS[$dayOfWeek] ?? "Día {$dayOfWeek}",
        ]);
    }

    /**
     * Obtiene o inicializa la bolsa de vacaciones anual (80h = 10 días × 8h) con su asiento inicial en el Kardex.
     */
    public function getOrInitializeBalance(Employee $employee, int $periodYear, ?int $userId = null, bool $lock = false): EmployeeVacationBalance
    {
        $query = EmployeeVacationBalance::where('employee_id', $employee->id)
            ->where('period_year', $periodYear);

        if ($lock) {
            $query->lockForUpdate();
        }

        $balance = $query->first();

        if ($balance) {
            return $balance;
        }

        $initialHours = EmployeeVacationBalance::DEFAULT_ASSIGNED_HOURS;
        $dailyRef = EmployeeVacationBalance::DEFAULT_DAILY_HOURS;

        $balance = EmployeeVacationBalance::create([
            'employee_id' => $employee->id,
            'period_year' => $periodYear,
            'assigned_hours' => $initialHours,
            'adjustment_hours' => 0.00,
            'used_hours' => 0.00,
            'available_hours' => $initialHours,
            'daily_hours_reference' => $dailyRef,
            'notes' => 'Asignación anual inicial (10 días × 8h)',
            'created_by' => $userId,
            'updated_by' => $userId,
        ]);

        EmployeeVacationMovement::create([
            'vacation_balance_id' => $balance->id,
            'employee_id' => $employee->id,
            'attendance_id' => null,
            'movement_date' => Carbon::create($periodYear, 1, 1)->format('Y-m-d'),
            'movement_type' => EmployeeVacationMovement::TYPE_ASIGNACION_INICIAL,
            'hours' => $initialHours,
            'balance_before' => 0.00,
            'balance_after' => $initialHours,
            'reason' => "Asignación anual de vacaciones {$periodYear} (10 días × 8h)",
            'notes' => 'Saldo inicial automático de la bolsa de horas de vacaciones.',
            'created_by' => $userId,
        ]);

        return $balance->fresh();
    }

    /**
     * Resumen completo del módulo: empleados activos + bolsas de vacaciones + KPIs + alertas + horarios.
     */
    public function getSummary(int $periodYear, ?string $referenceDate = null, ?int $userId = null): array
    {
        $today = $referenceDate
            ? Carbon::parse($referenceDate)->format('Y-m-d')
            : now('America/Guayaquil')->format('Y-m-d');

        $employees = Employee::whereNull('deleted_at')
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();

        // Inicializar bolsas faltantes dentro de transacción corta
        DB::transaction(function () use ($employees, $periodYear, $userId) {
            foreach ($employees as $employee) {
                $this->getOrInitializeBalance($employee, $periodYear, $userId, false);
            }
        });

        $balances = EmployeeVacationBalance::where('period_year', $periodYear)
            ->whereIn('employee_id', $employees->pluck('id'))
            ->get()
            ->keyBy('employee_id');

        $todayAttendances = EmployeeAttendance::whereDate('attendance_date', $today)
            ->whereIn('employee_id', $employees->pluck('id'))
            ->get()
            ->keyBy('employee_id');

        $monthStart = Carbon::parse($today)->startOfMonth()->format('Y-m-d');
        $monthEnd = Carbon::parse($today)->endOfMonth()->format('Y-m-d');

        $monthlyStats = EmployeeAttendance::selectRaw(
            'employee_id, COUNT(*) as days_logged, SUM(worked_hours) as total_worked, SUM(vacation_hours_used) as total_vacation_hours, SUM(late_minutes) as total_late_minutes, SUM(CASE WHEN status = "falta" THEN 1 ELSE 0 END) as absences_count'
        )
            ->whereBetween('attendance_date', [$monthStart, $monthEnd])
            ->whereIn('employee_id', $employees->pluck('id'))
            ->groupBy('employee_id')
            ->get()
            ->keyBy('employee_id');

        $noveltyStats = EmployeeNovelty::selectRaw(
            'employee_id,
            COUNT(*) as total_novelties,
            SUM(CASE WHEN deducts_vacation = 1 THEN 1 ELSE 0 END) as vacation_novelties_count,
            SUM(CASE WHEN novelty_type = "enfermedad_comprobante" THEN 1 ELSE 0 END) as sick_leave_count,
            SUM(CASE WHEN novelty_type = "enfermedad_comprobante" THEN hours ELSE 0 END) as sick_leave_hours,
            SUM(CASE WHEN has_voucher = 1 THEN 1 ELSE 0 END) as with_voucher_count,
            SUM(CASE WHEN deducts_vacation = 0 AND novelty_type NOT IN ("enfermedad_comprobante", "credito_ajuste_vacaciones") THEN 1 ELSE 0 END) as other_novelties_count'
        )
            ->where('period_year', $periodYear)
            ->whereIn('employee_id', $employees->pluck('id'))
            ->groupBy('employee_id')
            ->get()
            ->keyBy('employee_id');

        $rows = [];
        $depletedEmployees = [];
        $lowBalanceEmployees = [];
        $totalAssigned = 0.0;
        $totalUsed = 0.0;
        $totalAvailable = 0.0;
        $presentToday = 0;
        $totalNoveltiesPeriod = 0;
        $totalSickLeaveCount = 0;
        $totalSickLeaveHours = 0.0;
        $totalVouchersCount = 0;

        foreach ($employees as $employee) {
            /** @var EmployeeVacationBalance|null $balance */
            $balance = $balances->get($employee->id);
            $attToday = $todayAttendances->get($employee->id);
            $mStat = $monthlyStats->get($employee->id);
            $nStat = $noveltyStats->get($employee->id);

            $entitled = $balance ? (float) $balance->total_entitled_hours : 80.0;
            $used = $balance ? (float) $balance->used_hours : 0.0;
            $available = $balance ? (float) $balance->available_hours : 80.0;
            $consumedPct = $entitled > 0 ? min(100, round(($used / $entitled) * 100, 1)) : 0;

            $totalAssigned += $entitled;
            $totalUsed += $used;
            $totalAvailable += $available;
            $totalNoveltiesPeriod += (int) ($nStat->total_novelties ?? 0);
            $totalSickLeaveCount += (int) ($nStat->sick_leave_count ?? 0);
            $totalSickLeaveHours += (float) ($nStat->sick_leave_hours ?? 0);
            $totalVouchersCount += (int) ($nStat->with_voucher_count ?? 0);

            if ($attToday && in_array($attToday->status, [
                EmployeeAttendance::STATUS_PRESENTE,
                EmployeeAttendance::STATUS_VACACIONES_PARCIALES,
            ], true)) {
                $presentToday++;
            }

            if ($balance && $balance->is_depleted) {
                $depletedEmployees[] = [
                    'employee_id' => $employee->id,
                    'full_name' => $employee->full_name,
                    'position' => $employee->position,
                    'available_hours' => 0.0,
                ];
            } elseif ($balance && $balance->is_low_balance) {
                $lowBalanceEmployees[] = [
                    'employee_id' => $employee->id,
                    'full_name' => $employee->full_name,
                    'position' => $employee->position,
                    'available_hours' => $available,
                ];
            }

            $rows[] = [
                'employee' => [
                    'id' => $employee->id,
                    'identification' => $employee->identification,
                    'first_name' => $employee->first_name,
                    'last_name' => $employee->last_name,
                    'full_name' => $employee->full_name,
                    'position' => $employee->position,
                    'email' => $employee->email,
                    'phone' => $employee->phone,
                    'hired_at' => $employee->hired_at?->format('Y-m-d'),
                ],
                'balance' => $balance ? [
                    'id' => $balance->id,
                    'period_year' => $balance->period_year,
                    'assigned_hours' => (float) $balance->assigned_hours,
                    'adjustment_hours' => (float) $balance->adjustment_hours,
                    'total_entitled_hours' => $entitled,
                    'used_hours' => $used,
                    'available_hours' => $available,
                    'daily_hours_reference' => (float) $balance->daily_hours_reference,
                    'consumed_percentage' => $consumedPct,
                    'is_depleted' => $balance->is_depleted,
                    'is_low_balance' => $balance->is_low_balance,
                    'assigned_breakdown' => $balance->assigned_breakdown,
                    'used_breakdown' => $balance->used_breakdown,
                    'available_breakdown' => $balance->available_breakdown,
                ] : null,
                'today_attendance' => $attToday ? $this->serializeAttendance($attToday) : null,
                'monthly_stats' => [
                    'days_logged' => (int) ($mStat->days_logged ?? 0),
                    'total_worked' => round((float) ($mStat->total_worked ?? 0), 2),
                    'total_vacation_hours' => round((float) ($mStat->total_vacation_hours ?? 0), 2),
                    'total_late_minutes' => (int) ($mStat->total_late_minutes ?? 0),
                    'absences_count' => (int) ($mStat->absences_count ?? 0),
                ],
                'novelty_stats' => [
                    'total_novelties' => (int) ($nStat->total_novelties ?? 0),
                    'vacation_novelties_count' => (int) ($nStat->vacation_novelties_count ?? 0),
                    'sick_leave_count' => (int) ($nStat->sick_leave_count ?? 0),
                    'sick_leave_hours' => round((float) ($nStat->sick_leave_hours ?? 0), 2),
                    'with_voucher_count' => (int) ($nStat->with_voucher_count ?? 0),
                    'other_novelties_count' => (int) ($nStat->other_novelties_count ?? 0),
                ],
            ];
        }

        return [
            'period_year' => $periodYear,
            'reference_date' => $today,
            'kpis' => [
                'active_employees' => $employees->count(),
                'attendances_today' => $todayAttendances->count(),
                'present_today' => $presentToday,
                'total_assigned_hours' => round($totalAssigned, 2),
                'total_used_hours' => round($totalUsed, 2),
                'total_available_hours' => round($totalAvailable, 2),
                'depleted_count' => count($depletedEmployees),
                'low_balance_count' => count($lowBalanceEmployees),
                'novelties_period_count' => $totalNoveltiesPeriod,
                'sick_leave_period_count' => $totalSickLeaveCount,
                'sick_leave_period_hours' => round($totalSickLeaveHours, 2),
                'vouchers_count' => $totalVouchersCount,
            ],
            'alerts' => [
                'depleted_employees' => $depletedEmployees,
                'low_balance_employees' => $lowBalanceEmployees,
            ],
            'employees' => $rows,
            'schedules' => $this->getWeeklySchedules(null)->values(),
        ];
    }

    /**
     * Registra o actualiza la asistencia diaria de un empleado, cruzando horas de vacaciones si aplica.
     */
    public function saveDailyAttendance(array $data, ?int $userId = null): array
    {
        return DB::transaction(function () use ($data, $userId) {
            $employee = Employee::whereNull('deleted_at')->findOrFail($data['employee_id']);
            $date = Carbon::parse($data['attendance_date']);
            $dateStr = $date->format('Y-m-d');
            $periodYear = (int) $date->year;

            $schedule = $this->getScheduleForDate($employee->id, $date);
            $expectedHours = array_key_exists('expected_hours', $data) && $data['expected_hours'] !== null && $data['expected_hours'] !== ''
                ? max(0, round((float) $data['expected_hours'], 2))
                : (float) $schedule['expected_hours'];

            $checkIn = !empty($data['check_in']) ? $this->normalizeTime($data['check_in']) : null;
            $lunchOut = !empty($data['lunch_out']) ? $this->normalizeTime($data['lunch_out']) : null;
            $lunchIn = !empty($data['lunch_in']) ? $this->normalizeTime($data['lunch_in']) : null;
            $checkOut = !empty($data['check_out']) ? $this->normalizeTime($data['check_out']) : null;

            $vacationHours = max(0, round((float) ($data['vacation_hours_used'] ?? 0), 2));
            $requestedStatus = $data['status'] ?? null;

            // Si el usuario eligió explícitamente "vacaciones_completas" sin indicar horas, usar jornada esperada (o 8h)
            if ($requestedStatus === EmployeeAttendance::STATUS_VACACIONES_COMPLETAS && $vacationHours <= 0) {
                $vacationHours = $expectedHours > 0 ? $expectedHours : EmployeeVacationBalance::DEFAULT_DAILY_HOURS;
            }

            // Si es falta o justificado sin horas trabajadas ni vacaciones
            if (in_array($requestedStatus, [EmployeeAttendance::STATUS_FALTA, EmployeeAttendance::STATUS_JUSTIFICADO], true) && $vacationHours <= 0 && !$checkIn && !$checkOut) {
                $workedHours = 0.0;
                $lateMinutes = 0;
            } else {
                $calc = $this->calculateWorkedAndLate(
                    $dateStr,
                    $checkIn,
                    $lunchOut,
                    $lunchIn,
                    $checkOut,
                    $schedule,
                    $vacationHours,
                    isset($data['worked_hours']) && $data['worked_hours'] !== '' && $data['worked_hours'] !== null
                        ? (float) $data['worked_hours']
                        : null,
                    isset($data['late_minutes']) && $data['late_minutes'] !== '' && $data['late_minutes'] !== null
                        ? (int) $data['late_minutes']
                        : null
                );

                $workedHours = $calc['worked_hours'];
                $lateMinutes = $calc['late_minutes'];
            }

            $status = $this->resolveStatus($workedHours, $vacationHours, $expectedHours, $requestedStatus);

            // Buscar registro previo (incluyendo soft-deleted para respetar unique(employee_id, attendance_date))
            $attendance = EmployeeAttendance::withTrashed()
                ->where('employee_id', $employee->id)
                ->whereDate('attendance_date', $dateStr)
                ->first();

            $wasTrashed = $attendance && $attendance->trashed();
            $previousVacationHours = ($attendance && !$wasTrashed)
                ? round((float) $attendance->vacation_hours_used, 2)
                : 0.0;

            // Lock del saldo anual del empleado para asegurar atomicidad en el Kardex de vacaciones
            $balance = $this->getOrInitializeBalance($employee, $periodYear, $userId, true);
            $deltaVacation = round($vacationHours - $previousVacationHours, 2);

            if ($deltaVacation > 0 && ($balance->available_hours + 0.0001) < $deltaVacation) {
                throw ValidationException::withMessages([
                    'vacation_hours_used' => [
                        sprintf(
                            'Saldo insuficiente de vacaciones para %s. Disponible: %.2fh; intentas descontar %.2fh adicionales.',
                            $employee->full_name,
                            $balance->available_hours,
                            $deltaVacation
                        ),
                    ],
                ]);
            }

            if ($attendance) {
                if ($wasTrashed) {
                    $attendance->restore();
                }
                $attendance->fill([
                    'check_in' => $checkIn,
                    'lunch_out' => $lunchOut,
                    'lunch_in' => $lunchIn,
                    'check_out' => $checkOut,
                    'expected_hours' => $expectedHours,
                    'worked_hours' => $workedHours,
                    'vacation_hours_used' => $vacationHours,
                    'late_minutes' => $lateMinutes,
                    'status' => $status,
                    'notes' => $data['notes'] ?? null,
                    'updated_by' => $userId,
                ]);
                $attendance->save();
            } else {
                $attendance = EmployeeAttendance::create([
                    'employee_id' => $employee->id,
                    'attendance_date' => $dateStr,
                    'check_in' => $checkIn,
                    'lunch_out' => $lunchOut,
                    'lunch_in' => $lunchIn,
                    'check_out' => $checkOut,
                    'expected_hours' => $expectedHours,
                    'worked_hours' => $workedHours,
                    'vacation_hours_used' => $vacationHours,
                    'late_minutes' => $lateMinutes,
                    'status' => $status,
                    'notes' => $data['notes'] ?? null,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);
            }

            $movement = null;
            if (abs($deltaVacation) >= 0.01) {
                $before = round((float) $balance->available_hours, 2);
                $balance->used_hours = max(0, round((float) $balance->used_hours + $deltaVacation, 2));
                $balance->available_hours = round((float) $balance->assigned_hours + (float) $balance->adjustment_hours - (float) $balance->used_hours, 2);
                $balance->updated_by = $userId;
                $balance->save();

                if ($deltaVacation > 0) {
                    $isFullDay = ($status === EmployeeAttendance::STATUS_VACACIONES_COMPLETAS)
                        || ($expectedHours > 0 && $vacationHours >= $expectedHours && $workedHours <= 0);
                    $movementType = $isFullDay
                        ? EmployeeVacationMovement::TYPE_DEBITO_DIA_COMPLETO
                        : EmployeeVacationMovement::TYPE_DEBITO_PERMISO;
                    $reason = !empty($data['vacation_reason'])
                        ? trim($data['vacation_reason'])
                        : ($isFullDay
                            ? "Vacaciones día completo ({$dateStr})"
                            : "Permiso con cargo a vacaciones en asistencia ({$dateStr})");

                    $movement = EmployeeVacationMovement::create([
                        'vacation_balance_id' => $balance->id,
                        'employee_id' => $employee->id,
                        'attendance_id' => $attendance->id,
                        'movement_date' => $dateStr,
                        'movement_type' => $movementType,
                        'hours' => -$deltaVacation,
                        'balance_before' => $before,
                        'balance_after' => (float) $balance->available_hours,
                        'reason' => $reason,
                        'notes' => $data['notes'] ?? null,
                        'created_by' => $userId,
                    ]);
                } else {
                    $refundHours = abs($deltaVacation);
                    $movement = EmployeeVacationMovement::create([
                        'vacation_balance_id' => $balance->id,
                        'employee_id' => $employee->id,
                        'attendance_id' => $attendance->id,
                        'movement_date' => $dateStr,
                        'movement_type' => EmployeeVacationMovement::TYPE_REVERSO,
                        'hours' => $refundHours,
                        'balance_before' => $before,
                        'balance_after' => (float) $balance->available_hours,
                        'reason' => "Ajuste / reverso de horas de vacaciones en asistencia ({$dateStr})",
                        'notes' => $data['notes'] ?? null,
                        'created_by' => $userId,
                    ]);
                }
            }

            $balance->refresh();
            $attendance->load(['employee', 'creator:id,name,surname']);

            return [
                'attendance' => $this->serializeAttendance($attendance),
                'balance' => $balance,
                'movement' => $movement,
                'balance_warning' => $this->buildBalanceWarning($employee, $balance),
            ];
        });
    }

    /**
     * Registra un movimiento directo en la bolsa de vacaciones (débito 2h/3h/8h/personalizado o crédito/ajuste)
     * y opcionalmente cruza las horas con la asistencia del día para evitar marcar falta injustificada.
     */
    public function recordVacationMovement(array $data, ?int $userId = null): array
    {
        return DB::transaction(function () use ($data, $userId) {
            $employee = Employee::whereNull('deleted_at')->findOrFail($data['employee_id']);
            $date = Carbon::parse($data['movement_date']);
            $dateStr = $date->format('Y-m-d');
            $periodYear = (int) ($data['period_year'] ?? $date->year);
            $direction = $data['direction'] ?? 'debit'; // 'debit' | 'credit'
            $hours = round((float) $data['hours'], 2);

            if ($hours <= 0) {
                throw ValidationException::withMessages([
                    'hours' => ['La cantidad de horas debe ser mayor a 0.'],
                ]);
            }

            $balance = $this->getOrInitializeBalance($employee, $periodYear, $userId, true);
            $before = round((float) $balance->available_hours, 2);
            $attendance = null;

            if ($direction === 'debit') {
                if (($before + 0.0001) < $hours) {
                    throw ValidationException::withMessages([
                        'hours' => [
                            sprintf(
                                'Saldo insuficiente para %s. Disponible actual: %.2fh; solicitado: %.2fh.',
                                $employee->full_name,
                                $before,
                                $hours
                            ),
                        ],
                    ]);
                }

                $balance->used_hours = round((float) $balance->used_hours + $hours, 2);
                $balance->available_hours = round((float) $balance->assigned_hours + (float) $balance->adjustment_hours - (float) $balance->used_hours, 2);
                $balance->updated_by = $userId;
                $balance->save();

                $schedule = $this->getScheduleForDate($employee->id, $date);
                $expectedHours = (float) $schedule['expected_hours'];
                $isFullDay = ($data['movement_type'] ?? null) === EmployeeVacationMovement::TYPE_DEBITO_DIA_COMPLETO
                    || ($expectedHours > 0 && $hours >= $expectedHours)
                    || $hours >= EmployeeVacationBalance::DEFAULT_DAILY_HOURS;

                $movementType = $isFullDay
                    ? EmployeeVacationMovement::TYPE_DEBITO_DIA_COMPLETO
                    : EmployeeVacationMovement::TYPE_DEBITO_PERMISO;

                // Cruce automático con la asistencia del día (por defecto true en débitos)
                $linkToAttendance = array_key_exists('link_to_attendance', $data)
                    ? (bool) $data['link_to_attendance']
                    : true;

                if ($linkToAttendance) {
                    $attendance = EmployeeAttendance::withTrashed()
                        ->where('employee_id', $employee->id)
                        ->whereDate('attendance_date', $dateStr)
                        ->first();

                    if ($attendance) {
                        if ($attendance->trashed()) {
                            $attendance->restore();
                            $attendance->worked_hours = 0.0;
                            $attendance->vacation_hours_used = 0.0;
                            $attendance->late_minutes = 0;
                        }
                        $newVacHours = round((float) $attendance->vacation_hours_used + $hours, 2);
                        $newWorked = round((float) $attendance->worked_hours, 2);
                        $attExpected = (float) ($attendance->expected_hours ?: $expectedHours);
                        $attendance->vacation_hours_used = $newVacHours;
                        $attendance->status = $this->resolveStatus($newWorked, $newVacHours, $attExpected, null);
                        $attendance->updated_by = $userId;
                        if (!empty($data['reason'])) {
                            $existingNotes = trim((string) $attendance->notes);
                            $tag = "Vacaciones ({$hours}h): " . trim($data['reason']);
                            $attendance->notes = $existingNotes ? ($existingNotes . ' | ' . $tag) : $tag;
                        }
                        $attendance->save();
                    } else {
                        $status = $this->resolveStatus(0.0, $hours, $expectedHours, $isFullDay ? EmployeeAttendance::STATUS_VACACIONES_COMPLETAS : EmployeeAttendance::STATUS_VACACIONES_PARCIALES);
                        $attendance = EmployeeAttendance::create([
                            'employee_id' => $employee->id,
                            'attendance_date' => $dateStr,
                            'expected_hours' => $expectedHours,
                            'worked_hours' => 0.00,
                            'vacation_hours_used' => $hours,
                            'late_minutes' => 0,
                            'status' => $status,
                            'notes' => !empty($data['reason']) ? ("Vacaciones ({$hours}h): " . trim($data['reason'])) : null,
                            'created_by' => $userId,
                            'updated_by' => $userId,
                        ]);
                    }
                }

                $movement = EmployeeVacationMovement::create([
                    'vacation_balance_id' => $balance->id,
                    'employee_id' => $employee->id,
                    'attendance_id' => $attendance?->id,
                    'movement_date' => $dateStr,
                    'movement_type' => $movementType,
                    'hours' => -$hours,
                    'balance_before' => $before,
                    'balance_after' => (float) $balance->available_hours,
                    'reason' => trim($data['reason']),
                    'notes' => $data['notes'] ?? null,
                    'created_by' => $userId,
                ]);
            } else {
                // Crédito / Ajuste positivo a la bolsa
                $balance->adjustment_hours = round((float) $balance->adjustment_hours + $hours, 2);
                $balance->available_hours = round((float) $balance->assigned_hours + (float) $balance->adjustment_hours - (float) $balance->used_hours, 2);
                $balance->updated_by = $userId;
                $balance->save();

                $movement = EmployeeVacationMovement::create([
                    'vacation_balance_id' => $balance->id,
                    'employee_id' => $employee->id,
                    'attendance_id' => null,
                    'movement_date' => $dateStr,
                    'movement_type' => EmployeeVacationMovement::TYPE_CREDITO_AJUSTE,
                    'hours' => $hours,
                    'balance_before' => $before,
                    'balance_after' => (float) $balance->available_hours,
                    'reason' => trim($data['reason']),
                    'notes' => $data['notes'] ?? null,
                    'created_by' => $userId,
                ]);
            }

            $balance->refresh();
            $movement->load(['employee', 'creator:id,name,surname', 'attendance']);

            return [
                'movement' => $this->serializeMovement($movement),
                'balance' => $balance,
                'attendance' => $attendance ? $this->serializeAttendance($attendance->fresh(['employee', 'creator:id,name,surname'])) : null,
                'balance_warning' => $this->buildBalanceWarning($employee, $balance),
            ];
        });
    }

    /**
     * Elimina una asistencia diaria; si tenía horas de vacaciones descontadas, las revierte atómicamente.
     */
    public function deleteAttendance(int $attendanceId, ?int $userId = null): array
    {
        return DB::transaction(function () use ($attendanceId, $userId) {
            $attendance = EmployeeAttendance::findOrFail($attendanceId);
            $employee = Employee::withTrashed()->findOrFail($attendance->employee_id);
            $revertedHours = round((float) $attendance->vacation_hours_used, 2);
            $periodYear = (int) Carbon::parse($attendance->attendance_date)->year;
            $dateStr = Carbon::parse($attendance->attendance_date)->format('Y-m-d');

            $balance = null;
            if ($revertedHours > 0) {
                $balance = $this->getOrInitializeBalance($employee, $periodYear, $userId, true);
                $before = round((float) $balance->available_hours, 2);
                $balance->used_hours = max(0, round((float) $balance->used_hours - $revertedHours, 2));
                $balance->available_hours = round((float) $balance->assigned_hours + (float) $balance->adjustment_hours - (float) $balance->used_hours, 2);
                $balance->updated_by = $userId;
                $balance->save();

                EmployeeVacationMovement::create([
                    'vacation_balance_id' => $balance->id,
                    'employee_id' => $employee->id,
                    'attendance_id' => $attendance->id,
                    'movement_date' => $dateStr,
                    'movement_type' => EmployeeVacationMovement::TYPE_REVERSO,
                    'hours' => $revertedHours,
                    'balance_before' => $before,
                    'balance_after' => (float) $balance->available_hours,
                    'reason' => "Reverso por eliminación de registro de asistencia ({$dateStr})",
                    'notes' => null,
                    'created_by' => $userId,
                ]);

                $attendance->vacation_hours_used = 0.00;
                $attendance->updated_by = $userId;
                $attendance->save();
            }

            $attendance->delete();

            return [
                'reverted_hours' => $revertedHours,
                'balance' => $balance?->fresh(),
            ];
        });
    }

    /**
     * Calcula horas trabajadas y minutos de atraso.
     */
    protected function calculateWorkedAndLate(
        string $dateStr,
        ?string $checkIn,
        ?string $lunchOut,
        ?string $lunchIn,
        ?string $checkOut,
        array $schedule,
        float $vacationHours,
        ?float $manualWorkedHours = null,
        ?int $manualLateMinutes = null
    ): array {
        $workedHours = 0.0;
        $lateMinutes = 0;

        if ($checkIn && $checkOut) {
            $inDt = Carbon::parse("{$dateStr} {$checkIn}");
            $outDt = Carbon::parse("{$dateStr} {$checkOut}");
            if ($outDt->greaterThan($inDt)) {
                $totalMinutes = $inDt->diffInMinutes($outDt);
                $lunchDeduct = 0;

                if ($lunchOut && $lunchIn) {
                    $loDt = Carbon::parse("{$dateStr} {$lunchOut}");
                    $liDt = Carbon::parse("{$dateStr} {$lunchIn}");
                    if ($liDt->greaterThan($loDt)) {
                        $lunchDeduct = $loDt->diffInMinutes($liDt);
                    }
                } elseif ($totalMinutes > 300 && !empty($schedule['lunch_minutes'])) {
                    // Si trabajó más de 5 horas corridas sin marcar almuerzo explícito, descuenta el almuerzo estándar de la jornada
                    $lunchDeduct = (int) $schedule['lunch_minutes'];
                }

                $netMinutes = max(0, $totalMinutes - $lunchDeduct);
                $workedHours = round($netMinutes / 60, 2);
            }
        } elseif ($manualWorkedHours !== null) {
            $workedHours = max(0, round($manualWorkedHours, 2));
        }

        if ($manualLateMinutes !== null) {
            $lateMinutes = max(0, $manualLateMinutes);
        } elseif ($checkIn && !empty($schedule['is_working_day']) && !empty($schedule['start_time'])) {
            $expectedIn = Carbon::parse("{$dateStr} " . $this->normalizeTime($schedule['start_time']));
            $tolerance = (int) ($schedule['late_tolerance_minutes'] ?? 0);
            $limit = $expectedIn->copy()->addMinutes($tolerance);
            $actualIn = Carbon::parse("{$dateStr} {$checkIn}");

            if ($actualIn->greaterThan($limit)) {
                $expectedHours = (float) ($schedule['expected_hours'] ?? 0);
                // Si el empleado cubrió su jornada con horas de vacaciones (permiso matutino), no se penaliza como atraso injustificado
                if ($vacationHours > 0 && ($workedHours + $vacationHours + 0.01) >= $expectedHours) {
                    $lateMinutes = 0;
                } else {
                    $lateMinutes = (int) $expectedIn->diffInMinutes($actualIn);
                }
            }
        }

        return [
            'worked_hours' => $workedHours,
            'late_minutes' => $lateMinutes,
        ];
    }

    /**
     * Determina el estado final de la jornada aplicando el cruce de horas trabajadas + vacaciones.
     */
    protected function resolveStatus(float $workedHours, float $vacationHours, float $expectedHours, ?string $requestedStatus): string
    {
        if ($vacationHours > 0) {
            if ($workedHours <= 0 && (
                $requestedStatus === EmployeeAttendance::STATUS_VACACIONES_COMPLETAS
                || ($expectedHours > 0 && ($vacationHours + 0.01) >= $expectedHours)
                || $vacationHours >= EmployeeVacationBalance::DEFAULT_DAILY_HOURS
            )) {
                return EmployeeAttendance::STATUS_VACACIONES_COMPLETAS;
            }

            return EmployeeAttendance::STATUS_VACACIONES_PARCIALES;
        }

        if ($requestedStatus && in_array($requestedStatus, EmployeeAttendance::VALID_STATUSES, true)) {
            if ($requestedStatus === EmployeeAttendance::STATUS_VACACIONES_COMPLETAS || $requestedStatus === EmployeeAttendance::STATUS_VACACIONES_PARCIALES) {
                return $workedHours > 0 ? EmployeeAttendance::STATUS_PRESENTE : EmployeeAttendance::STATUS_FALTA;
            }

            return $requestedStatus;
        }

        return $workedHours > 0 ? EmployeeAttendance::STATUS_PRESENTE : EmployeeAttendance::STATUS_FALTA;
    }

    protected function normalizeTime(string $time): string
    {
        $clean = trim($time);
        if (strlen($clean) === 5) {
            return $clean . ':00';
        }

        return $clean;
    }

    protected function buildBalanceWarning(Employee $employee, EmployeeVacationBalance $balance): ?array
    {
        if ($balance->is_depleted) {
            return [
                'level' => 'error',
                'code' => 'BALANCE_DEPLETED',
                'message' => "{$employee->full_name} ha llegado a 0.00h disponibles en su bolsa de vacaciones {$balance->period_year}.",
            ];
        }

        if ($balance->is_low_balance) {
            return [
                'level' => 'warning',
                'code' => 'BALANCE_LOW',
                'message' => "{$employee->full_name} tiene saldo bajo de vacaciones: {$balance->available_hours}h ({$balance->available_breakdown['label']}).",
            ];
        }

        return null;
    }

    public function serializeAttendance(EmployeeAttendance $attendance): array
    {
        return [
            'id' => $attendance->id,
            'employee_id' => $attendance->employee_id,
            'employee' => $attendance->relationLoaded('employee') && $attendance->employee ? [
                'id' => $attendance->employee->id,
                'full_name' => $attendance->employee->full_name,
                'identification' => $attendance->employee->identification,
                'position' => $attendance->employee->position,
            ] : null,
            'attendance_date' => $attendance->attendance_date?->format('Y-m-d'),
            'check_in' => $attendance->check_in ? substr($attendance->check_in, 0, 5) : null,
            'lunch_out' => $attendance->lunch_out ? substr($attendance->lunch_out, 0, 5) : null,
            'lunch_in' => $attendance->lunch_in ? substr($attendance->lunch_in, 0, 5) : null,
            'check_out' => $attendance->check_out ? substr($attendance->check_out, 0, 5) : null,
            'expected_hours' => (float) $attendance->expected_hours,
            'worked_hours' => (float) $attendance->worked_hours,
            'vacation_hours_used' => (float) $attendance->vacation_hours_used,
            'covered_hours' => $attendance->covered_hours,
            'is_shift_covered' => $attendance->is_shift_covered,
            'late_minutes' => (int) $attendance->late_minutes,
            'status' => $attendance->status,
            'notes' => $attendance->notes,
            'created_by_name' => $attendance->relationLoaded('creator') && $attendance->creator
                ? trim(($attendance->creator->name ?? '') . ' ' . ($attendance->creator->surname ?? ''))
                : null,
            'created_at' => $attendance->created_at?->toISOString(),
        ];
    }

    public function serializeMovement(EmployeeVacationMovement $movement): array
    {
        return [
            'id' => $movement->id,
            'vacation_balance_id' => $movement->vacation_balance_id,
            'employee_id' => $movement->employee_id,
            'employee' => $movement->relationLoaded('employee') && $movement->employee ? [
                'id' => $movement->employee->id,
                'full_name' => $movement->employee->full_name,
                'identification' => $movement->employee->identification,
                'position' => $movement->employee->position,
            ] : null,
            'attendance_id' => $movement->attendance_id,
            'attendance_date' => $movement->relationLoaded('attendance') && $movement->attendance
                ? $movement->attendance->attendance_date?->format('Y-m-d')
                : null,
            'novelty_id' => $movement->novelty_id,
            'novelty_type' => $movement->relationLoaded('novelty') && $movement->novelty
                ? $movement->novelty->novelty_type
                : null,
            'movement_date' => $movement->movement_date?->format('Y-m-d'),
            'movement_type' => $movement->movement_type,
            'hours' => (float) $movement->hours,
            'balance_before' => (float) $movement->balance_before,
            'balance_after' => (float) $movement->balance_after,
            'reason' => $movement->reason,
            'notes' => $movement->notes,
            'created_by_name' => $movement->relationLoaded('creator') && $movement->creator
                ? trim(($movement->creator->name ?? '') . ' ' . ($movement->creator->surname ?? ''))
                : null,
            'created_at' => $movement->created_at?->toISOString(),
        ];
    }

    /**
     * Registra una novedad de empleado (permiso/vacaciones por horas o rango horario, día completo,
     * enfermedad con comprobante sin descontar de las 80h, permiso sin goce, calamidad, falta o ajuste).
     * No obliga a registrar asistencia diaria; si ya existe asistencia para esa fecha, la vincula automáticamente.
     */
    public function recordNovelty(array $data, ?UploadedFile $voucherFile = null, ?int $userId = null): array
    {
        return DB::transaction(function () use ($data, $voucherFile, $userId) {
            $employee = Employee::whereNull('deleted_at')->findOrFail($data['employee_id']);
            $date = Carbon::parse($data['novelty_date']);
            $dateStr = $date->format('Y-m-d');
            $periodYear = (int) ($data['period_year'] ?? $date->year);
            $noveltyType = (string) $data['novelty_type'];
            $schedule = $this->getScheduleForDate($employee->id, $date);
            $expectedDayHours = (float) ($schedule['expected_hours'] ?? 0);

            $entryMode = $data['entry_mode'] ?? (
                $noveltyType === EmployeeNovelty::TYPE_VACACIONES_DIA_COMPLETO
                    ? EmployeeNovelty::ENTRY_MODE_FULL_DAY
                    : (!empty($data['start_time']) && !empty($data['end_time'])
                        ? EmployeeNovelty::ENTRY_MODE_TIME_RANGE
                        : EmployeeNovelty::ENTRY_MODE_HOURS)
            );

            $startTime = !empty($data['start_time']) ? $this->normalizeTime($data['start_time']) : null;
            $endTime = !empty($data['end_time']) ? $this->normalizeTime($data['end_time']) : null;
            $deductLunch = !empty($data['deduct_lunch']);

            // Calcular horas según el modo seleccionado
            if ($entryMode === EmployeeNovelty::ENTRY_MODE_TIME_RANGE) {
                if (!$startTime || !$endTime) {
                    throw ValidationException::withMessages([
                        'start_time' => ['Debes indicar la hora de salida y la hora de regreso para el rango horario.'],
                    ]);
                }
                $hours = $this->calculateRangeHours($dateStr, $startTime, $endTime, $deductLunch ? (int) ($schedule['lunch_minutes'] ?? 0) : 0);
                if ($hours <= 0) {
                    throw ValidationException::withMessages([
                        'end_time' => ['La hora de regreso debe ser posterior a la hora de salida.'],
                    ]);
                }
            } elseif ($entryMode === EmployeeNovelty::ENTRY_MODE_FULL_DAY || $noveltyType === EmployeeNovelty::TYPE_VACACIONES_DIA_COMPLETO) {
                $entryMode = EmployeeNovelty::ENTRY_MODE_FULL_DAY;
                $requestedHours = isset($data['hours']) && $data['hours'] !== '' && $data['hours'] !== null
                    ? round((float) $data['hours'], 2)
                    : 0.0;
                $hours = $requestedHours > 0
                    ? $requestedHours
                    : ($expectedDayHours > 0 ? $expectedDayHours : EmployeeVacationBalance::DEFAULT_DAILY_HOURS);
                $startTime = null;
                $endTime = null;
            } else {
                $hours = round((float) ($data['hours'] ?? 0), 2);
                if ($hours <= 0) {
                    throw ValidationException::withMessages([
                        'hours' => ['Ingresa una cantidad de horas mayor a 0.'],
                    ]);
                }
                $startTime = null;
                $endTime = null;
            }

            $deductsVacation = EmployeeNovelty::deductsVacationByType($noveltyType);
            $creditsVacation = EmployeeNovelty::creditsVacationByType($noveltyType);

            $hasVoucher = !empty($data['has_voucher']) || ($voucherFile !== null);
            $voucherReference = !empty($data['voucher_reference']) ? trim((string) $data['voucher_reference']) : null;
            $voucherPath = null;
            $voucherOriginalName = null;

            if ($voucherFile) {
                $ext = strtolower($voucherFile->getClientOriginalExtension() ?: 'bin');
                $safeBase = Str::slug(pathinfo($voucherFile->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'comprobante';
                $folder = sprintf('employee-novelties/%04d/%02d', $date->year, $date->month);
                $filename = sprintf('%s_%d_%s.%s', $date->format('Ymd'), $employee->id, substr($safeBase, 0, 40) . '_' . Str::random(6), $ext);
                $voucherPath = $voucherFile->storeAs($folder, $filename, 'public');
                $voucherOriginalName = $voucherFile->getClientOriginalName();
            }

            // Bloquear y validar bolsa si esta novedad afecta vacaciones
            $balance = $this->getOrInitializeBalance($employee, $periodYear, $userId, $deductsVacation || $creditsVacation);
            $before = round((float) $balance->available_hours, 2);

            if ($deductsVacation && ($before + 0.0001) < $hours) {
                if ($voucherPath && Storage::disk('public')->exists($voucherPath)) {
                    Storage::disk('public')->delete($voucherPath);
                }
                throw ValidationException::withMessages([
                    'hours' => [
                        sprintf(
                            'Saldo insuficiente para %s. Disponible actual: %.2fh; solicitado: %.2fh.',
                            $employee->full_name,
                            $before,
                            $hours
                        ),
                    ],
                ]);
            }

            // Escalabilidad: si YA existe asistencia diaria para esa fecha (sin obligarla), enlazarla
            $existingAttendance = EmployeeAttendance::where('employee_id', $employee->id)
                ->whereDate('attendance_date', $dateStr)
                ->first();

            $novelty = EmployeeNovelty::create([
                'employee_id' => $employee->id,
                'attendance_id' => $existingAttendance?->id,
                'vacation_movement_id' => null,
                'novelty_date' => $dateStr,
                'period_year' => $periodYear,
                'novelty_type' => $noveltyType,
                'entry_mode' => $entryMode,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'hours' => $hours,
                'deducts_vacation' => $deductsVacation,
                'has_voucher' => $hasVoucher,
                'voucher_reference' => $voucherReference,
                'voucher_path' => $voucherPath,
                'voucher_original_name' => $voucherOriginalName,
                'reason' => trim((string) $data['reason']),
                'notes' => !empty($data['notes']) ? trim((string) $data['notes']) : null,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            $movement = null;
            if ($deductsVacation) {
                $balance->used_hours = round((float) $balance->used_hours + $hours, 2);
                $balance->available_hours = round((float) $balance->assigned_hours + (float) $balance->adjustment_hours - (float) $balance->used_hours, 2);
                $balance->updated_by = $userId;
                $balance->save();

                $movementType = $noveltyType === EmployeeNovelty::TYPE_VACACIONES_DIA_COMPLETO
                    ? EmployeeVacationMovement::TYPE_DEBITO_DIA_COMPLETO
                    : EmployeeVacationMovement::TYPE_DEBITO_PERMISO;

                $rangeInfo = ($startTime && $endTime) ? (' [' . substr($startTime, 0, 5) . '–' . substr($endTime, 0, 5) . ']') : '';

                $movement = EmployeeVacationMovement::create([
                    'vacation_balance_id' => $balance->id,
                    'employee_id' => $employee->id,
                    'attendance_id' => $existingAttendance?->id,
                    'novelty_id' => $novelty->id,
                    'movement_date' => $dateStr,
                    'movement_type' => $movementType,
                    'hours' => -$hours,
                    'balance_before' => $before,
                    'balance_after' => (float) $balance->available_hours,
                    'reason' => trim((string) $data['reason']) . $rangeInfo,
                    'notes' => $novelty->notes,
                    'created_by' => $userId,
                ]);

                $novelty->vacation_movement_id = $movement->id;
                $novelty->save();

                if ($existingAttendance) {
                    $newVac = round((float) $existingAttendance->vacation_hours_used + $hours, 2);
                    $existingAttendance->vacation_hours_used = $newVac;
                    $existingAttendance->status = $this->resolveStatus((float) $existingAttendance->worked_hours, $newVac, (float) $existingAttendance->expected_hours, null);
                    $existingAttendance->updated_by = $userId;
                    $existingAttendance->save();
                }
            } elseif ($creditsVacation) {
                $balance->adjustment_hours = round((float) $balance->adjustment_hours + $hours, 2);
                $balance->available_hours = round((float) $balance->assigned_hours + (float) $balance->adjustment_hours - (float) $balance->used_hours, 2);
                $balance->updated_by = $userId;
                $balance->save();

                $movement = EmployeeVacationMovement::create([
                    'vacation_balance_id' => $balance->id,
                    'employee_id' => $employee->id,
                    'attendance_id' => null,
                    'novelty_id' => $novelty->id,
                    'movement_date' => $dateStr,
                    'movement_type' => EmployeeVacationMovement::TYPE_CREDITO_AJUSTE,
                    'hours' => $hours,
                    'balance_before' => $before,
                    'balance_after' => (float) $balance->available_hours,
                    'reason' => trim((string) $data['reason']),
                    'notes' => $novelty->notes,
                    'created_by' => $userId,
                ]);

                $novelty->vacation_movement_id = $movement->id;
                $novelty->save();
            }

            $balance->refresh();
            $novelty->load(['employee', 'creator:id,name,surname', 'attendance']);

            return [
                'novelty' => $this->serializeNovelty($novelty),
                'balance' => $balance,
                'movement' => $movement ? $this->serializeMovement($movement->load(['employee', 'creator:id,name,surname', 'attendance', 'novelty'])) : null,
                'balance_warning' => $deductsVacation ? $this->buildBalanceWarning($employee, $balance) : null,
            ];
        });
    }

    /**
     * Elimina una novedad; si descontó o acreditó horas en la bolsa de vacaciones, revierte atómicamente en el Kardex.
     */
    public function deleteNovelty(int $noveltyId, ?int $userId = null): array
    {
        return DB::transaction(function () use ($noveltyId, $userId) {
            $novelty = EmployeeNovelty::findOrFail($noveltyId);
            $employee = Employee::withTrashed()->findOrFail($novelty->employee_id);
            $hours = round((float) $novelty->hours, 2);
            $dateStr = $novelty->novelty_date?->format('Y-m-d') ?? now('America/Guayaquil')->format('Y-m-d');
            $revertedHours = 0.0;
            $balance = null;

            if ($novelty->deducts_vacation && $hours > 0) {
                $balance = $this->getOrInitializeBalance($employee, (int) $novelty->period_year, $userId, true);
                $before = round((float) $balance->available_hours, 2);
                $balance->used_hours = max(0, round((float) $balance->used_hours - $hours, 2));
                $balance->available_hours = round((float) $balance->assigned_hours + (float) $balance->adjustment_hours - (float) $balance->used_hours, 2);
                $balance->updated_by = $userId;
                $balance->save();

                EmployeeVacationMovement::create([
                    'vacation_balance_id' => $balance->id,
                    'employee_id' => $employee->id,
                    'attendance_id' => $novelty->attendance_id,
                    'novelty_id' => $novelty->id,
                    'movement_date' => $dateStr,
                    'movement_type' => EmployeeVacationMovement::TYPE_REVERSO,
                    'hours' => $hours,
                    'balance_before' => $before,
                    'balance_after' => (float) $balance->available_hours,
                    'reason' => "Reverso por eliminación de novedad: {$novelty->reason}",
                    'notes' => null,
                    'created_by' => $userId,
                ]);

                if ($novelty->attendance_id) {
                    $att = EmployeeAttendance::find($novelty->attendance_id);
                    if ($att) {
                        $newVac = max(0, round((float) $att->vacation_hours_used - $hours, 2));
                        $att->vacation_hours_used = $newVac;
                        $att->status = $this->resolveStatus((float) $att->worked_hours, $newVac, (float) $att->expected_hours, null);
                        $att->updated_by = $userId;
                        $att->save();
                    }
                }

                $revertedHours = $hours;
            } elseif (EmployeeNovelty::creditsVacationByType($novelty->novelty_type) && $hours > 0) {
                $balance = $this->getOrInitializeBalance($employee, (int) $novelty->period_year, $userId, true);
                $before = round((float) $balance->available_hours, 2);
                if (($before + 0.0001) < $hours) {
                    throw ValidationException::withMessages([
                        'novelty' => ['No se puede eliminar este crédito de vacaciones porque parte de esas horas ya fueron consumidas.'],
                    ]);
                }

                $balance->adjustment_hours = round((float) $balance->adjustment_hours - $hours, 2);
                $balance->available_hours = round((float) $balance->assigned_hours + (float) $balance->adjustment_hours - (float) $balance->used_hours, 2);
                $balance->updated_by = $userId;
                $balance->save();

                EmployeeVacationMovement::create([
                    'vacation_balance_id' => $balance->id,
                    'employee_id' => $employee->id,
                    'attendance_id' => null,
                    'novelty_id' => $novelty->id,
                    'movement_date' => $dateStr,
                    'movement_type' => EmployeeVacationMovement::TYPE_REVERSO,
                    'hours' => -$hours,
                    'balance_before' => $before,
                    'balance_after' => (float) $balance->available_hours,
                    'reason' => "Reverso por eliminación de crédito: {$novelty->reason}",
                    'notes' => null,
                    'created_by' => $userId,
                ]);

                $revertedHours = -$hours;
            }

            if ($novelty->voucher_path && Storage::disk('public')->exists($novelty->voucher_path)) {
                Storage::disk('public')->delete($novelty->voucher_path);
            }

            $novelty->updated_by = $userId;
            $novelty->save();
            $novelty->delete();

            return [
                'reverted_hours' => $revertedHours,
                'balance' => $balance?->fresh(),
            ];
        });
    }

    /**
     * Calcula las horas exactas de un rango horario (ej. 08:00 a 10:00 => 2.00h).
     */
    public function calculateRangeHours(string $dateStr, string $startTime, string $endTime, int $lunchMinutes = 0): float
    {
        $startDt = Carbon::parse("{$dateStr} {$startTime}");
        $endDt = Carbon::parse("{$dateStr} {$endTime}");
        if (!$endDt->greaterThan($startDt)) {
            return 0.0;
        }
        $totalMinutes = $startDt->diffInMinutes($endDt);
        $deduct = ($lunchMinutes > 0 && $totalMinutes > 300) ? $lunchMinutes : 0;

        return round(max(0, $totalMinutes - $deduct) / 60, 2);
    }

    public function serializeNovelty(EmployeeNovelty $novelty): array
    {
        $hasFile = !empty($novelty->voucher_path) && Storage::disk('public')->exists($novelty->voucher_path);

        return [
            'id' => $novelty->id,
            'employee_id' => $novelty->employee_id,
            'employee' => $novelty->relationLoaded('employee') && $novelty->employee ? [
                'id' => $novelty->employee->id,
                'full_name' => $novelty->employee->full_name,
                'identification' => $novelty->employee->identification,
                'position' => $novelty->employee->position,
            ] : null,
            'attendance_id' => $novelty->attendance_id,
            'vacation_movement_id' => $novelty->vacation_movement_id,
            'novelty_date' => $novelty->novelty_date?->format('Y-m-d'),
            'period_year' => (int) $novelty->period_year,
            'novelty_type' => $novelty->novelty_type,
            'entry_mode' => $novelty->entry_mode,
            'start_time' => $novelty->start_time ? substr($novelty->start_time, 0, 5) : null,
            'end_time' => $novelty->end_time ? substr($novelty->end_time, 0, 5) : null,
            'hours' => (float) $novelty->hours,
            'deducts_vacation' => (bool) $novelty->deducts_vacation,
            'credits_vacation' => EmployeeNovelty::creditsVacationByType($novelty->novelty_type),
            'has_voucher' => (bool) $novelty->has_voucher,
            'voucher_reference' => $novelty->voucher_reference,
            'has_voucher_file' => $hasFile,
            'voucher_original_name' => $novelty->voucher_original_name,
            'reason' => $novelty->reason,
            'notes' => $novelty->notes,
            'created_by_name' => $novelty->relationLoaded('creator') && $novelty->creator
                ? trim(($novelty->creator->name ?? '') . ' ' . ($novelty->creator->surname ?? ''))
                : null,
            'created_at' => $novelty->created_at?->toISOString(),
        ];
    }
}
