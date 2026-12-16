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

        $pendingVoucherNovelties = EmployeeNovelty::with(['employee'])
            ->where('period_year', $periodYear)
            ->whereIn('employee_id', $employees->pluck('id'))
            ->whereIn('novelty_type', [
                EmployeeNovelty::TYPE_ENFERMEDAD_COMPROBANTE,
                EmployeeNovelty::TYPE_CALAMIDAD_JUSTIFICADA,
            ])
            ->where(function ($q) {
                $q->where('has_voucher', false)
                    ->orWhereNull('voucher_path')
                    ->orWhere('voucher_path', '');
            })
            ->orderByDesc('novelty_date')
            ->orderByDesc('id')
            ->get()
            ->map(function (EmployeeNovelty $n) use ($balances, $today) {
                $deadlineMeta = $this->computeVoucherDeadlineMeta($n, $today);
                $empBalance = $balances->get($n->employee_id);

                return [
                    'id' => $n->id,
                    'employee_id' => $n->employee_id,
                    'employee_name' => $n->employee?->full_name ?? 'Empleado',
                    'employee_position' => $n->employee?->position ?? '',
                    'novelty_date' => $n->novelty_date?->format('Y-m-d'),
                    'novelty_type' => $n->novelty_type,
                    'entry_mode' => $n->entry_mode,
                    'hours' => (float) $n->hours,
                    'reason' => $n->reason,
                    'notes' => $n->notes,
                    'has_voucher' => (bool) $n->has_voucher,
                    'voucher_reference' => $n->voucher_reference,
                    'has_voucher_file' => false,
                    'employee_available_hours' => $empBalance ? (float) $empBalance->available_hours : 80.0,
                    'voucher_due_date' => $deadlineMeta['voucher_due_date'],
                    'is_voucher_pending' => $deadlineMeta['is_voucher_pending'],
                    'is_voucher_overdue' => $deadlineMeta['is_voucher_overdue'],
                    'voucher_days_remaining' => $deadlineMeta['voucher_days_remaining'],
                    'voucher_deadline_label' => $deadlineMeta['voucher_deadline_label'],
                    'can_convert_overdue' => $deadlineMeta['can_convert_overdue'],
                ];
            })
            ->values()
            ->all();

        $overdueVouchersCount = collect($pendingVoucherNovelties)->where('is_voucher_overdue', true)->count();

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
                'pending_vouchers_count' => count($pendingVoucherNovelties),
                'overdue_vouchers_count' => $overdueVouchersCount,
            ],
            'alerts' => [
                'depleted_employees' => $depletedEmployees,
                'low_balance_employees' => $lowBalanceEmployees,
                'pending_voucher_novelties' => $pendingVoucherNovelties,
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

            // Si el usuario eligió explícitamente "vacaciones_completas" sin indicar horas, usar jornada esperada
            if ($requestedStatus === EmployeeAttendance::STATUS_VACACIONES_COMPLETAS && $vacationHours <= 0) {
                $vacationHours = $expectedHours;
            }

            // Buscar registro previo (incluyendo soft-deleted para respetar unique(employee_id, attendance_date))
            $existingAttendanceRow = EmployeeAttendance::withTrashed()
                ->where('employee_id', $employee->id)
                ->whereDate('attendance_date', $dateStr)
                ->first();

            // Validar tope máximo diario cuando se aplican horas de vacaciones en la asistencia
            if ($vacationHours > 0) {
                $this->assertDailyHoursWithinScheduleCap(
                    $employee,
                    $dateStr,
                    $vacationHours,
                    $requestedStatus === EmployeeAttendance::STATUS_VACACIONES_COMPLETAS,
                    $existingAttendanceRow && !$existingAttendanceRow->trashed() ? $existingAttendanceRow->id : null,
                    null
                );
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

            $attendance = $existingAttendanceRow;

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
                $schedule = $this->getScheduleForDate($employee->id, $date);
                $expectedHours = (float) $schedule['expected_hours'];
                $isFullDay = ($data['movement_type'] ?? null) === EmployeeVacationMovement::TYPE_DEBITO_DIA_COMPLETO
                    || ($expectedHours > 0 && $hours >= $expectedHours);

                // Validar tope máximo acumulado por fecha según work_schedules
                $this->assertDailyHoursWithinScheduleCap(
                    $employee,
                    $dateStr,
                    $hours,
                    $isFullDay,
                    null,
                    null
                );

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
                    : $expectedDayHours;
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

            // Validar tope máximo diario según work_schedules para toda novedad operativa (no aplica a créditos/ajustes +)
            if (!$creditsVacation) {
                $isFullDayRequest = $noveltyType === EmployeeNovelty::TYPE_VACACIONES_DIA_COMPLETO
                    || $entryMode === EmployeeNovelty::ENTRY_MODE_FULL_DAY;
                $this->assertDailyHoursWithinScheduleCap(
                    $employee,
                    $dateStr,
                    $hours,
                    $isFullDayRequest,
                    null,
                    null
                );
            }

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

            $requiresVoucherDeadline = in_array($noveltyType, [
                EmployeeNovelty::TYPE_ENFERMEDAD_COMPROBANTE,
                EmployeeNovelty::TYPE_CALAMIDAD_JUSTIFICADA,
            ], true) && !$voucherPath;

            $voucherDueDate = $requiresVoucherDeadline
                ? $this->calculateWorkingDaysDueDate($employee->id, $date, 2)->format('Y-m-d')
                : null;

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
                'voucher_due_date' => $voucherDueDate,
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
     * Adjunta o actualiza el comprobante/certificado (PDF o imagen) y referencia de una novedad existente,
     * sin alterar la bolsa de vacaciones ni tocar compras, inventario o finanzas.
     */
    public function updateNoveltyVoucher(int $noveltyId, array $data, ?UploadedFile $voucherFile = null, ?int $userId = null): array
    {
        return DB::transaction(function () use ($noveltyId, $data, $voucherFile, $userId) {
            $novelty = EmployeeNovelty::findOrFail($noveltyId);
            $date = $novelty->novelty_date ? Carbon::parse($novelty->novelty_date) : now('America/Guayaquil');

            if ($voucherFile) {
                if ($novelty->voucher_path && Storage::disk('public')->exists($novelty->voucher_path)) {
                    Storage::disk('public')->delete($novelty->voucher_path);
                }

                $ext = strtolower($voucherFile->getClientOriginalExtension() ?: 'bin');
                $safeBase = Str::slug(pathinfo($voucherFile->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'comprobante';
                $folder = sprintf('employee-novelties/%04d/%02d', $date->year, $date->month);
                $filename = sprintf('%s_%d_%s.%s', $date->format('Ymd'), $novelty->employee_id, substr($safeBase, 0, 40) . '_' . Str::random(6), $ext);
                $novelty->voucher_path = $voucherFile->storeAs($folder, $filename, 'public');
                $novelty->voucher_original_name = $voucherFile->getClientOriginalName();
                $novelty->has_voucher = true;
            } elseif (array_key_exists('has_voucher', $data)) {
                $novelty->has_voucher = (bool) $data['has_voucher'];
            }

            if (array_key_exists('voucher_reference', $data)) {
                $ref = trim((string) ($data['voucher_reference'] ?? ''));
                $novelty->voucher_reference = $ref !== '' ? $ref : null;
            }

            if (array_key_exists('notes', $data)) {
                $notes = trim((string) ($data['notes'] ?? ''));
                $novelty->notes = $notes !== '' ? $notes : null;
            }

            $novelty->updated_by = $userId;
            $novelty->save();
            $novelty->load(['employee', 'creator:id,name,surname', 'attendance']);

            return [
                'novelty' => $this->serializeNovelty($novelty),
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
        $deadlineMeta = $this->computeVoucherDeadlineMeta($novelty, null, $hasFile);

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
            'original_novelty_type' => $novelty->original_novelty_type,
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
            'voucher_due_date' => $deadlineMeta['voucher_due_date'],
            'is_voucher_pending' => $deadlineMeta['is_voucher_pending'],
            'is_voucher_overdue' => $deadlineMeta['is_voucher_overdue'],
            'voucher_days_remaining' => $deadlineMeta['voucher_days_remaining'],
            'voucher_deadline_label' => $deadlineMeta['voucher_deadline_label'],
            'can_convert_overdue' => $deadlineMeta['can_convert_overdue'],
            'converted_to_vacation_at' => $novelty->converted_to_vacation_at?->toISOString(),
            'reason' => $novelty->reason,
            'notes' => $novelty->notes,
            'created_by_name' => $novelty->relationLoaded('creator') && $novelty->creator
                ? trim(($novelty->creator->name ?? '') . ' ' . ($novelty->creator->surname ?? ''))
                : null,
            'created_at' => $novelty->created_at?->toISOString(),
        ];
    }

    /**
     * Calcula la disponibilidad diaria de horas para un empleado y fecha según work_schedules,
     * sumando novedades activas y horas de vacaciones en asistencia sin duplicar registros vinculados.
     */
    public function getDailyAvailability(
        int $employeeId,
        string $dateStr,
        ?int $excludeAttendanceId = null,
        ?int $excludeNoveltyId = null
    ): array {
        $date = Carbon::parse($dateStr);
        $formattedDate = $date->format('Y-m-d');
        $schedule = $this->getScheduleForDate($employeeId, $date);
        $isWorkingDay = (bool) ($schedule['is_working_day'] ?? false);
        $expectedHours = $isWorkingDay ? round((float) ($schedule['expected_hours'] ?? 0), 2) : 0.00;

        $noveltiesQuery = EmployeeNovelty::where('employee_id', $employeeId)
            ->whereDate('novelty_date', $formattedDate)
            ->where('novelty_type', '!=', EmployeeNovelty::TYPE_CREDITO_AJUSTE_VACACIONES);

        if ($excludeNoveltyId) {
            $noveltiesQuery->where('id', '!=', $excludeNoveltyId);
        }

        $novelties = $noveltiesQuery->orderBy('id')->get();
        $noveltiesHours = round((float) $novelties->sum('hours'), 2);

        // Horas de vacaciones que ya vienen vinculadas a una asistencia para no duplicarlas
        $linkedAttendanceVacHours = round((float) $novelties
            ->filter(fn (EmployeeNovelty $n) => $n->deducts_vacation && !empty($n->attendance_id))
            ->sum('hours'), 2);

        if ($excludeNoveltyId) {
            $excludedNov = EmployeeNovelty::find($excludeNoveltyId);
            if ($excludedNov && $excludedNov->deducts_vacation && !empty($excludedNov->attendance_id)) {
                $linkedAttendanceVacHours = round($linkedAttendanceVacHours + (float) $excludedNov->hours, 2);
            }
        }

        $attendanceQuery = EmployeeAttendance::where('employee_id', $employeeId)
            ->whereDate('attendance_date', $formattedDate);

        if ($excludeAttendanceId) {
            $attendanceQuery->where('id', '!=', $excludeAttendanceId);
        }

        $attendance = $attendanceQuery->first();
        $unlinkedAttVacHours = 0.0;
        if ($attendance && (float) $attendance->vacation_hours_used > 0) {
            $unlinkedAttVacHours = max(0.0, round((float) $attendance->vacation_hours_used - $linkedAttendanceVacHours, 2));
        }

        $registeredHours = round($noveltiesHours + $unlinkedAttVacHours, 2);
        $remainingHours = $isWorkingDay && $expectedHours > 0
            ? max(0.0, round($expectedHours - $registeredHours, 2))
            : 0.0;

        $existingItems = $novelties->map(fn (EmployeeNovelty $n) => [
            'id' => $n->id,
            'novelty_type' => $n->novelty_type,
            'entry_mode' => $n->entry_mode,
            'start_time' => $n->start_time ? substr($n->start_time, 0, 5) : null,
            'end_time' => $n->end_time ? substr($n->end_time, 0, 5) : null,
            'hours' => (float) $n->hours,
            'reason' => $n->reason,
        ])->values()->all();

        if ($unlinkedAttVacHours > 0 && $attendance) {
            $existingItems[] = [
                'id' => null,
                'attendance_id' => $attendance->id,
                'novelty_type' => 'asistencia_vacaciones',
                'entry_mode' => 'hours',
                'start_time' => null,
                'end_time' => null,
                'hours' => $unlinkedAttVacHours,
                'reason' => 'Horas de vacaciones registradas en asistencia diaria',
            ];
        }

        return [
            'employee_id' => $employeeId,
            'date' => $formattedDate,
            'day_name' => $schedule['day_name'] ?? '',
            'is_working_day' => $isWorkingDay,
            'expected_hours' => $expectedHours,
            'registered_hours' => $registeredHours,
            'remaining_hours' => $remainingHours,
            'novelties_count' => $novelties->count() + ($unlinkedAttVacHours > 0 ? 1 : 0),
            'can_register_full_day' => $isWorkingDay && $expectedHours > 0 && $registeredHours <= 0.0001 && $novelties->isEmpty(),
            'existing_records' => $existingItems,
        ];
    }

    /**
     * Valida estrictamente que no se exceda la jornada máxima del día según work_schedules,
     * que no se registre día completo si ya existen horas previas y que no se registre en días no laborables.
     */
    protected function assertDailyHoursWithinScheduleCap(
        Employee $employee,
        string $dateStr,
        float $newHours,
        bool $isFullDayRequest = false,
        ?int $excludeAttendanceId = null,
        ?int $excludeNoveltyId = null
    ): void {
        $availability = $this->getDailyAvailability($employee->id, $dateStr, $excludeAttendanceId, $excludeNoveltyId);
        $expected = (float) $availability['expected_hours'];
        $registered = (float) $availability['registered_hours'];
        $remaining = (float) $availability['remaining_hours'];
        $dayName = $availability['day_name'] ?: 'Este día';

        if (!$availability['is_working_day'] || $expected <= 0) {
            throw ValidationException::withMessages([
                'novelty_date' => [
                    "{$dayName} ({$dateStr}) es un día no laborable (0h esperadas); no se pueden registrar novedades ni permisos en esa fecha.",
                ],
            ]);
        }

        if ($newHours <= 0) {
            throw ValidationException::withMessages([
                'hours' => ['La cantidad de horas debe ser mayor a 0.'],
            ]);
        }

        if ($isFullDayRequest && ($registered > 0.0001 || $availability['novelties_count'] > 0)) {
            $regTxt = $this->formatHoursShort($registered);
            $remTxt = $this->formatHoursShort($remaining);
            $msg = $remaining > 0
                ? "No se puede registrar día completo el {$dateStr}: {$employee->full_name} ya tiene {$regTxt} registradas en esa fecha; solo puede registrar hasta {$remTxt} adicionales."
                : "No se puede registrar día completo el {$dateStr}: {$employee->full_name} ya completó las {$this->formatHoursShort($expected)} permitidas en esa fecha.";

            throw ValidationException::withMessages([
                'hours' => [$msg],
            ]);
        }

        if (($registered + $newHours) > ($expected + 0.0001)) {
            $expTxt = $this->formatHoursShort($expected);
            $regTxt = $this->formatHoursShort($registered);
            $remTxt = $this->formatHoursShort($remaining);
            $newTxt = $this->formatHoursShort($newHours);

            if ($registered <= 0.0001) {
                $msg = "La jornada máxima de {$dayName} ({$dateStr}) es de {$expTxt}; no se pueden registrar {$newTxt} en esa fecha.";
            } elseif ($remaining <= 0.0001) {
                $msg = "{$employee->full_name} ya tiene {$regTxt} registradas el {$dateStr} (jornada máxima {$expTxt}); no puede registrar más horas en esa fecha.";
            } else {
                $msg = "{$employee->full_name} ya tiene {$regTxt} registradas el {$dateStr}; solo puede registrar hasta {$remTxt} adicionales en esa fecha (jornada máxima: {$expTxt}).";
            }

            throw ValidationException::withMessages([
                'hours' => [$msg],
            ]);
        }
    }

    protected function formatHoursShort(float $hours): string
    {
        $rounded = round($hours, 2);
        $num = fmod($rounded, 1.0) === 0.0
            ? (string) (int) $rounded
            : rtrim(rtrim(number_format($rounded, 2, '.', ''), '0'), '.');

        return "{$num}h";
    }

    /**
     * Suma N días laborables a una fecha base usando work_schedules (omitiendo días no laborables como domingo).
     */
    public function calculateWorkingDaysDueDate(int $employeeId, Carbon $baseDate, int $workingDays = 2): Carbon
    {
        $weekly = $this->getWeeklySchedules($employeeId)->keyBy('day_of_week');
        $cursor = $baseDate->copy()->startOfDay();
        $added = 0;
        $safety = 0;

        while ($added < $workingDays && $safety < 31) {
            $cursor->addDay();
            $safety++;
            $sch = $weekly->get((int) $cursor->dayOfWeekIso);
            $isWorking = $sch ? ((bool) $sch['is_working_day'] && (float) $sch['expected_hours'] > 0) : ($cursor->dayOfWeekIso <= 6);
            if ($isWorking) {
                $added++;
            }
        }

        return $cursor;
    }

    /**
     * Calcula el estado del plazo de 2 días laborables para entrega de certificado médico / comprobante.
     */
    public function computeVoucherDeadlineMeta(EmployeeNovelty $novelty, ?string $referenceDate = null, ?bool $hasFileOverride = null): array
    {
        $requiresVoucher = in_array($novelty->novelty_type, [
            EmployeeNovelty::TYPE_ENFERMEDAD_COMPROBANTE,
            EmployeeNovelty::TYPE_CALAMIDAD_JUSTIFICADA,
        ], true);

        $hasFile = $hasFileOverride !== null
            ? $hasFileOverride
            : (!empty($novelty->voucher_path) && Storage::disk('public')->exists($novelty->voucher_path));

        $dueDate = $novelty->voucher_due_date ? Carbon::parse($novelty->voucher_due_date)->startOfDay() : null;
        if (!$dueDate && $requiresVoucher && !$hasFile && $novelty->novelty_date) {
            $dueDate = $this->calculateWorkingDaysDueDate($novelty->employee_id, Carbon::parse($novelty->novelty_date), 2);
        }

        $isPending = $requiresVoucher && !$hasFile;
        $today = $referenceDate
            ? Carbon::parse($referenceDate)->startOfDay()
            : now('America/Guayaquil')->startOfDay();

        $isOverdue = false;
        $daysRemaining = null;
        $label = null;

        if ($isPending && $dueDate) {
            if ($today->greaterThan($dueDate)) {
                $isOverdue = true;
                $overdueDays = (int) $dueDate->diffInDays($today);
                $daysRemaining = -$overdueDays;
                $label = $overdueDays === 1 ? 'Vencido hace 1 día' : "Vencido hace {$overdueDays} días";
            } elseif ($today->equalTo($dueDate)) {
                $daysRemaining = 0;
                $label = 'Vence hoy';
            } else {
                // Contar días laborables restantes hasta la fecha límite
                $weekly = $this->getWeeklySchedules($novelty->employee_id)->keyBy('day_of_week');
                $cursor = $today->copy();
                $workingLeft = 0;
                while ($cursor->lessThan($dueDate)) {
                    $cursor->addDay();
                    $sch = $weekly->get((int) $cursor->dayOfWeekIso);
                    if ($sch ? ((bool) $sch['is_working_day'] && (float) $sch['expected_hours'] > 0) : ($cursor->dayOfWeekIso <= 6)) {
                        $workingLeft++;
                    }
                }
                $daysRemaining = $workingLeft;
                $label = $workingLeft === 1 ? 'Falta 1 día lab.' : "Faltan {$workingLeft} días lab.";
            }
        }

        return [
            'voucher_due_date' => $dueDate?->format('Y-m-d'),
            'is_voucher_pending' => $isPending,
            'is_voucher_overdue' => $isOverdue,
            'voucher_days_remaining' => $daysRemaining,
            'voucher_deadline_label' => $label,
            'can_convert_overdue' => $isOverdue
                && $novelty->novelty_type === EmployeeNovelty::TYPE_ENFERMEDAD_COMPROBANTE
                && !$novelty->deducts_vacation,
        ];
    }

    /**
     * Edita una novedad existente (fecha, tipo, rango horario / horas, motivo, observaciones y comprobante)
     * recalculando atómicamente la diferencia en employee_vacation_balances y registrando en el Kardex.
     */
    public function updateNovelty(int $noveltyId, array $data, ?UploadedFile $voucherFile = null, ?int $userId = null): array
    {
        return DB::transaction(function () use ($noveltyId, $data, $voucherFile, $userId) {
            $novelty = EmployeeNovelty::findOrFail($noveltyId);
            $employee = Employee::whereNull('deleted_at')->findOrFail($novelty->employee_id);

            $oldDateStr = $novelty->novelty_date?->format('Y-m-d') ?? now('America/Guayaquil')->format('Y-m-d');
            $oldPeriodYear = (int) $novelty->period_year;
            $oldHours = round((float) $novelty->hours, 2);
            $oldDeducts = (bool) $novelty->deducts_vacation;
            $oldCredits = EmployeeNovelty::creditsVacationByType($novelty->novelty_type);
            $oldSignedImpact = $oldDeducts ? -$oldHours : ($oldCredits ? $oldHours : 0.0);

            $date = isset($data['novelty_date']) ? Carbon::parse($data['novelty_date']) : Carbon::parse($oldDateStr);
            $dateStr = $date->format('Y-m-d');
            $periodYear = (int) ($data['period_year'] ?? $date->year);
            $noveltyType = (string) ($data['novelty_type'] ?? $novelty->novelty_type);

            $schedule = $this->getScheduleForDate($employee->id, $date);
            $expectedDayHours = (float) ($schedule['expected_hours'] ?? 0);

            $entryMode = $data['entry_mode'] ?? $novelty->entry_mode ?? EmployeeNovelty::ENTRY_MODE_HOURS;
            $startTime = array_key_exists('start_time', $data)
                ? (!empty($data['start_time']) ? $this->normalizeTime($data['start_time']) : null)
                : $novelty->start_time;
            $endTime = array_key_exists('end_time', $data)
                ? (!empty($data['end_time']) ? $this->normalizeTime($data['end_time']) : null)
                : $novelty->end_time;
            $deductLunch = !empty($data['deduct_lunch']);

            if ($noveltyType === EmployeeNovelty::TYPE_VACACIONES_DIA_COMPLETO || $entryMode === EmployeeNovelty::ENTRY_MODE_FULL_DAY) {
                $entryMode = EmployeeNovelty::ENTRY_MODE_FULL_DAY;
                $requestedHours = isset($data['hours']) && $data['hours'] !== '' && $data['hours'] !== null
                    ? round((float) $data['hours'], 2)
                    : 0.0;
                $newHours = $requestedHours > 0 ? $requestedHours : $expectedDayHours;
                $startTime = null;
                $endTime = null;
            } elseif ($entryMode === EmployeeNovelty::ENTRY_MODE_TIME_RANGE) {
                if (!$startTime || !$endTime) {
                    throw ValidationException::withMessages([
                        'start_time' => ['Debes indicar la hora de salida y la hora de regreso para el rango horario.'],
                    ]);
                }
                $newHours = $this->calculateRangeHours($dateStr, $startTime, $endTime, $deductLunch ? (int) ($schedule['lunch_minutes'] ?? 0) : 0);
                if ($newHours <= 0) {
                    throw ValidationException::withMessages([
                        'end_time' => ['La hora de regreso debe ser posterior a la hora de salida.'],
                    ]);
                }
            } else {
                $entryMode = EmployeeNovelty::ENTRY_MODE_HOURS;
                $newHours = isset($data['hours']) ? round((float) $data['hours'], 2) : $oldHours;
                if ($newHours <= 0) {
                    throw ValidationException::withMessages([
                        'hours' => ['Ingresa una cantidad de horas mayor a 0.'],
                    ]);
                }
                $startTime = null;
                $endTime = null;
            }

            $newDeducts = EmployeeNovelty::deductsVacationByType($noveltyType);
            $newCredits = EmployeeNovelty::creditsVacationByType($noveltyType);
            $newSignedImpact = $newDeducts ? -$newHours : ($newCredits ? $newHours : 0.0);

            // Validar tope máximo diario excluyendo la novedad actual (y su asistencia vinculada si existía)
            if (!$newCredits) {
                $isFullDayRequest = $noveltyType === EmployeeNovelty::TYPE_VACACIONES_DIA_COMPLETO
                    || $entryMode === EmployeeNovelty::ENTRY_MODE_FULL_DAY;
                $this->assertDailyHoursWithinScheduleCap(
                    $employee,
                    $dateStr,
                    $newHours,
                    $isFullDayRequest,
                    null,
                    $novelty->id
                );
            }

            // Recalcular bolsa de vacaciones atómicamente solo si cambió el impacto o el año
            $balance = $this->getOrInitializeBalance($employee, $periodYear, $userId, true);
            $movement = null;
            $impactChanged = abs($oldSignedImpact - $newSignedImpact) >= 0.01 || $oldPeriodYear !== $periodYear;

            if ($impactChanged) {
                // 1) Revertir impacto anterior en su período original
                if (abs($oldSignedImpact) >= 0.01) {
                    $oldBalance = $oldPeriodYear === $periodYear
                        ? $balance
                        : $this->getOrInitializeBalance($employee, $oldPeriodYear, $userId, true);

                    $beforeRevert = round((float) $oldBalance->available_hours, 2);

                    if ($oldDeducts) {
                        $oldBalance->used_hours = max(0, round((float) $oldBalance->used_hours - $oldHours, 2));
                        $oldBalance->available_hours = round((float) $oldBalance->assigned_hours + (float) $oldBalance->adjustment_hours - (float) $oldBalance->used_hours, 2);
                        $oldBalance->updated_by = $userId;
                        $oldBalance->save();

                        EmployeeVacationMovement::create([
                            'vacation_balance_id' => $oldBalance->id,
                            'employee_id' => $employee->id,
                            'attendance_id' => $novelty->attendance_id,
                            'novelty_id' => $novelty->id,
                            'movement_date' => $oldDateStr,
                            'movement_type' => EmployeeVacationMovement::TYPE_REVERSO,
                            'hours' => $oldHours,
                            'balance_before' => $beforeRevert,
                            'balance_after' => (float) $oldBalance->available_hours,
                            'reason' => "Reverso por edición de novedad #{$novelty->id}",
                            'notes' => null,
                            'created_by' => $userId,
                        ]);

                        if ($novelty->attendance_id) {
                            $oldAtt = EmployeeAttendance::find($novelty->attendance_id);
                            if ($oldAtt) {
                                $revertedVac = max(0, round((float) $oldAtt->vacation_hours_used - $oldHours, 2));
                                $oldAtt->vacation_hours_used = $revertedVac;
                                $oldAtt->status = $this->resolveStatus((float) $oldAtt->worked_hours, $revertedVac, (float) $oldAtt->expected_hours, null);
                                $oldAtt->updated_by = $userId;
                                $oldAtt->save();
                            }
                        }
                    } elseif ($oldCredits) {
                        if (($beforeRevert + 0.0001) < $oldHours) {
                            throw ValidationException::withMessages([
                                'hours' => ['No se puede reducir/revertir este crédito de vacaciones porque parte de esas horas ya fueron consumidas.'],
                            ]);
                        }
                        $oldBalance->adjustment_hours = round((float) $oldBalance->adjustment_hours - $oldHours, 2);
                        $oldBalance->available_hours = round((float) $oldBalance->assigned_hours + (float) $oldBalance->adjustment_hours - (float) $oldBalance->used_hours, 2);
                        $oldBalance->updated_by = $userId;
                        $oldBalance->save();

                        EmployeeVacationMovement::create([
                            'vacation_balance_id' => $oldBalance->id,
                            'employee_id' => $employee->id,
                            'attendance_id' => null,
                            'novelty_id' => $novelty->id,
                            'movement_date' => $oldDateStr,
                            'movement_type' => EmployeeVacationMovement::TYPE_REVERSO,
                            'hours' => -$oldHours,
                            'balance_before' => $beforeRevert,
                            'balance_after' => (float) $oldBalance->available_hours,
                            'reason' => "Reverso de crédito por edición de novedad #{$novelty->id}",
                            'notes' => null,
                            'created_by' => $userId,
                        ]);
                    }
                }

                // 2) Aplicar el nuevo impacto en el período destino
                $balance->refresh();
                $beforeApply = round((float) $balance->available_hours, 2);
                $reasonText = trim((string) ($data['reason'] ?? $novelty->reason));

                if ($newDeducts) {
                    if (($beforeApply + 0.0001) < $newHours) {
                        throw ValidationException::withMessages([
                            'hours' => [
                                sprintf(
                                    'Saldo insuficiente para %s. Disponible tras ajuste: %.2fh; solicitado: %.2fh.',
                                    $employee->full_name,
                                    $beforeApply,
                                    $newHours
                                ),
                            ],
                        ]);
                    }

                    $balance->used_hours = round((float) $balance->used_hours + $newHours, 2);
                    $balance->available_hours = round((float) $balance->assigned_hours + (float) $balance->adjustment_hours - (float) $balance->used_hours, 2);
                    $balance->updated_by = $userId;
                    $balance->save();

                    $movType = $noveltyType === EmployeeNovelty::TYPE_VACACIONES_DIA_COMPLETO
                        ? EmployeeVacationMovement::TYPE_DEBITO_DIA_COMPLETO
                        : EmployeeVacationMovement::TYPE_DEBITO_PERMISO;
                    $rangeInfo = ($startTime && $endTime) ? (' [' . substr($startTime, 0, 5) . '–' . substr($endTime, 0, 5) . ']') : '';

                    $targetAtt = EmployeeAttendance::where('employee_id', $employee->id)
                        ->whereDate('attendance_date', $dateStr)
                        ->first();

                    $movement = EmployeeVacationMovement::create([
                        'vacation_balance_id' => $balance->id,
                        'employee_id' => $employee->id,
                        'attendance_id' => $targetAtt?->id,
                        'novelty_id' => $novelty->id,
                        'movement_date' => $dateStr,
                        'movement_type' => $movType,
                        'hours' => -$newHours,
                        'balance_before' => $beforeApply,
                        'balance_after' => (float) $balance->available_hours,
                        'reason' => "Edición novedad #{$novelty->id}: {$reasonText}{$rangeInfo}",
                        'notes' => array_key_exists('notes', $data) ? $data['notes'] : $novelty->notes,
                        'created_by' => $userId,
                    ]);

                    $novelty->vacation_movement_id = $movement->id;
                    $novelty->attendance_id = $targetAtt?->id;

                    if ($targetAtt) {
                        $newVac = round((float) $targetAtt->vacation_hours_used + $newHours, 2);
                        $targetAtt->vacation_hours_used = $newVac;
                        $targetAtt->status = $this->resolveStatus((float) $targetAtt->worked_hours, $newVac, (float) $targetAtt->expected_hours, null);
                        $targetAtt->updated_by = $userId;
                        $targetAtt->save();
                    }
                } elseif ($newCredits) {
                    $balance->adjustment_hours = round((float) $balance->adjustment_hours + $newHours, 2);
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
                        'hours' => $newHours,
                        'balance_before' => $beforeApply,
                        'balance_after' => (float) $balance->available_hours,
                        'reason' => "Edición crédito #{$novelty->id}: {$reasonText}",
                        'notes' => array_key_exists('notes', $data) ? $data['notes'] : $novelty->notes,
                        'created_by' => $userId,
                    ]);

                    $novelty->vacation_movement_id = $movement->id;
                } else {
                    $novelty->vacation_movement_id = null;
                }
            }

            // Actualizar comprobante adjunto si se sube uno nuevo
            if ($voucherFile) {
                if ($novelty->voucher_path && Storage::disk('public')->exists($novelty->voucher_path)) {
                    Storage::disk('public')->delete($novelty->voucher_path);
                }
                $ext = strtolower($voucherFile->getClientOriginalExtension() ?: 'bin');
                $safeBase = Str::slug(pathinfo($voucherFile->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'comprobante';
                $folder = sprintf('employee-novelties/%04d/%02d', $date->year, $date->month);
                $filename = sprintf('%s_%d_%s.%s', $date->format('Ymd'), $employee->id, substr($safeBase, 0, 40) . '_' . Str::random(6), $ext);
                $novelty->voucher_path = $voucherFile->storeAs($folder, $filename, 'public');
                $novelty->voucher_original_name = $voucherFile->getClientOriginalName();
                $novelty->has_voucher = true;
            } elseif (array_key_exists('has_voucher', $data)) {
                $novelty->has_voucher = (bool) $data['has_voucher'];
            }

            if (array_key_exists('voucher_reference', $data)) {
                $ref = trim((string) ($data['voucher_reference'] ?? ''));
                $novelty->voucher_reference = $ref !== '' ? $ref : null;
            }

            $requiresVoucherDeadline = in_array($noveltyType, [
                EmployeeNovelty::TYPE_ENFERMEDAD_COMPROBANTE,
                EmployeeNovelty::TYPE_CALAMIDAD_JUSTIFICADA,
            ], true) && empty($novelty->voucher_path);

            $novelty->voucher_due_date = $requiresVoucherDeadline
                ? $this->calculateWorkingDaysDueDate($employee->id, $date, 2)->format('Y-m-d')
                : ($novelty->voucher_path ? $novelty->voucher_due_date : null);

            $novelty->novelty_date = $dateStr;
            $novelty->period_year = $periodYear;
            $novelty->novelty_type = $noveltyType;
            $novelty->entry_mode = $entryMode;
            $novelty->start_time = $startTime;
            $novelty->end_time = $endTime;
            $novelty->hours = $newHours;
            $novelty->deducts_vacation = $newDeducts;
            if (array_key_exists('reason', $data)) {
                $novelty->reason = trim((string) $data['reason']);
            }
            if (array_key_exists('notes', $data)) {
                $nText = trim((string) ($data['notes'] ?? ''));
                $novelty->notes = $nText !== '' ? $nText : null;
            }
            $novelty->updated_by = $userId;
            $novelty->save();

            $balance->refresh();
            $novelty->load(['employee', 'creator:id,name,surname', 'attendance']);

            return [
                'novelty' => $this->serializeNovelty($novelty),
                'balance' => $balance,
                'movement' => $movement ? $this->serializeMovement($movement->load(['employee', 'creator:id,name,surname', 'attendance', 'novelty'])) : null,
                'balance_warning' => $newDeducts ? $this->buildBalanceWarning($employee, $balance) : null,
            ];
        });
    }

    /**
     * Convierte una novedad de enfermedad vencida (> 2 días laborables sin certificado adjunto)
     * en descuento de vacaciones (80h) o, si no tiene saldo suficiente / por decisión administrativa,
     * en permiso sin goce o falta injustificada.
     */
    public function convertOverdueMedicalNovelty(int $noveltyId, array $data, ?int $userId = null): array
    {
        return DB::transaction(function () use ($noveltyId, $data, $userId) {
            $novelty = EmployeeNovelty::findOrFail($noveltyId);
            $employee = Employee::whereNull('deleted_at')->findOrFail($novelty->employee_id);

            if ($novelty->novelty_type !== EmployeeNovelty::TYPE_ENFERMEDAD_COMPROBANTE) {
                throw ValidationException::withMessages([
                    'novelty' => ['Solo las novedades de enfermedad sin comprobante pueden convertirse por vencimiento de plazo.'],
                ]);
            }

            $hasFile = !empty($novelty->voucher_path) && Storage::disk('public')->exists($novelty->voucher_path);
            if ($hasFile) {
                throw ValidationException::withMessages([
                    'novelty' => ['Esta novedad ya cuenta con un certificado médico adjunto; no corresponde convertirla.'],
                ]);
            }

            $deadlineMeta = $this->computeVoucherDeadlineMeta($novelty, $data['reference_date'] ?? null, false);
            if (!$deadlineMeta['is_voucher_overdue']) {
                $dueStr = $deadlineMeta['voucher_due_date'] ?? 'N/A';
                throw ValidationException::withMessages([
                    'novelty' => ["El plazo de 2 días laborables aún no ha vencido (fecha límite: {$dueStr})."],
                ]);
            }

            $targetMode = $data['target_mode'] ?? 'vacation'; // vacation | unpaid | absence
            $hours = round((float) $novelty->hours, 2);
            $periodYear = (int) $novelty->period_year;
            $dateStr = $novelty->novelty_date?->format('Y-m-d') ?? now('America/Guayaquil')->format('Y-m-d');
            $adminNotes = trim((string) ($data['notes'] ?? ''));

            $balance = $this->getOrInitializeBalance($employee, $periodYear, $userId, true);
            $movement = null;
            $warning = null;

            if ($targetMode === 'vacation') {
                $before = round((float) $balance->available_hours, 2);
                if (($before + 0.0001) < $hours) {
                    throw ValidationException::withMessages([
                        'target_mode' => [
                            sprintf(
                                '%s no tiene saldo suficiente en vacaciones (disponible: %.2fh; requerido: %.2fh). Puedes reclasificarla como Permiso sin goce o Falta injustificada.',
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

                $isFullDay = $novelty->entry_mode === EmployeeNovelty::ENTRY_MODE_FULL_DAY;
                $newType = $isFullDay
                    ? EmployeeNovelty::TYPE_VACACIONES_DIA_COMPLETO
                    : EmployeeNovelty::TYPE_PERMISO_VACACIONES_HORAS;

                $movType = $isFullDay
                    ? EmployeeVacationMovement::TYPE_DEBITO_DIA_COMPLETO
                    : EmployeeVacationMovement::TYPE_DEBITO_PERMISO;

                $conversionReason = "Descuento por no presentar certificado médico en plazo (2 días lab.): {$novelty->reason}";

                $movement = EmployeeVacationMovement::create([
                    'vacation_balance_id' => $balance->id,
                    'employee_id' => $employee->id,
                    'attendance_id' => $novelty->attendance_id,
                    'novelty_id' => $novelty->id,
                    'movement_date' => $dateStr,
                    'movement_type' => $movType,
                    'hours' => -$hours,
                    'balance_before' => $before,
                    'balance_after' => (float) $balance->available_hours,
                    'reason' => mb_substr($conversionReason, 0, 255),
                    'notes' => $adminNotes ?: "Plazo vencido ({$deadlineMeta['voucher_due_date']}) sin adjuntar certificado.",
                    'created_by' => $userId,
                ]);

                $novelty->original_novelty_type = $novelty->novelty_type;
                $novelty->novelty_type = $newType;
                $novelty->deducts_vacation = true;
                $novelty->vacation_movement_id = $movement->id;
                $novelty->converted_to_vacation_at = now('America/Guayaquil');

                $tag = "Convertida a vacaciones por vencimiento de plazo de certificado ({$deadlineMeta['voucher_due_date']}).";
                $novelty->notes = trim(implode(' | ', array_filter([$novelty->notes, $tag, $adminNotes])));
                $novelty->updated_by = $userId;
                $novelty->save();

                $balance->refresh();
                $warning = $this->buildBalanceWarning($employee, $balance);
            } else {
                $newType = $targetMode === 'absence'
                    ? EmployeeNovelty::TYPE_FALTA_INJUSTIFICADA
                    : EmployeeNovelty::TYPE_PERMISO_SIN_GOCE;
                $labelTarget = $targetMode === 'absence' ? 'Falta injustificada' : 'Permiso sin goce';

                $novelty->original_novelty_type = $novelty->novelty_type;
                $novelty->novelty_type = $newType;
                $novelty->deducts_vacation = false;
                $novelty->converted_to_vacation_at = now('America/Guayaquil');

                $tag = "Reclasificada a {$labelTarget} por no presentar certificado médico en plazo ({$deadlineMeta['voucher_due_date']}).";
                $novelty->notes = trim(implode(' | ', array_filter([$novelty->notes, $tag, $adminNotes])));
                $novelty->updated_by = $userId;
                $novelty->save();
            }

            $novelty->load(['employee', 'creator:id,name,surname', 'attendance']);

            return [
                'novelty' => $this->serializeNovelty($novelty),
                'balance' => $balance->fresh(),
                'movement' => $movement ? $this->serializeMovement($movement->load(['employee', 'creator:id,name,surname', 'attendance', 'novelty'])) : null,
                'balance_warning' => $warning,
            ];
        });
    }
}
