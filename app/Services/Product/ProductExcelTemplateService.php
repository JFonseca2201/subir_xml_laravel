<?php

namespace App\Services\Product;

use App\Models\Config\ProductCategorie;
use App\Models\Config\Unit;
use App\Models\Config\Warehouse;
use App\Models\Supplier\Supplier;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

class ProductExcelTemplateService
{
    public const TEMPLATE_SHEET_NAME = 'Plantilla Productos';
    public const GUIDE_SHEET_NAME = 'Guia y Catalogos';

    /**
     * Genera el archivo Excel (.xlsx) oficial de formato para importación masiva de productos,
     * 100% alineado con las columnas y validaciones de App\Imports\Product\ImportProducts.
     */
    public function buildTemplateSpreadsheet(): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();

        // Datos reales de la BD para ejemplos válidos y hoja de referencia
        $categories = ProductCategorie::where('state', 1)->orderBy('title', 'asc')->get(['id', 'title']);
        $warehouses = Warehouse::where('state', 1)->orderBy('name', 'asc')->get(['id', 'name']);
        if ($warehouses->isEmpty()) {
            $warehouses = Warehouse::orderBy('name', 'asc')->get(['id', 'name']);
        }
        $units = Unit::where('state', 1)->orderBy('name', 'asc')->get(['id', 'name'])->unique(fn ($u) => mb_strtolower(trim($u->name), 'UTF-8'))->values();
        if ($units->isEmpty()) {
            $units = Unit::orderBy('name', 'asc')->get(['id', 'name']);
        }
        $suppliers = Supplier::orderBy('name', 'asc')->get(['id', 'name', 'ruc']);

        $sampleCategory = $categories->first()?->title ?? 'REPUESTOS';
        $sampleWarehouse = $warehouses->first()?->name ?? 'BODEGA PRINCIPAL';
        $sampleUnit = ($units->first(fn ($u) => str_contains(strtoupper($u->name), 'UNIDAD')) ?? $units->first())?->name ?? 'UNIDAD';
        $sampleSupplierId = $suppliers->first()?->id ?? '';

        // ============================================================
        // HOJA 1: Plantilla Productos (Fila 1 = encabezados exactos)
        // ============================================================
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(self::TEMPLATE_SHEET_NAME);

        $columns = [
            ['col' => 'A', 'key' => 'description', 'required' => true, 'width' => 42, 'desc' => 'Nombre o descripción del producto (OBLIGATORIO, único).'],
            ['col' => 'B', 'key' => 'sku', 'required' => false, 'width' => 18, 'desc' => 'Código principal / SKU único (opcional).'],
            ['col' => 'C', 'key' => 'code_aux', 'required' => false, 'width' => 16, 'desc' => 'Código auxiliar o referencia alterna (opcional).'],
            ['col' => 'D', 'key' => 'uses', 'required' => false, 'width' => 26, 'desc' => 'Aplicaciones o vehículos compatibles (opcional).'],
            ['col' => 'E', 'key' => 'categoria', 'required' => true, 'width' => 22, 'desc' => 'Nombre de categoría (OBLIGATORIO; si no existe, se crea automáticamente).'],
            ['col' => 'F', 'key' => 'almacen', 'required' => false, 'width' => 22, 'desc' => 'Nombre exacto del almacén registrado (ver hoja "Guia y Catalogos").'],
            ['col' => 'G', 'key' => 'unidad', 'required' => false, 'width' => 15, 'desc' => 'Nombre exacto de la unidad registrada (ej. UNIDAD).'],
            ['col' => 'H', 'key' => 'supplier_id', 'required' => false, 'width' => 13, 'desc' => 'ID numérico del proveedor (ver hoja "Guia y Catalogos"; dejar vacío si no aplica).'],
            ['col' => 'I', 'key' => 'purchase_price', 'required' => false, 'width' => 15, 'desc' => 'Costo o precio de compra unitario sin IVA (ej. 20.00).'],
            ['col' => 'J', 'key' => 'price', 'required' => true, 'width' => 13, 'desc' => 'Precio base / PVP (OBLIGATORIO, numérico, ej. 29.00).'],
            ['col' => 'K', 'key' => 'price_sale', 'required' => false, 'width' => 13, 'desc' => 'Precio de venta al público (PVP). Si se omite, toma el valor de "price".'],
            ['col' => 'L', 'key' => 'tax_rate', 'required' => false, 'width' => 11, 'desc' => 'Porcentaje de IVA (ej. 15 o 0).'],
            ['col' => 'M', 'key' => 'max_discount', 'required' => false, 'width' => 14, 'desc' => 'Descuento máximo permitido en dólares por unidad (ej. 4.50).'],
            ['col' => 'N', 'key' => 'discount_percentage', 'required' => false, 'width' => 18, 'desc' => 'Porcentaje equivalente de descuento máximo sobre el PVP (ej. 15.52).'],
            ['col' => 'O', 'key' => 'marca', 'required' => false, 'width' => 16, 'desc' => 'Marca comercial del producto (ej. IBUKI, KYB, RECORD).'],
            ['col' => 'P', 'key' => 'stock', 'required' => false, 'width' => 11, 'desc' => 'Stock inicial del producto (ej. 0, 4, 10).'],
            ['col' => 'Q', 'key' => 'item_type', 'required' => false, 'width' => 13, 'desc' => 'Tipo de ítem: "Producto" o "Servicio".'],
            ['col' => 'R', 'key' => 'min_stock', 'required' => false, 'width' => 12, 'desc' => 'Stock mínimo de alerta (ej. 1).'],
            ['col' => 'S', 'key' => 'max_stock', 'required' => false, 'width' => 12, 'desc' => 'Stock máximo sugerido (ej. 10).'],
            ['col' => 'T', 'key' => 'is_taxable', 'required' => false, 'width' => 12, 'desc' => '¿Grava IVA?: "Si" o "No".'],
            ['col' => 'U', 'key' => 'is_gift', 'required' => false, 'width' => 10, 'desc' => '¿Es regalo?: "Si" o "No" (por defecto No).'],
            ['col' => 'V', 'key' => 'notes', 'required' => false, 'width' => 28, 'desc' => 'Observaciones o notas internas del producto (opcional).'],
            ['col' => 'W', 'key' => 'state', 'required' => false, 'width' => 12, 'desc' => 'Estado del producto: "Activo" o "Inactivo".'],
        ];

