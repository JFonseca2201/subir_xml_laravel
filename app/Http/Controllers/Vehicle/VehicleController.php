<?php

namespace App\Http\Controllers\Vehicle;

use App\Http\Controllers\Controller;
use App\Models\Vehicles\Vehicle;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class VehicleController extends Controller
{
    /**
     * Get vehicle brands from config merged with custom brands registered in vehicles table.
     */
    public function getVehicleBrands()
    {
        $vehicleBrands = config('vehicle_brands', []);
        $knownUpper = array_map(fn ($name) => mb_strtoupper(trim((string) $name)), $vehicleBrands);

        $customBrands = Vehicle::query()
            ->whereNotNull('brand')
            ->where('brand', '!=', '')
            ->distinct()
            ->pluck('brand')
            ->filter(function ($b) use ($vehicleBrands, $knownUpper) {
                $str = trim((string) $b);
                if ($str === '' || is_numeric($str)) {
                    return false;
                }
                if (strtoupper($str) === 'GENÉRICO' || strtoupper($str) === 'GENERICO') {
                    return false;
                }
                return !in_array(mb_strtoupper($str), $knownUpper, true);
            })
            ->map(fn ($b) => mb_strtoupper(trim((string) $b)))
            ->unique()
            ->sort()
            ->values()
            ->all();

        return response()->json([
            'status' => 200,
            'brands' => $vehicleBrands,
            'custom_brands' => $customBrands,
            'total' => count($vehicleBrands) + count($customBrands),
        ]);
    }

    /**
     * Normaliza la marca ingresada: si coincide con una marca del catálogo config('vehicle_brands')
     * devuelve su ID; si es una marca nueva personalizada, la guarda en mayúsculas limpia.
     */
    private function normalizeBrandValue($brand)
    {
        if (is_array($brand)) {
            $brand = $brand['value'] ?? $brand['title'] ?? '';
        }

        if ($brand === null || $brand === '') {
            return null;
        }

        $str = trim((string) $brand);
        if ($str === '') {
            return null;
        }

        $vehicleBrands = config('vehicle_brands', []);
        if (is_numeric($str) && isset($vehicleBrands[(int) $str])) {
            return (int) $str;
        }

        $upper = mb_strtoupper($str);
        foreach ($vehicleBrands as $id => $name) {
            if (mb_strtoupper(trim((string) $name)) === $upper) {
                return (int) $id;
            }
        }

        return $upper;
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $query = Vehicle::query();

        // Búsqueda global
        if ($request->filled('search')) {
            $search = trim((string) $request->get('search'));
            $vehicleBrands = config('vehicle_brands', []);
            $matchingBrandIds = [];
            foreach ($vehicleBrands as $id => $name) {
                if (stripos($name, $search) !== false || stripos($search, (string) $name) !== false) {
                    $matchingBrandIds[] = (string) $id;
                    $matchingBrandIds[] = (int) $id;
                }
            }

            $cleanSearch = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $search));

            $query->where(function ($q) use ($search, $cleanSearch, $matchingBrandIds) {
                $q->where(function ($plateQ) use ($search, $cleanSearch) {
                    $plateQ->where('license_plate', 'like', "%{$search}%");
                    if (!empty($cleanSearch)) {
                        $plateQ->orWhere('license_plate', 'like', "%{$cleanSearch}%")
                               ->orWhereRaw("REPLACE(license_plate, '-', '') like ?", ["%{$cleanSearch}%"]);
                    }
                })
                ->orWhere('model', 'like', "%{$search}%")
                ->orWhere('description', 'like', "%{$search}%")
                ->orWhere('brand', 'like', "%{$search}%");

                if (!empty($matchingBrandIds)) {
                    $q->orWhereIn('brand', array_unique($matchingBrandIds));
                }

                $q->orWhereHas('client', function ($q2) use ($search) {
                    $q2->where('name', 'like', "%{$search}%")
                       ->orWhere('surname', 'like', "%{$search}%")
                       ->orWhere('full_name', 'like', "%{$search}%")
                       ->orWhere('n_document', 'like', "%{$search}%");
                });
            });
        }

        // Filtro de marca específico
        if ($request->filled('brand')) {
            $brandVal = $request->get('brand');
            $vehicleBrands = config('vehicle_brands', []);
            $brandMatches = [(string) $brandVal];
            if (is_numeric($brandVal)) {
                $brandMatches[] = (int) $brandVal;
            }
            foreach ($vehicleBrands as $id => $name) {
                if (strcasecmp($name, (string) $brandVal) === 0 || stripos($name, (string) $brandVal) !== false) {
                    $brandMatches[] = (string) $id;
                    $brandMatches[] = (int) $id;
                }
            }
            $query->where(function ($q) use ($brandVal, $brandMatches) {
                $q->where('brand', $brandVal)
                  ->orWhere('brand', 'like', "%{$brandVal}%")
                  ->orWhereIn('brand', array_unique($brandMatches));
            });
        }

        // Filtros exactos
        foreach (['year', 'color', 'vehicle_type'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, $request->get($filter));
            }
        }

        $per_page = $request->get('per_page', 10);
        $vehicles = $query->with('client')->orderBy('id', 'desc')->paginate($per_page);

        return response()->json($vehicles);
    }

    /**
     * Search vehicles for autocomplete or lazy loading.
     */
    public function search(Request $request)
    {
        $search = trim($request->get('q', $request->get('search', '')));
        $clientId = $request->get('client_id');
        $limit = (int) $request->get('limit', 5);
        if ($limit <= 0) {
            $limit = 5;
        }

        $query = Vehicle::select([
            'id',
            'client_id',
            'license_plate',
            'model',
            'brand',
            'year',
            'color',
            'description',
            'vehicle_type',
            'usage_type',
            'status',
        ])->with(['client:id,name,surname,full_name,n_document,email,phone,address'])
          ->where('status', 1);

        if (strlen($search) < 2) {
            if ($clientId) {
                $query->where('client_id', $clientId);
            }
            $vehicles = $query->orderBy('id', 'desc')->limit($limit)->get();

            return response()->json([
                'status' => 200,
                'data' => $vehicles,
            ]);
        }

        if ($search !== '') {
            $vehicleBrands = config('vehicle_brands', []);
            $matchingBrandIds = [];
            foreach ($vehicleBrands as $id => $name) {
                if (stripos($name, $search) !== false || stripos($search, (string) $name) !== false) {
                    $matchingBrandIds[] = (string) $id;
                    $matchingBrandIds[] = (int) $id;
                }
            }

            $cleanSearch = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $search));

            $query->where(function ($q) use ($search, $cleanSearch, $matchingBrandIds) {
                $q->where(function ($plateQ) use ($search, $cleanSearch) {
                    $plateQ->where('license_plate', 'like', "%{$search}%");
                    if (!empty($cleanSearch)) {
                        $plateQ->orWhere('license_plate', 'like', "%{$cleanSearch}%")
                               ->orWhereRaw("REPLACE(license_plate, '-', '') like ?", ["%{$cleanSearch}%"]);
                    }
                })
                ->orWhere('model', 'like', "%{$search}%")
                ->orWhere('description', 'like', "%{$search}%")
                ->orWhere('brand', 'like', "%{$search}%");

                if (!empty($matchingBrandIds)) {
                    $q->orWhereIn('brand', array_unique($matchingBrandIds));
                }

                $q->orWhereHas('client', function ($clientQuery) use ($search) {
                    $clientQuery->where('name', 'like', "%{$search}%")
                        ->orWhere('surname', 'like', "%{$search}%")
                        ->orWhere('full_name', 'like', "%{$search}%")
                        ->orWhere('n_document', 'like', "%{$search}%");
                });
            });
        }

        if ($clientId) {
            $query->orderByRaw("CASE WHEN client_id = ? THEN 0 ELSE 1 END", [$clientId]);
        }

        $vehicles = $query->orderBy('id', 'desc')->limit(15)->get();

        return response()->json([
            'status' => 200,
            'data' => $vehicles,
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $cleanPlate = Vehicle::cleanPlate((string)$request->license_plate);
        $exists = Vehicle::whereRaw("REPLACE(license_plate, '-', '') = ?", [$cleanPlate])->first();
        if ($exists) {
            $displayPlate = Vehicle::formatPlate($cleanPlate) ?: $cleanPlate;
            return response()->json([
                'status' => 422,
                'message' => 'El vehículo con la placa ' . $displayPlate . ' ya se encuentra registrado',
                'errors' => ['license_plate' => 'El vehículo con la placa ' . $displayPlate . ' ya se encuentra registrado'],
            ], 422);
        }

        // 1. Obtener opciones permitidas desde config para validar
        $allowedTypes = array_keys(config('vehicle_types', []));
        // Si en tu config las marcas son ID => Nombre, validamos contra los IDs
        $allowedBrands = array_keys(config('vehicle_brands', []));

        $requestData = $request->all();
        $requestData['license_plate'] = $cleanPlate;

        // Extraer valores si el frontend los envía como objetos (comportamiento de Vuetify v-select / v-combobox)
        foreach (['vehicle_type', 'brand', 'color'] as $field) {
            if (isset($requestData[$field]) && is_array($requestData[$field])) {
                $requestData[$field] = $requestData[$field]['value'] ?? $requestData[$field]['title'] ?? $requestData[$field];
            }
        }

        $requestData['brand'] = $this->normalizeBrandValue($requestData['brand'] ?? null);

        // 2. Validación Robusta
        $validator = Validator::make($requestData, [
            'user_id' => 'required|exists:users,id',
            'client_id' => 'required|exists:clients,id',
            'license_plate' => [
                'required',
                'string',
                'unique:vehicles,license_plate',
                // Regex de Ecuador: soporta los 4 formatos de Ecuador con o sin guion + formatos genéricos de sin placa
                'regex:/^([A-Z]{3}-?\d{3,4}|[A-Z]-?\d{3}[A-Z]|\d{4}-?[A-Z]{3}|SIN-PLACA|SIN PLACA|S\/P|S\/P-[A-Z0-9]+|SP-\d{3,4})$/i'
            ],
            'brand' => 'required',
            'model' => 'required|string|max:100',
            'year' => 'required|integer|min:1900|max:' . (date('Y') + 5),
            'color' => 'required',
            'vehicle_type' => 'required',
            'usage_type' => 'nullable|string|in:particular,taxi,comercial,pesado',
            'description' => 'nullable|string|max:1000',
            'status' => 'required|integer|in:1,2',
        ], [
            'license_plate.regex' => 'El formato de la placa es inválido para Ecuador.',
            'license_plate.unique' => 'Esta placa ya está registrada en el sistema.'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 422,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $requestData = $validator->validated();

        if (empty($requestData['usage_type'])) {
            $requestData['usage_type'] = 'particular';
        }

        // 3. Asegurar que el status sea válido (1 = activo, 2 = inactivo)
        if (!isset($requestData['status']) || !in_array($requestData['status'], [1, 2])) {
            $requestData['status'] = 1; // Por defecto activo
        }

        // 4. Creación limpia (El frontend ya envía los datos formateados)
        $vehicle = Vehicle::create($requestData);

        return response()->json([
            'status' => 201,
            'message' => 'Vehículo registrado exitosamente',
            'vehicle' => $vehicle->load('client'),
        ], 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $vehicle = Vehicle::with(['client', 'creator'])->find($id);

        if (!$vehicle) {
            return response()->json(['status' => 404, 'message' => 'No encontrado'], 404);
        }

        return response()->json([
            'status' => 200,
            'vehicle' => $vehicle,
        ]);
    }

    /**
     * Obtener o crear vehículo por defecto (Sin Placa / Servicio General)
     */
    public function getDefaultVehicle(Request $request)
    {
        $clientId = $request->get('client_id');

        // 1. Si se provee client_id, buscar si ese cliente tiene un vehículo sin placa
        if ($clientId) {
            $existing = Vehicle::where('client_id', $clientId)
                ->where(function ($q) {
                    $q->where('license_plate', 'like', '%SIN%PLACA%')
                        ->orWhere('license_plate', 'like', '%S/P%')
                        ->orWhere('model', 'like', '%SERVICIO GENERAL%');
                })
                ->with(['client:id,name,surname,full_name,n_document,email,phone,address'])
                ->first();

            if ($existing) {
                return response()->json([
                    'status' => 200,
                    'vehicle' => $existing,
                    'data' => $existing,
                ]);
            }
        }

        // 2. Buscar cualquier vehículo comodín general
        $defaultVehicle = Vehicle::where(function ($q) {
            $q->where('license_plate', 'SIN-PLACA')
                ->orWhere('license_plate', 'SINPLACA')
                ->orWhere('license_plate', 'S/P')
                ->orWhere('model', 'like', '%SERVICIO GENERAL%');
        })
        ->with(['client:id,name,surname,full_name,n_document,email,phone,address'])
        ->first();

        if (!$defaultVehicle) {
            $userId = auth()->id() ?? auth('api')->id() ?? \App\Models\User::first()?->id ?? 1;
            $targetClientId = $clientId ?: (\App\Models\Client\Client::first()?->id ?? 1);

            $defaultVehicle = Vehicle::create([
                'user_id' => $userId,
                'client_id' => $targetClientId,
                'license_plate' => 'SIN-PLACA',
                'brand' => 'GENÉRICO',
                'model' => 'SERVICIO GENERAL / SIN PLACA',
                'year' => (int)date('Y'),
                'color' => 'BLANCO',
                'vehicle_type' => 'liviano',
                'usage_type' => 'particular',
                'description' => 'Vehículo por defecto para servicios generales o sin placa',
                'status' => 1,
            ]);

            $defaultVehicle->load(['client:id,name,surname,full_name,n_document,email,phone,address']);
        }

        return response()->json([
            'status' => 200,
            'vehicle' => $defaultVehicle,
            'data' => $defaultVehicle,
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $cleanPlate = Vehicle::cleanPlate((string)$request->license_plate);
        $vehicle = Vehicle::find($id);

        if (!$vehicle) {
            return response()->json(['status' => 404, 'message' => 'No encontrado'], 404);
        }

        $exists = Vehicle::whereRaw("REPLACE(license_plate, '-', '') = ?", [$cleanPlate])
            ->where('id', '!=', $id)
            ->first();

        if ($exists) {
            $displayPlate = Vehicle::formatPlate($cleanPlate) ?: $cleanPlate;
            return response()->json([
                'status' => 422,
                'message' => 'El vehículo con la placa ' . $displayPlate . ' ya se encuentra registrado',
                'errors' => ['license_plate' => 'El vehículo con la placa ' . $displayPlate . ' ya se encuentra registrado'],
            ], 422);
        }

        $requestData = $request->all();
        $requestData['license_plate'] = $cleanPlate;

        // Extraer valores si el frontend los envía como objetos (comportamiento de Vuetify v-select / v-combobox)
        foreach (['vehicle_type', 'brand', 'color', 'usage_type'] as $field) {
            if (isset($requestData[$field]) && is_array($requestData[$field])) {
                $requestData[$field] = $requestData[$field]['value'] ?? $requestData[$field]['title'] ?? $requestData[$field];
            }
        }

        $requestData['brand'] = $this->normalizeBrandValue($requestData['brand'] ?? null);

        $validator = Validator::make($requestData, [
            'user_id' => 'required|exists:users,id',
            'client_id' => 'required|exists:clients,id',
            'license_plate' => [
                'required',
                'string',
                Rule::unique('vehicles')->ignore($id),
                'regex:/^([A-Z]{3}-?\d{3,4}|[A-Z]-?\d{3}[A-Z]|\d{4}-?[A-Z]{3}|SIN-PLACA|SIN PLACA|S\/P|S\/P-[A-Z0-9]+|SP-\d{3,4})$/i'
            ],
            'brand' => 'required',
            'model' => 'required|string|max:100',
            'year' => 'required|integer|min:1900|max:' . (date('Y') + 5),
            'color' => 'required',
            'vehicle_type' => 'required',
            'usage_type' => 'nullable|string|in:particular,taxi,comercial,pesado',
            'description' => 'nullable|string|max:1000',
            'status' => 'required|integer|in:1,2',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 422,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $requestData = $validator->validated();
        $vehicle->update($requestData);

        return response()->json([
            'status' => 200,
            'message' => 'Vehículo actualizado',
            'vehicle' => $vehicle->fresh('client'),
        ]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        $vehicle = Vehicle::find($id);

        if (!$vehicle) {
            return response()->json(['status' => 404, 'message' => 'No encontrado'], 404);
        }

        $vehicle->delete();

        return response()->json(['status' => 200, 'message' => 'Eliminado correctamente']);
    }
}
