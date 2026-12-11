<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class VehicleEquivalence extends Model
{
    use SoftDeletes;

    protected $table = 'vehicle_equivalences';

    protected $fillable = [
        'category',
        'source_model',
        'compatible_model',
        'position',
        'reference_codes',
        'fit_type',
        'technical_detail',
        'source_certainty',
        'is_bidirectional',
        'unique_hash',
    ];

    protected $casts = [
        'is_bidirectional' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(function (VehicleEquivalence $model) {
            $model->category = self::cleanString($model->category);
            $model->source_model = self::cleanString($model->source_model) ?? '';
            $model->compatible_model = self::cleanString($model->compatible_model) ?? '';
            $model->position = self::cleanString($model->position);
            $model->reference_codes = self::cleanString($model->reference_codes);
            $model->fit_type = self::cleanString($model->fit_type) ?? 'Calce Directo';
            $model->technical_detail = self::cleanString($model->technical_detail);
            $model->source_certainty = self::cleanString($model->source_certainty);
            $model->unique_hash = self::buildUniqueHash(
                $model->category,
                $model->source_model,
                $model->compatible_model,
                $model->position
            );
        });
    }

    public static function cleanString(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $cleaned = preg_replace('/\s+/u', ' ', trim($value));

        return $cleaned === '' ? null : $cleaned;
    }

    public static function buildUniqueHash(
        ?string $category,
        string $sourceModel,
        string $compatibleModel,
        ?string $position
    ): string {
        $parts = [
            mb_strtolower(self::cleanString($category) ?? '', 'UTF-8'),
            mb_strtolower(self::cleanString($sourceModel) ?? '', 'UTF-8'),
            mb_strtolower(self::cleanString($compatibleModel) ?? '', 'UTF-8'),
            mb_strtolower(self::cleanString($position) ?? '', 'UTF-8'),
        ];

        return hash('sha256', implode('|', $parts));
    }
}
