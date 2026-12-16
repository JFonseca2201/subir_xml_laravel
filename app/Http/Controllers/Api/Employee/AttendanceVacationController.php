<?php

namespace App\Http\Controllers\Api\Employee;

use App\Http\Controllers\Controller;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeAttendance;
use App\Models\Employee\EmployeeNovelty;
use App\Models\Employee\EmployeeVacationMovement;
use App\Services\Employee\AttendanceVacationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AttendanceVacationController extends Controller
{
    public function __construct(
        protected AttendanceVacationService $service
    ) {}

    /**
     * GET /api/attendance-vacations/summary
     */
    public function summary(Request $request): JsonResponse
    {
        try {
            $year = (int) $request->get('period_year', now('America/Guayaquil')->year);
            $date = $request->get('date');

            $data = $this->service->getSummary($year, $date, Auth::id());

            return response()->json([
                'status' => 200,
                'data' => $data,
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al obtener el resumen de asistencias y vacaciones',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * GET /api/attendance-vacations/attendances
     */
    public function indexAttendances(Request $request): JsonResponse
    {
        try {
            $query = EmployeeAttendance::with(['employee', 'creator:id,name,surname']);

            if ($request->filled('employee_id')) {
                $query->where('employee_id', (int) $request->get('employee_id'));
            }

            if ($request->filled('status') && $request->get('status') !== 'all') {
                $query->where('status', $request->get('status'));
            }

            if ($request->filled('date')) {
                $query->whereDate('attendance_date', $request->get('date'));
            } elseif ($request->filled('month')) {
                $month = $request->get('month'); // YYYY-MM
                if (preg_match('/^\d{4}-\d{2}$/', $month)) {
                    $start = Carbon::createFromFormat('Y-m', $month)->startOfMonth()->format('Y-m-d');
                    $end = Carbon::createFromFormat('Y-m', $month)->endOfMonth()->format('Y-m-d');
                    $query->whereBetween('attendance_date', [$start, $end]);
                }
            } elseif ($request->filled('period_year')) {
                $query->whereYear('attendance_date', (int) $request->get('period_year'));
            }

            if ($request->filled('search')) {
                $search = trim($request->get('search'));
                $query->where(function ($q) use ($search) {
                    $q->where('notes', 'like', "%{$search}%")
                        ->orWhereHas('employee', function ($eq) use ($search) {
                            $eq->where('first_name', 'like', "%{$search}%")
                                ->orWhere('last_name', 'like', "%{$search}%")
                                ->orWhere('identification', 'like', "%{$search}%")
                                ->orWhere('position', 'like', "%{$search}%");
                        });
                });
            }

            $perPage = min(100, max(10, (int) $request->get('per_page', 30)));
            $paginated = $query
                ->orderByDesc('attendance_date')
                ->orderByDesc('id')
                ->paginate($perPage);

            $items = collect($paginated->items())
                ->map(fn (EmployeeAttendance $att) => $this->service->serializeAttendance($att))
                ->values();

            return response()->json([
                'status' => 200,
                'attendances' => $items,
                'pagination' => [
                    'total' => $paginated->total(),
                    'per_page' => $paginated->perPage(),
                    'current_page' => $paginated->currentPage(),
                    'last_page' => $paginated->lastPage(),
                ],
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al listar asistencias',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * POST /api/attendance-vacations/attendances
     */
    public function storeAttendance(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'employee_id' => ['required', 'integer', 'exists:employees,id'],
                'attendance_date' => ['required', 'date'],
                'check_in' => ['nullable', 'date_format:H:i'],
                'lunch_out' => ['nullable', 'date_format:H:i'],
                'lunch_in' => ['nullable', 'date_format:H:i'],
                'check_out' => ['nullable', 'date_format:H:i'],
                'expected_hours' => ['nullable', 'numeric', 'min:0', 'max:24'],
                'worked_hours' => ['nullable', 'numeric', 'min:0', 'max:24'],
                'vacation_hours_used' => ['nullable', 'numeric', 'min:0', 'max:24'],
                'late_minutes' => ['nullable', 'integer', 'min:0', 'max:720'],
                'status' => ['nullable', Rule::in(EmployeeAttendance::VALID_STATUSES)],
                'notes' => ['nullable', 'string', 'max:1000'],
                'vacation_reason' => ['nullable', 'string', 'max:255'],
            ]);

            $result = $this->service->saveDailyAttendance($validated, Auth::id());

            return response()->json([
                'status' => 200,
                'message' => 'Asistencia registrada correctamente.',
                'data' => $result,
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 422,
                'message' => collect($e->errors())->flatten()->first() ?? 'Error de validación.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al guardar la asistencia diaria',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * DELETE /api/attendance-vacations/attendances/{id}
     */
    public function destroyAttendance(int $id): JsonResponse
    {
        try {
            $result = $this->service->deleteAttendance($id, Auth::id());

            $msg = $result['reverted_hours'] > 0
                ? sprintf('Asistencia eliminada y %.2fh de vacaciones revertidas a la bolsa.', $result['reverted_hours'])
                : 'Asistencia eliminada correctamente.';

            return response()->json([
                'status' => 200,
                'message' => $msg,
                'data' => $result,
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al eliminar el registro de asistencia',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * GET /api/attendance-vacations/movements
     */
    public function indexMovements(Request $request): JsonResponse
    {
        try {
            $query = EmployeeVacationMovement::with(['employee', 'creator:id,name,surname', 'attendance', 'novelty']);

            if ($request->filled('employee_id')) {
                $query->where('employee_id', (int) $request->get('employee_id'));
            }

            if ($request->filled('period_year')) {
                $year = (int) $request->get('period_year');
                $query->whereHas('balance', fn ($bq) => $bq->where('period_year', $year));
            }

            if ($request->filled('movement_type') && $request->get('movement_type') !== 'all') {
                $query->where('movement_type', $request->get('movement_type'));
            }

            if ($request->filled('search')) {
                $search = trim($request->get('search'));
                $query->where(function ($q) use ($search) {
                    $q->where('reason', 'like', "%{$search}%")
                        ->orWhere('notes', 'like', "%{$search}%")
                        ->orWhereHas('employee', function ($eq) use ($search) {
                            $eq->where('first_name', 'like', "%{$search}%")
                                ->orWhere('last_name', 'like', "%{$search}%")
                                ->orWhere('identification', 'like', "%{$search}%");
                        });
                });
            }

            $perPage = min(100, max(10, (int) $request->get('per_page', 30)));
            $paginated = $query
                ->orderByDesc('movement_date')
                ->orderByDesc('id')
                ->paginate($perPage);

            $items = collect($paginated->items())
                ->map(fn (EmployeeVacationMovement $m) => $this->service->serializeMovement($m))
                ->values();

            return response()->json([
                'status' => 200,
                'movements' => $items,
                'pagination' => [
                    'total' => $paginated->total(),
                    'per_page' => $paginated->perPage(),
                    'current_page' => $paginated->currentPage(),
                    'last_page' => $paginated->lastPage(),
                ],
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al consultar el Kardex de vacaciones',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * GET /api/attendance-vacations/employees/{employeeId}/kardex
     */
    public function employeeKardex(Request $request, int $employeeId): JsonResponse
    {
        try {
            $employee = Employee::withTrashed()->findOrFail($employeeId);
            $year = (int) $request->get('period_year', now('America/Guayaquil')->year);
            $balance = $this->service->getOrInitializeBalance($employee, $year, Auth::id(), false);

            $movements = EmployeeVacationMovement::with(['employee', 'creator:id,name,surname', 'attendance', 'novelty'])
                ->where('vacation_balance_id', $balance->id)
                ->orderByDesc('movement_date')
                ->orderByDesc('id')
                ->get()
                ->map(fn (EmployeeVacationMovement $m) => $this->service->serializeMovement($m))
                ->values();

            return response()->json([
                'status' => 200,
                'data' => [
                    'employee' => [
                        'id' => $employee->id,
                        'full_name' => $employee->full_name,
                        'identification' => $employee->identification,
                        'position' => $employee->position,
                        'hired_at' => $employee->hired_at?->format('Y-m-d'),
                    ],
                    'balance' => $balance,
                    'movements' => $movements,
                ],
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al obtener el Kardex de vacaciones del empleado',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * POST /api/attendance-vacations/vacations/movements
     */
    public function storeVacationMovement(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'employee_id' => ['required', 'integer', 'exists:employees,id'],
                'movement_date' => ['required', 'date'],
                'period_year' => ['nullable', 'integer', 'min:2020', 'max:2100'],
                'direction' => ['required', Rule::in(['debit', 'credit'])],
                'movement_type' => ['nullable', 'string', 'max:40'],
                'hours' => ['required', 'numeric', 'gt:0', 'max:400'],
                'reason' => ['required', 'string', 'max:255'],
                'notes' => ['nullable', 'string', 'max:1000'],
                'link_to_attendance' => ['nullable', 'boolean'],
            ]);

            $result = $this->service->recordVacationMovement($validated, Auth::id());

            $msg = $validated['direction'] === 'debit'
                ? sprintf('Se descontaron %.2fh de vacaciones correctamente.', (float) $validated['hours'])
                : sprintf('Se acreditaron %.2fh a la bolsa de vacaciones correctamente.', (float) $validated['hours']);

            return response()->json([
                'status' => 200,
                'message' => $msg,
                'data' => $result,
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 422,
                'message' => collect($e->errors())->flatten()->first() ?? 'Error de validación.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al registrar el movimiento de vacaciones',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * GET /api/attendance-vacations/schedules
     */
    public function getSchedules(Request $request): JsonResponse
    {
        try {
            $employeeId = $request->filled('employee_id') ? (int) $request->get('employee_id') : null;
            $schedules = $this->service->getWeeklySchedules($employeeId);

            return response()->json([
                'status' => 200,
                'schedules' => $schedules->values(),
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al obtener la configuración de jornadas',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * PUT /api/attendance-vacations/schedules
     */
    public function updateSchedules(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'employee_id' => ['nullable', 'integer', 'exists:employees,id'],
                'schedules' => ['required', 'array', 'min:1'],
                'schedules.*.day_of_week' => ['required', 'integer', 'min:1', 'max:7'],
                'schedules.*.is_working_day' => ['required', 'boolean'],
                'schedules.*.expected_hours' => ['required', 'numeric', 'min:0', 'max:24'],
                'schedules.*.start_time' => ['nullable', 'date_format:H:i'],
                'schedules.*.end_time' => ['nullable', 'date_format:H:i'],
                'schedules.*.lunch_minutes' => ['nullable', 'integer', 'min:0', 'max:240'],
                'schedules.*.late_tolerance_minutes' => ['nullable', 'integer', 'min:0', 'max:120'],
            ]);

            $employeeId = $validated['employee_id'] ?? null;
            $schedules = $this->service->updateWorkSchedules($validated['schedules'], $employeeId);

            return response()->json([
                'status' => 200,
                'message' => 'Configuración de jornadas actualizada correctamente.',
                'schedules' => $schedules->values(),
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 422,
                'message' => collect($e->errors())->flatten()->first() ?? 'Error de validación.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al actualizar la configuración de jornadas',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * GET /api/attendance-vacations/novelties
     */
    public function indexNovelties(Request $request): JsonResponse
    {
        try {
            $query = EmployeeNovelty::with(['employee', 'creator:id,name,surname', 'attendance']);

            if ($request->filled('employee_id')) {
                $query->where('employee_id', (int) $request->get('employee_id'));
            }

            if ($request->filled('period_year')) {
                $query->where('period_year', (int) $request->get('period_year'));
            }

            if ($request->filled('month')) {
                $month = $request->get('month');
                if (preg_match('/^\d{4}-\d{2}$/', $month)) {
                    $start = Carbon::createFromFormat('Y-m', $month)->startOfMonth()->format('Y-m-d');
                    $end = Carbon::createFromFormat('Y-m', $month)->endOfMonth()->format('Y-m-d');
                    $query->whereBetween('novelty_date', [$start, $end]);
                }
            }

            if ($request->filled('novelty_type') && $request->get('novelty_type') !== 'all') {
                $query->where('novelty_type', $request->get('novelty_type'));
            }

            if ($request->filled('has_voucher') && $request->get('has_voucher') !== 'all') {
                $query->where('has_voucher', filter_var($request->get('has_voucher'), FILTER_VALIDATE_BOOLEAN));
            }

            if ($request->filled('search')) {
                $search = trim($request->get('search'));
                $query->where(function ($q) use ($search) {
                    $q->where('reason', 'like', "%{$search}%")
                        ->orWhere('notes', 'like', "%{$search}%")
                        ->orWhere('voucher_reference', 'like', "%{$search}%")
                        ->orWhereHas('employee', function ($eq) use ($search) {
                            $eq->where('first_name', 'like', "%{$search}%")
                                ->orWhere('last_name', 'like', "%{$search}%")
                                ->orWhere('identification', 'like', "%{$search}%")
                                ->orWhere('position', 'like', "%{$search}%");
                        });
                });
            }

            $perPage = min(100, max(10, (int) $request->get('per_page', 40)));
            $paginated = $query
                ->orderByDesc('novelty_date')
                ->orderByDesc('id')
                ->paginate($perPage);

            $items = collect($paginated->items())
                ->map(fn (EmployeeNovelty $n) => $this->service->serializeNovelty($n))
                ->values();

            return response()->json([
                'status' => 200,
                'novelties' => $items,
                'pagination' => [
                    'total' => $paginated->total(),
                    'per_page' => $paginated->perPage(),
                    'current_page' => $paginated->currentPage(),
                    'last_page' => $paginated->lastPage(),
                ],
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al listar las novedades de empleados',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * POST /api/attendance-vacations/novelties
     */
    public function storeNovelty(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'employee_id' => ['required', 'integer', 'exists:employees,id'],
                'novelty_date' => ['required', 'date'],
                'period_year' => ['nullable', 'integer', 'min:2020', 'max:2100'],
                'novelty_type' => ['required', Rule::in(EmployeeNovelty::VALID_TYPES)],
                'entry_mode' => ['nullable', Rule::in(EmployeeNovelty::VALID_ENTRY_MODES)],
                'start_time' => ['nullable', 'date_format:H:i'],
                'end_time' => ['nullable', 'date_format:H:i'],
                'hours' => ['nullable', 'numeric', 'min:0', 'max:400'],
                'deduct_lunch' => ['nullable', 'boolean'],
                'has_voucher' => ['nullable', 'boolean'],
                'voucher_reference' => ['nullable', 'string', 'max:150'],
                'voucher_file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
                'reason' => ['required', 'string', 'max:255'],
                'notes' => ['nullable', 'string', 'max:1000'],
            ]);

            $result = $this->service->recordNovelty(
                $validated,
                $request->file('voucher_file'),
                Auth::id()
            );

            $nov = $result['novelty'];
            if ($nov['deducts_vacation']) {
                $msg = sprintf('Novedad registrada y %.2fh descontadas de la bolsa de vacaciones.', $nov['hours']);
            } elseif ($nov['credits_vacation']) {
                $msg = sprintf('Crédito registrado: +%.2fh acreditadas a la bolsa de vacaciones.', $nov['hours']);
            } else {
                $msg = 'Novedad registrada correctamente (sin descuento de vacaciones).';
            }

            return response()->json([
                'status' => 200,
                'message' => $msg,
                'data' => $result,
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 422,
                'message' => collect($e->errors())->flatten()->first() ?? 'Error de validación.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al registrar la novedad del empleado',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * DELETE /api/attendance-vacations/novelties/{id}
     */
    public function destroyNovelty(int $id): JsonResponse
    {
        try {
            $result = $this->service->deleteNovelty($id, Auth::id());
            $reverted = (float) ($result['reverted_hours'] ?? 0);

            if ($reverted > 0) {
                $msg = sprintf('Novedad eliminada y %.2fh revertidas a la bolsa de vacaciones.', $reverted);
            } elseif ($reverted < 0) {
                $msg = sprintf('Crédito eliminado y %.2fh revertidas de la bolsa de vacaciones.', abs($reverted));
            } else {
                $msg = 'Novedad eliminada correctamente.';
            }

            return response()->json([
                'status' => 200,
                'message' => $msg,
                'data' => $result,
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 422,
                'message' => collect($e->errors())->flatten()->first() ?? 'No se puede eliminar esta novedad.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al eliminar la novedad',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * GET /api/attendance-vacations/novelties/{id}/voucher
     */
    public function viewNoveltyVoucher(int $id)
    {
        $novelty = EmployeeNovelty::withTrashed()->findOrFail($id);

        if (!$novelty->voucher_path || !Storage::disk('public')->exists($novelty->voucher_path)) {
            return response()->json([
                'status' => 404,
                'message' => 'Comprobante adjunto no encontrado.',
            ], 404);
        }

        $fullPath = Storage::disk('public')->path($novelty->voucher_path);
        $mime = Storage::disk('public')->mimeType($novelty->voucher_path) ?: 'application/octet-stream';
        $fileName = $novelty->voucher_original_name ?: basename($novelty->voucher_path);

        return response()->file($fullPath, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="' . $fileName . '"',
        ]);
    }

    /**
     * POST /api/attendance-vacations/novelties/{id}/voucher
     * Adjunta o actualiza el comprobante (PDF/imagen) y referencia de una novedad existente.
     */
    public function updateNoveltyVoucher(Request $request, int $id): JsonResponse
    {
        try {
            $validated = $request->validate([
                'has_voucher' => ['nullable', 'boolean'],
                'voucher_reference' => ['nullable', 'string', 'max:150'],
                'voucher_file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
                'notes' => ['nullable', 'string', 'max:1000'],
            ]);

            $result = $this->service->updateNoveltyVoucher(
                $id,
                $validated,
                $request->file('voucher_file'),
                Auth::id()
            );

            return response()->json([
                'status' => 200,
                'message' => 'Comprobante actualizado correctamente.',
                'data' => $result,
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 422,
                'message' => collect($e->errors())->flatten()->first() ?? 'Error de validación.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al actualizar el comprobante de la novedad',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * GET /api/attendance-vacations/daily-availability
     * Devuelve horas esperadas, horas ya registradas y horas disponibles para un empleado en una fecha concreta.
     */
    public function dailyAvailability(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'employee_id' => ['required', 'integer', 'exists:employees,id'],
                'date' => ['required', 'date'],
                'exclude_attendance_id' => ['nullable', 'integer'],
                'exclude_novelty_id' => ['nullable', 'integer'],
            ]);

            $data = $this->service->getDailyAvailability(
                (int) $validated['employee_id'],
                (string) $validated['date'],
                isset($validated['exclude_attendance_id']) ? (int) $validated['exclude_attendance_id'] : null,
                isset($validated['exclude_novelty_id']) ? (int) $validated['exclude_novelty_id'] : null
            );

            return response()->json([
                'status' => 200,
                'data' => $data,
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 422,
                'message' => collect($e->errors())->flatten()->first() ?? 'Parámetros inválidos.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al consultar la disponibilidad diaria',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * PUT / POST /api/attendance-vacations/novelties/{id}
     * Edita una novedad existente y recalcula atómicamente la bolsa de vacaciones y el Kardex.
     */
    public function updateNovelty(Request $request, int $id): JsonResponse
    {
        try {
            $validated = $request->validate([
                'novelty_date' => ['required', 'date'],
                'period_year' => ['nullable', 'integer', 'min:2020', 'max:2100'],
                'novelty_type' => ['required', Rule::in(EmployeeNovelty::VALID_TYPES)],
                'entry_mode' => ['nullable', Rule::in(EmployeeNovelty::VALID_ENTRY_MODES)],
                'start_time' => ['nullable', 'date_format:H:i'],
                'end_time' => ['nullable', 'date_format:H:i'],
                'hours' => ['nullable', 'numeric', 'min:0', 'max:400'],
                'deduct_lunch' => ['nullable', 'boolean'],
                'has_voucher' => ['nullable', 'boolean'],
                'voucher_reference' => ['nullable', 'string', 'max:150'],
                'voucher_file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
                'reason' => ['required', 'string', 'max:255'],
                'notes' => ['nullable', 'string', 'max:1000'],
            ]);

            $result = $this->service->updateNovelty(
                $id,
                $validated,
                $request->file('voucher_file'),
                Auth::id()
            );

            return response()->json([
                'status' => 200,
                'message' => 'Novedad actualizada y horas recalculadas correctamente.',
                'data' => $result,
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 422,
                'message' => collect($e->errors())->flatten()->first() ?? 'Error de validación.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al actualizar la novedad',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * POST /api/attendance-vacations/novelties/{id}/convert-overdue
     * Convierte una novedad médica con plazo vencido (> 2 días laborables sin certificado)
     * a descuento de vacaciones, permiso sin goce o falta injustificada.
     */
    public function convertOverdueNovelty(Request $request, int $id): JsonResponse
    {
        try {
            $validated = $request->validate([
                'target_mode' => ['required', Rule::in(['vacation', 'unpaid', 'absence'])],
                'notes' => ['nullable', 'string', 'max:1000'],
            ]);

            $result = $this->service->convertOverdueMedicalNovelty($id, $validated, Auth::id());

            $msg = match ($validated['target_mode']) {
                'vacation' => sprintf('Novedad convertida a descuento de vacaciones (-%.2fh).', (float) $result['novelty']['hours']),
                'absence' => 'Novedad reclasificada como Falta injustificada (sin descuento de vacaciones).',
                default => 'Novedad reclasificada como Permiso sin goce (sin descuento de vacaciones).',
            };

            return response()->json([
                'status' => 200,
                'message' => $msg,
                'data' => $result,
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 422,
                'message' => collect($e->errors())->flatten()->first() ?? 'No se pudo convertir la novedad.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al convertir la novedad médica vencida',
                'error' => $th->getMessage(),
            ], 500);
        }
    }
}
