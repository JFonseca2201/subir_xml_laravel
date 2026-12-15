<?php

namespace App\Imports\Product;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class ImportProductsWorkbook implements WithMultipleSheets
{
    /**
     * Lee exclusivamente la primera hoja ("Plantilla Productos"),
     * ignorando hojas auxiliares como "Guia y Catalogos".
     */
    public function sheets(): array
    {
        return [
            0 => new ImportProducts(),
        ];
    }
}
