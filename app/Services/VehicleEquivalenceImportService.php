<?php

namespace App\Services;

use App\Models\VehicleEquivalence;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class VehicleEquivalenceImportService
{
    public const MAIN_SHEET_NAME = 'Base Maestra (Todas)';

    /**
     * Import equivalences from an Excel (.xlsx) file path.
     * Reads sheet "Base Maestra (Todas)", skipping the first 2 title/subtitle rows
     * and expecting real headers on row 3, data starting on row 4.
     */
    public function importFromPath(string $filePath): array
    {
        if (!file_exists($filePath) || !is_readable($filePath)) {
            throw new \RuntimeException('No se pudo leer el archivo Excel proporcionado.');
        }

        $spreadsheet = IOFactory::load($filePath);
        $sheet = $this->resolveMainSheet($spreadsheet);

        if (!$sheet) {
            throw new \RuntimeException(
                'No se encontró la hoja "' . self::MAIN_SHEET_NAME . '" en el archivo Excel. Descargue el formato de ejemplo para verificar la estructura.'
            );
        }

        $rows = $sheet->toArray(null, true, true, true);

        if (count($rows) < 3) {
            throw new \RuntimeException(
                'El archivo Excel no contiene suficientes filas. Los encabezados deben estar en la fila 3 y los datos desde la fila 4.'
            );
        }

        $columnMap = $this->resolveColumnMap($rows[3] ?? []);

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $errors = [];

        DB::beginTransaction();

        try {
            foreach ($rows as $rowNumber => $row) {
                // Saltar filas 1 y 2 (título/subtítulo) y fila 3 (encabezados)
                if ($rowNumber <= 3) {
                    continue;
                }

                $category = VehicleEquivalence::cleanString($this->cellValue($row, $columnMap['category']));
                $sourceModel = VehicleEquivalence::cleanString($this->cellValue($row, $columnMap['source_model']));
                $compatibleModel = VehicleEquivalence::cleanString($this->cellValue($row, $columnMap['compatible_model']));
                $position = VehicleEquivalence::cleanString($this->cellValue($row, $columnMap['position']));
                $referenceCodes = VehicleEquivalence::cleanString($this->cellValue($row, $columnMap['reference_codes']));
                $fitType = VehicleEquivalence::cleanString($this->cellValue($row, $columnMap['fit_type']));
                $technicalDetail = VehicleEquivalence::cleanString($this->cellValue($row, $columnMap['technical_detail']));
                $sourceCertainty = VehicleEquivalence::cleanString($this->cellValue($row, $columnMap['source_certainty']));

                // Ignorar filas completamente vacías
                $hasAnyData = $category !== null
                    || $sourceModel !== null
                    || $compatibleModel !== null
                    || $position !== null
                    || $referenceCodes !== null
                    || $fitType !== null
                    || $technicalDetail !== null
                    || $sourceCertainty !== null;

                if (!$hasAnyData) {
                    $skipped++;
                    continue;
                }

                // Validar campos obligatorios
                if ($sourceModel === null || $compatibleModel === null) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'message' => 'Faltan campos obligatorios ("Vehículo que Llega al Taller" o "Le Calza / Se Adapta de...").',
                    ];
                    $skipped++;
                    continue;
                }

                $uniqueHash = VehicleEquivalence::buildUniqueHash(
                    $category,
                    $sourceModel,
                    $compatibleModel,
                    $position
                );

                $payload = [
                    'category' => $category ?? 'General',
                    'source_model' => $sourceModel,
                    'compatible_model' => $compatibleModel,
                    'position' => $position ?? 'Delantero y Posterior',
                    'reference_codes' => $referenceCodes,
                    'fit_type' => $fitType ?? 'Calce Directo',
                    'technical_detail' => $technicalDetail,
                    'source_certainty' => $sourceCertainty,
                    'is_bidirectional' => true,
                    'unique_hash' => $uniqueHash,
                ];

                $existing = VehicleEquivalence::withTrashed()
                    ->where('unique_hash', $uniqueHash)
                    ->first();

                if ($existing) {
                    if ($existing->trashed()) {
                        $existing->restore();
                    }
                    $existing->update($payload);
                    $updated++;
                } else {
                    VehicleEquivalence::create($payload);
                    $created++;
                }
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return [
            'sheet_name' => $sheet->getTitle(),
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'total_processed' => $created + $updated,
            'errors' => $errors,
        ];
    }

    /**
     * Build a formatted Excel template matching the exact expected structure.
     */
    public function buildTemplateSpreadsheet(): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(self::MAIN_SHEET_NAME);

        // Fila 1: Título principal
        $sheet->mergeCells('A1:I1');
        $sheet->setCellValue('A1', 'BASE MAESTRA DE EQUIVALENCIAS Y ADAPTACIONES DE REPUESTOS (FORMATO DE IMPORTACIÓN)');
        $sheet->getStyle('A1:I1')->applyFromArray([
            'font' => [
                'bold' => true,
                'size' => 13,
                'color' => ['argb' => 'FFFFFFFF'],
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['argb' => 'FF1E293B'],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(28);

        // Fila 2: Subtítulo / Instrucciones
        $sheet->mergeCells('A2:I2');
        $sheet->setCellValue(
            'A2',
            'Llena los registros desde la fila 4 sin modificar los encabezados de la fila 3. Si vuelves a subir un registro existente, se actualizará sin duplicarse.'
        );
        $sheet->getStyle('A2:I2')->applyFromArray([
            'font' => [
                'italic' => true,
                'size' => 10,
                'color' => ['argb' => 'FFE2E8F0'],
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['argb' => 'FF334155'],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(22);

        // Fila 3: Encabezados exactos
        $headers = [
            'A3' => '#',
            'B3' => 'Categoría',
            'C3' => 'Vehículo que Llega al Taller',
            'D3' => 'Le Calza / Se Adapta de...',
            'E3' => 'Posición',
            'F3' => 'Código(s) Referencia',
            'G3' => 'Tipo de Calce',
            'H3' => 'Detalle Técnico / Qué Revisar o Modificar',
            'I3' => 'Fuente / Nivel de Certeza',
        ];

        foreach ($headers as $cell => $label) {
            $sheet->setCellValue($cell, $label);
        }

        $sheet->getStyle('A3:I3')->applyFromArray([
            'font' => [
                'bold' => true,
                'size' => 10,
                'color' => ['argb' => 'FFFFFFFF'],
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['argb' => 'FF1E293B'],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
                'wrapText' => true,
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['argb' => 'FF475569'],
                ],
            ],
        ]);
        $sheet->getRowDimension(3)->setRowHeight(28);

        // Filas 4 y 5: Ejemplos guía
        $examples = [
            [
                1,
                'GM / Chevrolet',
                'Chevrolet Aveo Family / Emotion',
                'Chevrolet Sail 1.4 / ChevyTaxi',
                'Delantero y Posterior',
                '333417HVP / 333418HVP / 96494605',
                'Calce Directo',
                '100% intercambiables entre Aveo Family, Aveo Emotion, ChevyTaxi y Sail 1.4 (ojo: Sail 1.5 es distinto).',
                'Confirmado Luxury Evys (Inv4)',
            ],
            [
                2,
                'GM / Chevrolet',
                'Chevrolet Spark GT / Beat',
                'Nissan Versa / Nissan Tiida',
                'Posterior',
                '95259955HVP',
                'Adaptación Menor (Bocín)',
                'Confirmado en inventario Luxury Evys: el posterior del Spark GT calza en Nissan Versa y Tiida cambiando el bocín.',
                'Confirmado Luxury Evys (Inv4)',
            ],
        ];

        $rowIndex = 4;
        foreach ($examples as $idx => $example) {
            $sheet->fromArray($example, null, 'A' . $rowIndex);
            $fillColor = $idx % 2 === 0 ? 'FFFFFFFF' : 'FFF8FAFC';

            $sheet->getStyle("A{$rowIndex}:I{$rowIndex}")->applyFromArray([
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['argb' => $fillColor],
                ],
                'alignment' => [
                    'vertical' => Alignment::VERTICAL_CENTER,
                    'wrapText' => true,
                ],
                'borders' => [
                    'allBorders' => [
                        'borderStyle' => Border::BORDER_THIN,
                        'color' => ['argb' => 'FFE2E8F0'],
                    ],
                ],
            ]);
            $sheet->getStyle("A{$rowIndex}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getRowDimension($rowIndex)->setRowHeight(36);
            $rowIndex++;
        }

        // Anchos de columna recomendados
        $widths = [
            'A' => 6,
            'B' => 24,
            'C' => 34,
            'D' => 36,
            'E' => 24,
            'F' => 28,
            'G' => 24,
            'H' => 52,
            'I' => 30,
        ];

        foreach ($widths as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }

        $sheet->freezePane('A4');
        $sheet->setAutoFilter('A3:I5');

        return $spreadsheet;
    }

    protected function resolveMainSheet(Spreadsheet $spreadsheet): ?Worksheet
    {
        $exact = $spreadsheet->getSheetByName(self::MAIN_SHEET_NAME);
        if ($exact) {
            return $exact;
        }

        $targetNormalized = $this->normalizeHeader(self::MAIN_SHEET_NAME);
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            if ($this->normalizeHeader($sheet->getTitle()) === $targetNormalized) {
                return $sheet;
            }
        }

        // Fallback: si solo hay 1 hoja y contiene encabezados compatibles en la fila 3
        if ($spreadsheet->getSheetCount() === 1) {
            $onlySheet = $spreadsheet->getActiveSheet();
            $row3 = $onlySheet->rangeToArray('A3:I3', null, true, true, true)[3] ?? [];
            $joined = $this->normalizeHeader(implode(' ', array_filter($row3)));
            if (str_contains($joined, 'vehiculo') && (str_contains($joined, 'calza') || str_contains($joined, 'adapta'))) {
                return $onlySheet;
            }
        }

        return null;
    }

    protected function resolveColumnMap(array $headerRow): array
    {
        $defaults = [
            'category' => 'B',
            'source_model' => 'C',
            'compatible_model' => 'D',
            'position' => 'E',
            'reference_codes' => 'F',
            'fit_type' => 'G',
            'technical_detail' => 'H',
            'source_certainty' => 'I',
        ];

        $map = [];
        foreach ($headerRow as $colLetter => $value) {
            $normalized = $this->normalizeHeader((string) $value);
            if ($normalized === '') {
                continue;
            }

            if (str_contains($normalized, 'categoria')) {
                $map['category'] = $colLetter;
            } elseif (str_contains($normalized, 'vehiculo') || str_contains($normalized, 'llega al taller')) {
                $map['source_model'] = $colLetter;
            } elseif (str_contains($normalized, 'calza') || str_contains($normalized, 'adapta')) {
                $map['compatible_model'] = $colLetter;
            } elseif (str_contains($normalized, 'posicion')) {
                $map['position'] = $colLetter;
            } elseif (str_contains($normalized, 'codigo') || str_contains($normalized, 'referencia')) {
                $map['reference_codes'] = $colLetter;
            } elseif (str_contains($normalized, 'tipo de calce') || str_contains($normalized, 'tipo calce')) {
                $map['fit_type'] = $colLetter;
            } elseif (str_contains($normalized, 'detalle tecnico') || str_contains($normalized, 'revisar') || str_contains($normalized, 'modificar')) {
                $map['technical_detail'] = $colLetter;
            } elseif (str_contains($normalized, 'fuente') || str_contains($normalized, 'certeza')) {
                $map['source_certainty'] = $colLetter;
            }
        }

        return array_merge($defaults, $map);
    }

    protected function cellValue(array $row, string $colLetter): ?string
    {
        if (!array_key_exists($colLetter, $row) || $row[$colLetter] === null) {
            return null;
        }

        return (string) $row[$colLetter];
    }

    protected function normalizeHeader(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');
        $replacements = [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
            'ñ' => 'n', 'ü' => 'u',
        ];

        return strtr($text, $replacements);
    }
}
