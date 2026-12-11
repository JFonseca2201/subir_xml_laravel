<?php

namespace App\Http\Controllers;

use App\Models\VehicleEquivalence;
use App\Services\VehicleEquivalenceImportService;
use App\Services\VehicleEquivalenceSearchService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class VehicleEquivalenceController extends Controller
{
    public function __construct(
        protected VehicleEquivalenceImportService $importService,
        protected VehicleEquivalenceSearchService $searchService
    ) {
    }

    /**
     * GET /api/vehicle-equivalences
     * Paginated list with search, category, and fit_type filters.
     */
    public function index(Request $request)
    {
        $query = VehicleEquivalence::query();

        if ($request->filled('search')) {
            $search = trim((string) $request->get('search'));
            $words = array_filter(preg_split('/\s+/u', $search) ?: []);

            $query->where(function ($q) use ($words) {
                foreach ($words as $word) {
                    $q->where(function ($sub) use ($word) {
                        $sub->where('source_model', 'like', "%{$word}%")
                            ->orWhere('compatible_model', 'like', "%{$word}%")
                            ->orWhere('category', 'like', "%{$word}%")
                            ->orWhere('position', 'like', "%{$word}%")
                            ->orWhere('reference_codes', 'like', "%{$word}%")
                            ->orWhere('fit_type', 'like', "%{$word}%")
                            ->orWhere('technical_detail', 'like', "%{$word}%")
                            ->orWhere('source_certainty', 'like', "%{$word}%");
                    });
                }
            });
        }

        if ($request->filled('category') && $request->get('category') !== 'ALL') {
            $query->where('category', $request->get('category'));
        }

        if ($request->filled('fit_type') && $request->get('fit_type') !== 'ALL') {
            $fitType = trim((string) $request->get('fit_type'));
            $query->where('fit_type', 'like', "%{$fitType}%");
        }

        $perPage = min(max((int) $request->get('per_page', 15), 1), 100);
        $paginated = $query->orderBy('id', 'desc')->paginate($perPage);

        $categories = VehicleEquivalence::query()
            ->whereNotNull('category')
            ->where('category', '!=', '')
            ->distinct()
            ->orderBy('category')
            ->pluck('category')
            ->values();

        $fitTypes = VehicleEquivalence::query()
            ->whereNotNull('fit_type')
            ->where('fit_type', '!=', '')
            ->distinct()
            ->orderBy('fit_type')
            ->pluck('fit_type')
            ->values();

        $response = $paginated->toArray();
        $response['meta_filters'] = [
            'categories' => $categories,
            'fit_types' => $fitTypes,
            'total_records' => VehicleEquivalence::count(),
        ];

        return response()->json($response);
    }

    /**
     * POST /api/vehicle-equivalences
     * Create a new equivalence manually.
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'category' => 'nullable|string|max:150',
            'source_model' => 'required|string|max:255',
            'compatible_model' => 'required|string|max:255',
            'position' => 'nullable|string|max:150',
            'reference_codes' => 'nullable|string|max:255',
            'fit_type' => 'nullable|string|max:150',
            'technical_detail' => 'nullable|string',
            'source_certainty' => 'nullable|string|max:255',
            'is_bidirectional' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Datos de entrada no válidos.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();
        $data['category'] = VehicleEquivalence::cleanString($data['category'] ?? null) ?? 'General';
        $data['position'] = VehicleEquivalence::cleanString($data['position'] ?? null) ?? 'Delantero y Posterior';
        $data['fit_type'] = VehicleEquivalence::cleanString($data['fit_type'] ?? null) ?? 'Calce Directo';
        $data['is_bidirectional'] = array_key_exists('is_bidirectional', $data)
            ? (bool) $data['is_bidirectional']
            : true;

        $hash = VehicleEquivalence::buildUniqueHash(
            $data['category'],
            $data['source_model'],
            $data['compatible_model'],
            $data['position']
        );

        $existing = VehicleEquivalence::withTrashed()->where('unique_hash', $hash)->first();

        if ($existing && !$existing->trashed()) {
            return response()->json([
                'success' => false,
                'message' => 'Ya existe una equivalencia idéntica registrada para ese vehículo, compatible y posición.',
            ], 422);
        }

        if ($existing && $existing->trashed()) {
            $existing->restore();
            $existing->update($data);
            $record = $existing->fresh();
        } else {
            $record = VehicleEquivalence::create($data);
        }

        return response()->json([
            'success' => true,
            'message' => 'Equivalencia registrada con éxito.',
            'data' => $record,
        ], 201);
    }

    /**
     * GET /api/vehicle-equivalences/{id}
     */
    public function show($id)
    {
        $record = VehicleEquivalence::find($id);

        if (!$record) {
            return response()->json([
                'success' => false,
                'message' => 'Equivalencia no encontrada.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $record,
        ]);
    }

    /**
     * PUT /api/vehicle-equivalences/{id}
     */
    public function update(Request $request, $id)
    {
        $record = VehicleEquivalence::find($id);

        if (!$record) {
            return response()->json([
                'success' => false,
                'message' => 'Equivalencia no encontrada.',
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'category' => 'nullable|string|max:150',
            'source_model' => 'required|string|max:255',
            'compatible_model' => 'required|string|max:255',
            'position' => 'nullable|string|max:150',
            'reference_codes' => 'nullable|string|max:255',
            'fit_type' => 'nullable|string|max:150',
            'technical_detail' => 'nullable|string',
            'source_certainty' => 'nullable|string|max:255',
            'is_bidirectional' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Datos de entrada no válidos.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();
        $data['category'] = VehicleEquivalence::cleanString($data['category'] ?? null) ?? 'General';
        $data['position'] = VehicleEquivalence::cleanString($data['position'] ?? null) ?? 'Delantero y Posterior';
        $data['fit_type'] = VehicleEquivalence::cleanString($data['fit_type'] ?? null) ?? 'Calce Directo';
        if (array_key_exists('is_bidirectional', $data)) {
            $data['is_bidirectional'] = (bool) $data['is_bidirectional'];
        }

        $hash = VehicleEquivalence::buildUniqueHash(
            $data['category'],
            $data['source_model'],
            $data['compatible_model'],
            $data['position']
        );

        $duplicate = VehicleEquivalence::withTrashed()
            ->where('unique_hash', $hash)
            ->where('id', '!=', $record->id)
            ->first();

        if ($duplicate && !$duplicate->trashed()) {
            return response()->json([
                'success' => false,
                'message' => 'Ya existe otra equivalencia registrada con la misma combinación de categoría, vehículos y posición.',
            ], 422);
        }

        if ($duplicate && $duplicate->trashed()) {
            $duplicate->forceDelete();
        }

        $record->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Equivalencia actualizada correctamente.',
            'data' => $record->fresh(),
        ]);
    }

    /**
     * DELETE /api/vehicle-equivalences/{id}
     */
    public function destroy($id)
    {
        $record = VehicleEquivalence::find($id);

        if (!$record) {
            return response()->json([
                'success' => false,
                'message' => 'Equivalencia no encontrada.',
            ], 404);
        }

        $record->delete();

        return response()->json([
            'success' => true,
            'message' => 'Equivalencia eliminada correctamente.',
        ]);
    }

    /**
     * POST /api/vehicle-equivalences/import
     * Upload and import an .xlsx spreadsheet with sheet "Base Maestra (Todas)".
     */
    public function import(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'file' => 'required|file|mimes:xlsx,xls|max:10240',
        ], [
            'file.required' => 'Debe seleccionar un archivo Excel (.xlsx).',
            'file.mimes' => 'El archivo debe tener formato Excel (.xlsx o .xls).',
            'file.max' => 'El archivo no puede superar los 10 MB.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first('file') ?? 'Archivo no válido.',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $uploadedFile = $request->file('file');
            $summary = $this->importService->importFromPath($uploadedFile->getRealPath());

            $message = sprintf(
                'Importación completada: %d creados, %d actualizados%s.',
                $summary['created'],
                $summary['updated'],
                count($summary['errors']) > 0 ? ', ' . count($summary['errors']) . ' con advertencias' : ''
            );

            return response()->json([
                'success' => true,
                'message' => $message,
                'summary' => $summary,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage() ?: 'Ocurrió un error al procesar el archivo Excel.',
            ], 422);
        }
    }

    /**
     * GET /api/vehicle-equivalences/template
     * Download an .xlsx template matching the exact expected structure.
     */
    public function template()
    {
        $spreadsheet = $this->importService->buildTemplateSpreadsheet();
        $filename = 'Formato_Diccionario_Equivalencias.xlsx';

        return response()->streamDownload(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    /**
     * GET /api/vehicle-equivalences/suggestions
     * Quick lookup for vehicle brand/model (used in InfoRepuestoFormDialog).
     */
    public function suggestions(Request $request)
    {
        $brand = $request->get('brand');
        $model = $request->get('model');
        $search = $request->get('search');
        $limit = min(max((int) $request->get('limit', 8), 1), 20);

        if ($search && trim((string) $search) !== '') {
            $data = $this->searchService->findSuggestionsForVehicle(null, (string) $search, $limit);
        } else {
            $data = $this->searchService->findSuggestionsForVehicle(
                is_string($brand) ? $brand : null,
                is_string($model) ? $model : null,
                $limit
            );
        }

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }
}
