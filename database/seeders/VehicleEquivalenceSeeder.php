<?php

namespace Database\Seeders;

use App\Services\VehicleEquivalenceImportService;
use Illuminate\Database\Seeder;

class VehicleEquivalenceSeeder extends Seeder
{
    /**
     * Seed the vehicle_equivalences table from the master Excel encyclopedia.
     */
    public function run(): void
    {
        $filePath = database_path('seeders/data/Enciclopedia_Adaptaciones_Amortiguadores_Luxury_Evys.xlsx');

        if (!file_exists($filePath)) {
            $this->command?->warn("Archivo Excel no encontrado en: {$filePath}");
            return;
        }

        /** @var VehicleEquivalenceImportService $importService */
        $importService = app(VehicleEquivalenceImportService::class);
        $summary = $importService->importFromPath($filePath);

        $this->command?->info(sprintf(
            'VehicleEquivalenceSeeder [%s]: %d creados, %d actualizados, %d omitidos, %d errores.',
            $summary['sheet_name'],
            $summary['created'],
            $summary['updated'],
            $summary['skipped'],
            count($summary['errors'])
        ));
    }
}