        foreach ($columns as $colDef) {
            $cell = $colDef['col'] . '1';
            $sheet->setCellValue($cell, $colDef['key']);
            $sheet->getColumnDimension($colDef['col'])->setWidth($colDef['width']);

            $bgColor = $colDef['required'] ? 'FF4338CA' : 'FF1E293B';
            $sheet->getStyle($cell)->applyFromArray([
                'font' => [
                    'bold' => true,
                    'size' => 10,
                    'color' => ['argb' => 'FFFFFFFF'],
                ],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['argb' => $bgColor],
                ],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                    'vertical' => Alignment::VERTICAL_CENTER,
                ],
                'borders' => [
                    'allBorders' => [
                        'borderStyle' => Border::BORDER_THIN,
                        'color' => ['argb' => 'FF475569'],
                    ],
                ],
            ]);
        }
        $sheet->getRowDimension(1)->setRowHeight(26);

        // 2 Filas de ejemplo reales y 100% válidas para importar
        $examples = [
            [
                'AMORTIGUADOR DELANTERO CHEVROLET AVEO FAMILY LH/RH GAS (EJEMPLO)',
                'EJEMPLO-001',
                'AUX-333417',
                'CHEVROLET AVEO FAMILY / SAIL 1.4',
                $sampleCategory,
                $sampleWarehouse,
                $sampleUnit,
                $sampleSupplierId,
                20.00,
                29.00,
                29.00,
                15,
                4.50,
                15.52,
                'IBUKI',
                4,
                'Producto',
                1,
                10,
                'Si',
                'No',
                'Fila de ejemplo - reemplaza o borra antes de importar tus productos',
                'Activo',
            ],
            [
                'ALINEACION Y BALANCEO COMPLETO (EJEMPLO SERVICIO)',
                'SERV-EJEMPLO-01',
                '',
                'VEHICULOS LIVIANOS Y SUV',
                $sampleCategory,
                $sampleWarehouse,
                $sampleUnit,
                '',
                0.00,
                25.00,
                25.00,
                0,
                5.00,
                20.00,
                'TALLER',
                0,
                'Servicio',
                0,
                0,
                'No',
                'No',
                'Ejemplo de servicio sin inventario físico',
                'Activo',
            ],
        ];

        $rowNum = 2;
        foreach ($examples as $idx => $exampleRow) {
            $sheet->fromArray($exampleRow, null, 'A' . $rowNum);
            $fill = $idx % 2 === 0 ? 'FFFFFFFF' : 'FFF8FAFC';

            $sheet->getStyle("A{$rowNum}:W{$rowNum}")->applyFromArray([
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['argb' => $fill],
                ],
                'alignment' => [
                    'vertical' => Alignment::VERTICAL_CENTER,
                ],
                'borders' => [
                    'allBorders' => [
                        'borderStyle' => Border::BORDER_THIN,
                        'color' => ['argb' => 'FFE2E8F0'],
                    ],
                ],
            ]);
            $sheet->getRowDimension($rowNum)->setRowHeight(22);
            $rowNum++;
        }

        // Validaciones desplegables en Excel para filas 2 a 300
        $this->applyListValidation($sheet, 'Q2:Q300', '"Producto,Servicio"');
        $this->applyListValidation($sheet, 'T2:T300', '"Si,No"');
        $this->applyListValidation($sheet, 'U2:U300', '"Si,No"');
        $this->applyListValidation($sheet, 'W2:W300', '"Activo,Inactivo"');

        $sheet->freezePane('A2');
        $sheet->setAutoFilter('A1:W3');

        // ============================================================
        // HOJA 2: Guía y Catálogos (solo referencia, NO se importa)
        // ============================================================
        $guide = $spreadsheet->createSheet();
        $guide->setTitle(self::GUIDE_SHEET_NAME);

        $guide->mergeCells('A1:D1');
        $guide->setCellValue('A1', 'GUÍA DE LLENADO Y CATÁLOGOS VÁLIDOS DEL SISTEMA (NO SE IMPORTA)');
        $guide->getStyle('A1:D1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 12, 'color' => ['argb' => 'FFFFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF1E293B']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $guide->getRowDimension(1)->setRowHeight(26);

        $guide->mergeCells('A2:D2');
        $guide->setCellValue('A2', 'Completa tus productos en la primera hoja ("Plantilla Productos") sin cambiar los nombres de los encabezados de la fila 1. Las columnas en color azul índigo (description, categoria, price) son obligatorias.');
        $guide->getStyle('A2:D2')->applyFromArray([
            'font' => ['italic' => true, 'size' => 10, 'color' => ['argb' => 'FF334155']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFF1F5F9']],
            'alignment' => ['wrapText' => true, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $guide->getRowDimension(2)->setRowHeight(32);

        // Tabla de explicación de columnas
        $guide->fromArray(['Columna', 'Campo Excel', 'Requerido', 'Descripción / Formato esperado'], null, 'A4');
        $guide->getStyle('A4:D4')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF334155']],
        ]);

        $gRow = 5;
        foreach ($columns as $colDef) {
            $guide->fromArray([
                $colDef['col'],
                $colDef['key'],
                $colDef['required'] ? 'OBLIGATORIO' : 'Opcional',
                $colDef['desc'],
            ], null, 'A' . $gRow);

            if ($colDef['required']) {
                $guide->getStyle("C{$gRow}")->getFont()->setBold(true)->getColor()->setARGB('FF4338CA');
            }
            $gRow++;
        }

        // Catálogos actuales del sistema a la derecha (columnas F a K)
        $guide->setCellValue('F4', 'CATEGORÍAS ACTIVAS');
        $guide->setCellValue('G4', 'ALMACENES VÁLIDOS');
        $guide->setCellValue('H4', 'UNIDADES VÁLIDAS');
        $guide->setCellValue('J4', 'SUPPLIER_ID');
        $guide->setCellValue('K4', 'PROVEEDOR (NOMBRE)');
        $guide->getStyle('F4:H4')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF0F766E']],
        ]);
        $guide->getStyle('J4:K4')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF0F766E']],
        ]);

        foreach ($categories as $idx => $cat) {
            $guide->setCellValue('F' . (5 + $idx), $cat->title);
        }
        foreach ($warehouses as $idx => $wh) {
            $guide->setCellValue('G' . (5 + $idx), $wh->name);
        }
        foreach ($units as $idx => $un) {
            $guide->setCellValue('H' . (5 + $idx), $un->name);
        }
        foreach ($suppliers as $idx => $sup) {
            $guide->setCellValue('J' . (5 + $idx), $sup->id);
            $guide->setCellValue('K' . (5 + $idx), $sup->name);
        }

        $guideWidths = [
            'A' => 10, 'B' => 22, 'C' => 14, 'D' => 58,
            'E' => 4,
            'F' => 28, 'G' => 24, 'H' => 18,
            'I' => 4,
            'J' => 14, 'K' => 36,
        ];
        foreach ($guideWidths as $col => $w) {
            $guide->getColumnDimension($col)->setWidth($w);
        }

        // Volver activa la primera hoja al abrir el Excel
        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    protected function applyListValidation($sheet, string $cellRange, string $formulaList): void
    {
        $validation = new DataValidation();
        $validation->setType(DataValidation::TYPE_LIST);
        $validation->setErrorStyle(DataValidation::STYLE_INFORMATION);
        $validation->setAllowBlank(true);
        $validation->setShowInputMessage(true);
        $validation->setShowErrorMessage(true);
        $validation->setShowDropDown(true);
        $validation->setFormula1($formulaList);

        $sheet->setDataValidation($cellRange, $validation);
    }
}
