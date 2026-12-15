<?php

namespace App\Http\Controllers\Product;

use App\Exports\Product\ProductDownloadExcel;
use App\Exports\Product\ProductStandardDownloadExcel;
use App\Http\Controllers\Controller;
use App\Http\Resources\Product\ProductCollection;
use App\Http\Resources\Product\ProductResource;
use App\Models\Config\ProductCategorie;
use App\Models\Config\Unit;
use App\Models\Config\Warehouse;
use App\Models\Supplier\Supplier;
use App\Models\Product\Product;
use App\Models\Config\Sucursale;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class ProductController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        try {
            // Obtener parámetros de búsqueda
            $search = $request->get('search', '');
            $categorie_id = $request->get('categorie_id');
            $warehouse_id = $request->get('warehouse_id');
            $unit_id = $request->get('unit_id');
            $disponibilidad = $request->get('disponibilidad');
            $is_gift = $request->get('is_gift');
            $supplier_id = $request->get('supplier_id');
            $inventory_status = $request->get('inventory_status');
            $usage_type = $request->get('usage_type');
            $page = $request->get('page', 1);
            $per_page = $request->get('per_page', 10);

            // Aplicar filtros usando el scope
            $products = Product::with(['categorie', 'warehouse', 'unit', 'supplier'])
                ->filterAdvance($search, $categorie_id, $warehouse_id, $unit_id, $disponibilidad, $is_gift, $supplier_id, $inventory_status, $usage_type)
                ->orderBy('id', 'desc')
                ->paginate($per_page, ['*'], 'page', $page);

            return response()->json([
                'status' => 200,
                'total' => $products->total(),
                'count' => $products->count(),
                'per_page' => $products->perPage(),
                'current_page' => $products->currentPage(),
                'total_pages' => $products->lastPage(),
                'from' => $products->firstItem(),
                'to' => $products->lastItem(),
                'has_more_pages' => $products->hasMorePages(),
                'next_page_url' => $products->nextPageUrl(),
                'prev_page_url' => $products->previousPageUrl(),
                'first_page_url' => $products->url(1),
                'last_page_url' => $products->url($products->lastPage()),
                'products' => ProductCollection::make($products),
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al obtener los productos',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Search products for autocomplete or lazy loading.
     */
    public function search(Request $request)
    {
        $search = trim($request->get('q', $request->get('search', '')));
        $sku = trim($request->get('sku', ''));
        $description = trim($request->get('description', ''));

        $query = Product::select([
            'id',
            'description',
            'sku',
            'code_aux',
            'item_type',
            'usage_type',
            'price_sale',
            'price',
            'is_taxable',
            'tax_rate',
            'stock',
            'purchase_price',
            'unit_id',
            'product_categorie_id',
            'warehouse_id',
            'brand',
            'uses',
            'imagen',
            'state'
        ])->with(['unit', 'categorie', 'warehouse']);

        $forWorkshop = $request->boolean('for_workshop', false) || $request->get('usage_type') === 'workshop_stock_unit';
        $includeAll = $request->boolean('include_all', false) || $request->boolean('include_workshop', false);

        if ($forWorkshop) {
            $query->workshopSupplies();
        } elseif (!$includeAll) {
            // Regla de integridad: En el POS y ventas regulares se excluyen los insumos internos de taller
            $query->forSale();
        }

        if (!empty($sku)) {
            $cleanSku = str_replace(['-', ' ', '_', '.'], '', $sku);
            $segments = array_filter(preg_split('/[^a-zA-Z0-9]+/', $sku), fn($p) => strlen($p) > 0);

            $query->where(function ($q) use ($sku, $cleanSku, $segments) {
                $q->where('sku', 'like', "%{$sku}%")
                    ->orWhere('code_aux', 'like', "%{$sku}%");

                if (strlen($cleanSku) >= 2) {
                    $q->orWhereRaw("REPLACE(REPLACE(REPLACE(sku, '-', ''), ' ', ''), '_', '') LIKE ?", ["%{$cleanSku}%"])
                        ->orWhereRaw("REPLACE(REPLACE(REPLACE(code_aux, '-', ''), ' ', ''), '_', '') LIKE ?", ["%{$cleanSku}%"]);
                }

                if (count($segments) > 1) {
                    $q->orWhere(function ($sq) use ($segments) {
                        foreach ($segments as $seg) {
                            $cleanSeg = ltrim($seg, '0');
                            $sq->where(function ($inner) use ($seg, $cleanSeg) {
                                $inner->where('sku', 'like', "%{$seg}%")
                                    ->orWhere('code_aux', 'like', "%{$seg}%");
                                if (strlen($cleanSeg) >= 1) {
                                    $inner->orWhere('sku', 'like', "%{$cleanSeg}%")
                                        ->orWhere('code_aux', 'like', "%{$cleanSeg}%");
                                }
                            });
                        }
                    });
                }
            });
        } elseif (!empty($description)) {
            $words = array_filter(explode(' ', preg_replace('/\s+/', ' ', $description)));
            if (count($words) > 1) {
                $query->where(function ($q) use ($words) {
                    foreach ($words as $w) {
                        $q->where('description', 'like', "%{$w}%");
                    }
                });
            } else {
                $query->where('description', 'like', "%{$description}%");
            }
        } elseif (strlen($search) >= 1) {
            $words = array_filter(explode(' ', preg_replace('/\s+/', ' ', $search)));
            $cleanSearch = str_replace(['-', ' ', '_', '.'], '', $search);
            $segments = array_filter(preg_split('/[^a-zA-Z0-9]+/', $search), fn($p) => strlen($p) > 0);

            $query->where(function ($q) use ($search, $words, $cleanSearch, $segments) {
                $q->where('sku', 'like', "%{$search}%")
                    ->orWhere('code_aux', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('brand', 'like', "%{$search}%")
                    ->orWhere('uses', 'like', "%{$search}%");

                if (strlen($cleanSearch) >= 2) {
                    $q->orWhereRaw("REPLACE(REPLACE(REPLACE(sku, '-', ''), ' ', ''), '_', '') LIKE ?", ["%{$cleanSearch}%"])
                        ->orWhereRaw("REPLACE(REPLACE(REPLACE(code_aux, '-', ''), ' ', ''), '_', '') LIKE ?", ["%{$cleanSearch}%"]);
                }

                if (count($words) > 1) {
                    $q->orWhere(function ($wq) use ($words) {
                        foreach ($words as $w) {
                            $wq->where(function ($inner) use ($w) {
                                $inner->where('description', 'like', "%{$w}%")
                                    ->orWhere('sku', 'like', "%{$w}%")
                                    ->orWhere('brand', 'like', "%{$w}%");
                            });
                        }
                    });
                }

                if (count($segments) > 1) {
                    $q->orWhere(function ($sq) use ($segments) {
                        foreach ($segments as $seg) {
                            $cleanSeg = ltrim($seg, '0');
                            $sq->where(function ($inner) use ($seg, $cleanSeg) {
                                $inner->where('sku', 'like', "%{$seg}%")
                                    ->orWhere('code_aux', 'like', "%{$seg}%")
                                    ->orWhere('description', 'like', "%{$seg}%");
                                if (strlen($cleanSeg) >= 1) {
                                    $inner->orWhere('sku', 'like', "%{$cleanSeg}%")
                                        ->orWhere('code_aux', 'like', "%{$cleanSeg}%");
                                }
                            });
                        }
                    });
                }
            });
        } else {
            $limit = (int) $request->get('limit', 5);
            if ($limit <= 0) {
                $limit = 5;
            }
            $products = $query->orderBy('id', 'desc')->limit($limit)->get();

            return response()->json([
                'status' => 200,
                'data' => $products,
            ]);
        }

        $products = $query->orderBy('id', 'desc')->limit(30)->get();

        return response()->json([
            'status' => 200,
            'data' => $products,
        ]);
    }

    public function config()
    {
        try {
            $categories = ProductCategorie::where('state', 1)
                ->select('id', 'title')
                ->orderBy('title', 'asc')
                ->get();

            $suppliers = Supplier::select('id', 'name')
                ->orderBy('name', 'asc')
                ->get();

            $warehouses = Warehouse::where('state', 1)
                ->select('id', 'name')
                ->orderBy('name', 'asc')
                ->get();

            if ($warehouses->isEmpty()) {
                $warehouses = Warehouse::select('id', 'name')->orderBy('name', 'asc')->get();
            }

            $units = Unit::where('state', 1)
                ->selectRaw('MIN(id) as id, name')
                ->orderBy('name', 'asc')
                ->groupBy('name')
                ->get();

            $brands = Product::whereNotNull('brand')
                ->where('brand', '!=', '')
                ->distinct()
                ->orderBy('brand', 'asc')
                ->pluck('brand');

            return response()->json([
                'status' => 200,
                'message' => 'Configuración obtenida exitosamente',
                'data' => [
                    'categories' => $categories,
                    'suppliers' => $suppliers,
                    'warehouses' => $warehouses,
                    'units' => $units,
                    'brands' => $brands,
                ]
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al obtener la configuración',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Obtener listado dinámico de marcas existentes desde la base de datos
     */
    public function brands(Request $request)
    {
        try {
            $categorieId = $request->get('categorie_id');
            $query = Product::whereNotNull('brand')->where('brand', '!=', '');

            if ($categorieId) {
                $query->where('product_categorie_id', $categorieId);
            }

            $brands = $query->distinct()->orderBy('brand', 'asc')->pluck('brand');

            return response()->json([
                'status' => 200,
                'data' => $brands,
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al obtener marcas de productos',
                'error' => $th->getMessage(),
            ], 500);
        }
    }
    public function download_excel(Request $request)
    {
        try {
            // Obtener parámetros de búsqueda y formato
            $format = $request->get('format', 'category'); // 'category' o 'standard'
            $search = $request->get('search', '');
            $categorie_id = $request->get('categorie_id');
            $warehouse_id = $request->get('warehouse_id');
            $unit_id = $request->get('unit_id');
            $disponibilidad = $request->get('disponibilidad');
            $is_gift = $request->get('is_gift');
            $supplier_id = $request->get('supplier_id');

            // Aplicar filtros usando el scope - EXCLUIR SERVICIOS DE TALLER (item_type != 2)
            $products = Product::with(['categorie', 'warehouse', 'unit', 'supplier'])
                ->where('item_type', '!=', 2)
                ->filterAdvance($search, $categorie_id, $warehouse_id, $unit_id, $disponibilidad, $is_gift, $supplier_id)
                ->orderBy('product_categorie_id', 'asc')
                ->orderBy('description', 'asc')
                ->get();

            if ($format === 'standard') {
                return Excel::download(
                    new ProductStandardDownloadExcel($products),
                    'productos_formato_estandar_' . date('Y-m-d') . '.xlsx'
                );
            }

            // Agrupar productos por nombre de categoría para reporte categorizado
            $groupedProducts = $products->groupBy(function ($product) {
                return $product->categorie ? mb_strtoupper(trim($product->categorie->title), 'UTF-8') : 'SIN CATEGORÍA';
            })->sortKeys();

            $totalProducts = $products->count();
            $totalStock = (float) $products->sum('stock');

            return Excel::download(
                new ProductDownloadExcel($groupedProducts, $totalProducts, $totalStock),
                'reporte_productos_por_categoria_' . date('Y-m-d') . '.xlsx'
            );
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al obtener los productos',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    public function download_pdf(Request $request)
    {
        try {
            $search = $request->get('search', '');
            $categorie_id = $request->get('categorie_id');
            $warehouse_id = $request->get('warehouse_id');
            $unit_id = $request->get('unit_id');
            $disponibilidad = $request->get('disponibilidad');
            $is_gift = $request->get('is_gift');
            $supplier_id = $request->get('supplier_id');

            // Aplicar filtros usando el scope - EXCLUIR SERVICIOS DE TALLER (item_type != 2)
            $products = Product::with(['categorie', 'warehouse', 'unit', 'supplier'])
                ->where('item_type', '!=', 2)
                ->filterAdvance($search, $categorie_id, $warehouse_id, $unit_id, $disponibilidad, $is_gift, $supplier_id)
                ->orderBy('product_categorie_id', 'asc')
                ->orderBy('description', 'asc')
                ->get();

            // Agrupar productos por nombre de categoría
            $groupedProducts = $products->groupBy(function ($product) {
                return $product->categorie ? mb_strtoupper(trim($product->categorie->title), 'UTF-8') : 'SIN CATEGORÍA';
            })->sortKeys();

            $sucursal = Sucursale::first();

            $totalProducts = $products->count();
            $totalStock = (float) $products->sum('stock');
            $totalCategories = $groupedProducts->count();

            $selectedCategory = $categorie_id ? ProductCategorie::find($categorie_id) : null;
            $selectedWarehouse = $warehouse_id ? Warehouse::find($warehouse_id) : null;

            $pdf = Pdf::loadView('product.product_pdf_by_category', compact(
                'groupedProducts',
                'products',
                'sucursal',
                'totalProducts',
                'totalStock',
                'totalCategories',
                'search',
                'selectedCategory',
                'selectedWarehouse'
            ))->setPaper('letter', 'portrait');

            return $pdf->stream('reporte_productos_por_categoria_' . date('Y-m-d_His') . '.pdf');
        } catch (\Throwable $th) {
            Log::error('Error al generar PDF de productos por categoría: ' . $th->getMessage());
            return response()->json([
                'status' => 500,
                'message' => 'Error al generar el reporte PDF',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    public function import_excel(Request $request)
    {
        $request->validate([
            'excel' => 'required|file|mimes:xlsx,xls,csv',
        ]);
        try {
            if (!$request->hasFile('excel')) {
                return response()->json([
                    'status' => 400,
                    'message' => 'No se ha proporcionado ningún archivo',
                ], 400);
            }

            $file = $request->file('excel');

            if (!$file->isValid()) {
                return response()->json([
                    'status' => 400,
                    'message' => 'Archivo no válido',
                ], 400);
            }

            Excel::import(new \App\Imports\Product\ImportProductsWorkbook, $file);

            return response()->json([
                'status' => 200,
                'message' => 'Productos importados exitosamente',
            ]);
        } catch (\Maatwebsite\Excel\Validators\ValidationException $e) {
            $failures = $e->failures();
            $errors = [];
            foreach ($failures as $failure) {
                $errors[] = "Fila {$failure->row()} (Columna {$failure->attribute()}): " . implode(', ', $failure->errors());
            }
            return response()->json([
                'status' => 422,
                'message' => 'Errores de validación en el archivo Excel',
                'error' => implode(' | ', $errors),
                'errors' => $errors,
            ], 422);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al importar los productos',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * GET /api/products/import-template
     * Descarga el formato oficial de Excel (.xlsx) para importación masiva de productos.
     */
    public function downloadImportTemplate()
    {
        $service = app(\App\Services\Product\ProductExcelTemplateService::class);
        $spreadsheet = $service->buildTemplateSpreadsheet();
        $filename = 'Formato_Importacion_Productos.xlsx';

        return response()->streamDownload(function () use ($spreadsheet) {
            $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        try {
            $cleanDesc = trim($request->description ?? '');
            $cleanSku = !empty(trim((string) ($request->sku ?? ''))) ? trim((string) $request->sku) : null;
            $request->merge([
                'sku' => $cleanSku,
                'description' => $cleanDesc,
            ]);

            // Validar que el SKU no exista
            if ($cleanSku) {
                $is_product_sku_exists = Product::whereRaw('LOWER(TRIM(sku)) = ?', [strtolower($cleanSku)])->first();
                if ($is_product_sku_exists) {
                    $skuMessage = "El código (SKU) '{$cleanSku}' ya existe en la base de datos (asignado a: {$is_product_sku_exists->description}).";
                    return response()->json([
                        'status' => 422,
                        'message' => $skuMessage,
                        'message_text' => $skuMessage,
                        'errors' => [
                            'sku' => ["El código (SKU) '{$cleanSku}' ya existe en la base de datos."]
                        ]
                    ], 422);
                }
            }

            // Validar que el producto no exista por descripción
            if (!empty($cleanDesc)) {
                $is_product_exists = Product::whereRaw('LOWER(TRIM(description)) = ?', [strtolower($cleanDesc)])->first();
                if ($is_product_exists) {
                    $descMessage = "El nombre/descripción '{$cleanDesc}' ya existe en la base de datos (SKU: {$is_product_exists->sku}).";
                    return response()->json([
                        'status' => 422,
                        'message' => $descMessage,
                        'message_text' => $descMessage,
                        'errors' => [
                            'description' => ["El nombre del producto ya existe en la base de datos."]
                        ]
                    ], 422);
                }
            }

            $customMessages = [
                'description.required' => 'La descripción o nombre del producto es obligatoria.',
                'description.max' => 'La descripción no puede superar los 500 caracteres.',
                'sku.unique' => "El código (SKU) ingresado ya existe en la base de datos.",
                'sku.max' => 'El código SKU no puede superar los 50 caracteres.',
                'product_categorie_id.required' => 'Debe seleccionar una categoría para el producto.',
                'product_categorie_id.exists' => 'La categoría seleccionada no es válida.',
                'price.required' => 'El precio de venta es obligatorio.',
                'price.numeric' => 'El precio debe ser un valor numérico.',
                'price_sale.required' => 'El precio de venta al público es obligatorio.',
                'purchase_price.required_if' => 'El costo/precio de compra es obligatorio para productos físicos.',
                'stock.required_if' => 'El stock inicial es obligatorio para productos físicos.',
                'min_stock.required_if' => 'El stock mínimo es obligatorio para productos físicos.',
                'max_stock.required_if' => 'El stock máximo es obligatorio para productos físicos.',
                'tax_rate.required' => 'El porcentaje de IVA es obligatorio.',
                'is_taxable.required' => 'Debe especificar si el producto grava IVA.',
                'imagen.image' => 'El archivo seleccionado debe ser una imagen válida (PNG, JPG, WEBP).',
                'imagen.max' => 'La imagen no puede superar los 2MB de peso.',
            ];

            // Validar campos requeridos
            $data = $request->validate([
                'description' => 'required|string|max:500',
                'sku' => ['nullable', 'string', 'max:50', Rule::unique('products', 'sku')->whereNull('deleted_at')],
                'code_aux' => 'nullable|string|max:100',
                'uses' => 'nullable|string|max:255',
                'product_categorie_id' => 'required|integer|exists:product_categories,id',
                'warehouse_id' => 'nullable|integer|exists:warehouses,id',
                'unit_id' => 'nullable|integer|exists:units,id',
                'supplier_id' => 'nullable|integer|exists:suppliers,id',
                'price' => 'required|numeric|min:0',
                'price_sale' => 'required|numeric|min:0',
                'purchase_price' => 'required_if:item_type,1|nullable|numeric|min:0',
                'tax_rate' => 'required|numeric|min:0|max:100',
                'max_discount' => 'required|numeric|min:0',
                'discount_percentage' => 'required|numeric|min:0|max:100',
                'brand' => 'nullable|string|max:100',
                'stock' => 'required_if:item_type,1|nullable|numeric|min:0',
                'item_type' => 'required|integer|min:1|max:99',
                'min_stock' => 'required_if:item_type,1|nullable|numeric|min:0',
                'max_stock' => 'required_if:item_type,1|nullable|numeric|min:0',
                'is_taxable' => 'required|integer|in:1,2',
                'is_gift' => 'required|integer|in:1,2',
                'notes' => 'nullable|string|max:2000',
                'state' => 'required|integer|in:1,2',
                'imagen' => 'nullable|image|max:2048',
            ], $customMessages);

            if (array_key_exists('sku', $data)) {
                $data['sku'] = !empty(trim((string) $data['sku'])) ? trim((string) $data['sku']) : null;
            }

            // Sanitizar valores si es servicio (item_type = 2)

            if ($data['item_type'] == 2) {
                $data['stock'] = 0.00;
                $data['min_stock'] = 0.00;
                $data['max_stock'] = 0.00;
                $data['purchase_price'] = 0.00;
                $data['warehouse_id'] = $request->input('warehouse_id', 1) ?: 1;
                $data['imagen'] = null;
            }

            // Si es un archivo, no lo pasamos en el create para evitar conflictos con el objeto UploadedFile
            if ($request->hasFile('imagen')) {
                unset($data['imagen']);
            }

            // Crear o restaurar el producto si estaba en papelera
            Log::info('Creating product with data:', $data);
            $existingProduct = !empty($data['sku']) ? Product::onlyTrashed()->where('sku', $data['sku'])->first() : null;
            if ($existingProduct) {
                $existingProduct->restore();
                $existingProduct->update($data);
                $product = $existingProduct;
            } else {
                $product = Product::create($data);
            }
            Log::info('Product created successfully:', ['id' => $product->id, 'description' => $product->description]);

            // Manejar la imagen si se envía
            if ($request->hasFile('imagen') && $request->input('item_type') != 2) {
                Log::info('Image file detected:', ['filename' => $request->file('imagen')->getClientOriginalName()]);
                $path = Storage::putFile('products', $request->file('imagen'));
                $product->update([
                    'imagen' => $path,
                ]);
                Log::info('Image saved:', ['path' => $path]);
            }

            $response = [
                'status' => 200,
                'message' => 'Producto creado exitosamente',
                'product' => new ProductResource($product),
            ];

            Log::info('Final response prepared:', $response);
            return response()->json($response);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $allErrors = $e->validator->errors()->all();
            $firstError = count($allErrors) > 0 ? $allErrors[0] : 'Error de validación en los datos';
            return response()->json([
                'status' => 422,
                'message' => $firstError,
                'message_text' => $firstError,
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al crear el producto: ' . $th->getMessage(),
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        try {
            $product = Product::with(['categorie', 'warehouse', 'unit', 'supplier'])
                ->findOrFail($id);

            return response()->json([
                'status' => 200,
                'message' => 'Producto obtenido exitosamente',
                'product' => new ProductResource($product),
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'status' => 404,
                'message' => 'Producto no encontrado',
                'error' => 'El producto con ID ' . $id . ' no existe',
            ], 404);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al obtener el producto',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        try {
            $product = Product::findOrFail($id);

            $cleanSku = !empty(trim((string) ($request->sku ?? ''))) ? trim((string) $request->sku) : null;
            $cleanDesc = !empty(trim((string) ($request->description ?? ''))) ? trim((string) $request->description) : null;
            $request->merge([
                'sku' => $cleanSku,
                'description' => $cleanDesc,
            ]);

            if ($cleanSku && $cleanSku !== $product->sku) {
                $is_product_sku_exists = Product::whereRaw('LOWER(TRIM(sku)) = ?', [strtolower($cleanSku)])
                    ->where('id', '!=', $id)
                    ->first();
                if ($is_product_sku_exists) {
                    $skuMessage = "El código (SKU) '{$cleanSku}' ya existe en la base de datos (asignado a: {$is_product_sku_exists->description}).";
                    return response()->json([
                        'status' => 422,
                        'message' => $skuMessage,
                        'message_text' => $skuMessage,
                        'errors' => [
                            'sku' => ["El código (SKU) '{$cleanSku}' ya existe en la base de datos."]
                        ]
                    ], 422);
                }
            }

            $cleanDesc = $request->description ? trim($request->description) : null;
            if ($cleanDesc && $cleanDesc !== $product->description) {
                $is_product_exists = Product::whereRaw('LOWER(TRIM(description)) = ?', [strtolower($cleanDesc)])
                    ->where('id', '!=', $id)
                    ->first();
                if ($is_product_exists) {
                    $descMessage = "El nombre/descripción '{$cleanDesc}' ya existe en otro producto (SKU: {$is_product_exists->sku}).";
                    return response()->json([
                        'status' => 422,
                        'message' => $descMessage,
                        'message_text' => $descMessage,
                        'errors' => [
                            'description' => ["El nombre del producto ya existe en la base de datos."]
                        ]
                    ], 422);
                }
            }

            $customMessages = [
                'description.required' => 'La descripción o nombre del producto es obligatoria.',
                'description.max' => 'La descripción no puede superar los 500 caracteres.',
                'sku.unique' => "El código (SKU) ingresado ya existe en la base de datos.",
                'sku.max' => 'El código SKU no puede superar los 50 caracteres.',
                'product_categorie_id.required' => 'Debe seleccionar una categoría para el producto.',
                'product_categorie_id.exists' => 'La categoría seleccionada no es válida.',
                'price.required' => 'El precio de venta es obligatorio.',
                'price.numeric' => 'El precio debe ser un valor numérico.',
                'price_sale.required' => 'El precio de venta al público es obligatorio.',
                'purchase_price.required_if' => 'El costo/precio de compra es obligatorio para productos físicos.',
                'stock.required_if' => 'El stock inicial es obligatorio para productos físicos.',
                'min_stock.required_if' => 'El stock mínimo es obligatorio para productos físicos.',
                'max_stock.required_if' => 'El stock máximo es obligatorio para productos físicos.',
                'tax_rate.required' => 'El porcentaje de IVA es obligatorio.',
                'is_taxable.required' => 'Debe especificar si el producto grava IVA.',
                'imagen.image' => 'El archivo seleccionado debe ser una imagen válida (PNG, JPG, WEBP).',
                'imagen.max' => 'La imagen no puede superar los 2MB de peso.',
            ];

            $data = $request->validate([
                'description' => 'required|string|max:500',
                'sku' => ['nullable', 'string', 'max:50', Rule::unique('products', 'sku')->ignore($id)->whereNull('deleted_at')],
                'code_aux' => 'nullable|string|max:100',
                'uses' => 'nullable|string|max:255',
                'product_categorie_id' => 'required|integer|exists:product_categories,id',
                'warehouse_id' => 'nullable|integer|exists:warehouses,id',
                'unit_id' => 'nullable|integer|exists:units,id',
                'supplier_id' => 'nullable|integer|exists:suppliers,id',
                'price' => 'required|numeric|min:0',
                'price_sale' => 'required|numeric|min:0',
                'purchase_price' => 'required_if:item_type,1|nullable|numeric|min:0',
                'tax_rate' => 'required|numeric|min:0|max:100',
                'max_discount' => 'required|numeric|min:0',
                'discount_percentage' => 'required|numeric|min:0|max:100',
                'brand' => 'nullable|string|max:100',
                'stock' => 'required_if:item_type,1|nullable|numeric|min:0',
                'item_type' => 'required|integer|min:1|max:99',
                'min_stock' => 'required_if:item_type,1|nullable|numeric|min:0',
                'max_stock' => 'required_if:item_type,1|nullable|numeric|min:0',
                'is_taxable' => 'required|integer|in:1,2',
                'is_gift' => 'required|integer|in:1,2',
                'notes' => 'nullable|string|max:2000',
                'state' => 'required|integer|in:1,2',
                'imagen' => 'nullable|image|max:2048',
            ], $customMessages);

            // Sanitizar valores si es servicio (item_type = 2)

            if ($request->input('item_type') == 2 || $product->item_type == 2) {
                $data['stock'] = 0.00;
                $data['min_stock'] = 0.00;
                $data['max_stock'] = 0.00;
                $data['purchase_price'] = 0.00;
                $data['warehouse_id'] = $request->input('warehouse_id', 1) ?: 1;
                $data['imagen'] = null;

                // Si es servicio, no se permite modificar la categoría ni el stock
                if ($product->item_type == 2) {
                    $data['product_categorie_id'] = $product->product_categorie_id;
                }

                // Eliminar archivo físico anterior si existía
                if ($product->imagen) {
                    Storage::delete($product->imagen);
                }
            }

            // Si es un archivo, no lo pasamos en el update principal
            if ($request->hasFile('imagen')) {
                unset($data['imagen']);
            }

            if (array_key_exists('sku', $data)) {
                $data['sku'] = !empty(trim((string) $data['sku'])) ? trim((string) $data['sku']) : null;
            }

            // Gestión de estado de inventariado (Solo Superadmin y Administrador)
            if ($request->has('is_inventoried')) {
                $authUser = auth('api')->user() ?? auth()->user();
                $canManageInventory = $authUser && (
                    $authUser->hasRole(['Super-Admin', 'Admin', 'Administrador']) ||
                    (int) $authUser->role_id === 1 ||
                    in_array(strtolower($authUser->role?->name ?? ''), ['super-admin', 'superadmin', 'admin', 'administrador'])
                );

                if ($canManageInventory) {
                    $rawVal = $request->input('is_inventoried');
                    $isInventoried = filter_var($rawVal, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                    if ($isInventoried === null) {
                        $isInventoried = in_array((string) $rawVal, ['1', 'true', 'yes'], true);
                    }

                    if ($isInventoried) {
                        // Si se marca como inventariado y no tenía fecha previa, asignar now()
                        if (empty($product->inventoried_at)) {
                            $data['inventoried_at'] = now();
                        }
                    } else {
                        // Si se desmarca, resetear a null
                        $data['inventoried_at'] = null;
                    }
                }
            }

            $product->update($data);

            if ($request->hasFile('imagen') && $request->input('item_type') != 2) {
                if ($product->imagen) {
                    Storage::delete($product->imagen);
                }

                $path = Storage::putFile('products', $request->file('imagen'));
                $product->update([
                    'imagen' => $path,
                ]);
            }

            $product->load(['categorie', 'warehouse', 'unit', 'supplier']);

            return response()->json([
                'status' => 200,
                'message' => 'Producto actualizado exitosamente',
                'product' => new ProductResource($product),
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $allErrors = $e->validator->errors()->all();
            $firstError = count($allErrors) > 0 ? $allErrors[0] : 'Error de validación en los datos';
            return response()->json([
                'status' => 422,
                'message' => $firstError,
                'message_text' => $firstError,
                'errors' => $e->errors(),
            ], 422);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'status' => 404,
                'message' => 'Producto no encontrado',
                'message_text' => 'Producto no encontrado',
                'error' => 'El producto con ID ' . $id . ' no existe',
            ], 404);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al actualizar el producto: ' . $th->getMessage(),
                'message_text' => 'Error al actualizar el producto: ' . $th->getMessage(),
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        try {
            $product = Product::findOrFail($id);

            // Eliminar imagen si existe
            /* if ($product->imagen) {
                Storage::delete($product->imagen);
            } */

            // Eliminar el producto (soft delete)
            $product->delete();

            return response()->json([
                'message' => 200,
                'message_text' => 'Producto eliminado exitosamente',
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'message' => 404,
                'message_text' => 'Producto no encontrado',
                'error' => 'El producto con ID ' . $id . ' no existe',
            ], 404);
        } catch (\Throwable $th) {
            return response()->json([
                'message' => 500,
                'message_text' => 'Error al eliminar el producto',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * POST /api/products/xml-catalog/parse
     * Lee un XML de factura SRI para vista previa de catálogo (sin compras, sin kardex, sin bancos).
     */
    public function parseXmlCatalog(Request $request)
    {
        $request->validate([
            'xml' => 'required|file|max:10240',
        ], [
            'xml.required' => 'Debe seleccionar un archivo XML de factura.',
            'xml.file' => 'El archivo enviado no es válido.',
            'xml.max' => 'El archivo XML no puede superar los 10 MB.',
        ]);

        try {
            $file = $request->file('xml');
            $content = file_get_contents($file->getRealPath());

            if ($content === false || trim($content) === '') {
                return response()->json([
                    'status' => 422,
                    'message' => 'El archivo XML está vacío o no pudo leerse.',
                ], 422);
            }

            $service = app(\App\Services\Product\XmlCatalogImportService::class);
            $parsed = $service->parseXmlForCatalog($content);

            return response()->json([
                'status' => 200,
                'message' => 'XML leído correctamente para revisión de catálogo.',
                'data' => $parsed,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 422,
                'message' => $e->getMessage() ?: 'Error al procesar el archivo XML.',
            ], 422);
        }
    }

    /**
     * POST /api/products/xml-catalog/store
     * Guarda productos nuevos y actualiza existentes EXCLUSIVAMENTE en el catálogo `products`.
     * No crea facturas/compras, no registra Kardex ni afecta cuentas bancarias.
     */
    public function storeXmlCatalog(Request $request)
    {
        $validated = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.description' => 'required|string|max:500',
            'items.*.sku' => 'nullable|string|max:50',
            'items.*.code_aux' => 'nullable|string|max:100',
            'items.*.existing_product_id' => 'nullable|integer',
            'items.*.product_categorie_id' => 'nullable|integer|exists:product_categories,id',
            'items.*.warehouse_id' => 'nullable|integer|exists:warehouses,id',
            'items.*.unit_id' => 'nullable|integer|exists:units,id',
            'items.*.supplier_id' => 'nullable|integer|exists:suppliers,id',
            'items.*.brand' => 'nullable|string|max:100',
            'items.*.new_stock' => 'required|numeric|min:0',
            'items.*.purchase_price' => 'required|numeric|min:0',
            'items.*.price_sale' => 'required|numeric|min:0',
            'items.*.max_discount' => 'nullable|numeric|min:0',
            'items.*.tax_rate' => 'nullable|numeric|min:0|max:100',
            'items.*.is_taxable' => 'nullable|integer|in:1,2',
            'defaults' => 'nullable|array',
            'defaults.product_categorie_id' => 'nullable|integer|exists:product_categories,id',
            'defaults.warehouse_id' => 'nullable|integer|exists:warehouses,id',
            'defaults.unit_id' => 'nullable|integer|exists:units,id',
            'defaults.supplier_id' => 'nullable|integer|exists:suppliers,id',
            'defaults.brand' => 'nullable|string|max:100',
            'defaults.invoice_number' => 'nullable|string|max:100',
        ], [
            'items.required' => 'Debe seleccionar al menos un producto para guardar.',
            'items.min' => 'Debe seleccionar al menos un producto para guardar.',
        ]);

        try {
            $service = app(\App\Services\Product\XmlCatalogImportService::class);
            $summary = $service->storeCatalogItems(
                $validated['items'],
                $validated['defaults'] ?? []
            );

            $message = sprintf(
                'Catálogo actualizado: %d producto(s) creado(s) y %d existente(s) actualizado(s).',
                $summary['created'],
                $summary['updated']
            );

            return response()->json([
                'status' => 200,
                'message' => $message,
                'summary' => $summary,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al guardar productos en el catálogo: ' . $e->getMessage(),
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
