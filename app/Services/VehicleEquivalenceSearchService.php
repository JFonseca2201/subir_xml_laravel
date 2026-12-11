<?php

namespace App\Services;

use App\Models\SparePartRequest;
use App\Models\VehicleEquivalence;
use Illuminate\Support\Collection;

class VehicleEquivalenceSearchService
{
    /**
     * Words that describe parts or generic connectors, not the vehicle model itself.
     */
    protected array $partStopWords = [
        'de', 'del', 'la', 'el', 'los', 'las', 'para', 'con', 'sin', 'y', 'o', 'en', 'un', 'una',
        'amortiguador', 'amortiguadores', 'base', 'bases', 'espiral', 'espirales', 'mesa', 'mesas',
        'repuesto', 'repuestos', 'delantero', 'delanteros', 'delantera', 'delanteras',
        'posterior', 'posteriores', 'trasero', 'traseros', 'trasera', 'traseras',
        'izq', 'der', 'izquierdo', 'derecho', 'lh', 'rh', 'gas', 'aceite', 'oil',
        'par', 'juego', 'kit', 'bocin', 'bocines', 'buje', 'bujes',
    ];

    /**
     * Known automotive brands for parsing sibling vehicle strings.
     */
    protected array $knownBrands = [
        'chevrolet', 'toyota', 'hyundai', 'kia', 'chery', 'changan', 'nissan', 'suzuki',
        'mazda', 'ford', 'renault', 'volkswagen', 'vw', 'peugeot', 'citroen', 'citroën',
        'fiat', 'mitsubishi', 'great wall', 'byd', 'geely', 'jac', 'dfsk', 'dongfeng',
        'soueast', 'lifan', 'zotye', 'jmc', 'foton', 'baojun', 'wuling', 'daewoo',
        'isuzu', 'daihatsu', 'subaru', 'honda', 'audi', 'skoda', 'seat', 'opel',
        'mercedes-benz', 'mercedes', 'jeep', 'dodge', 'ram', 'volvo', 'hino', 'lexus',
        'pontiac', 'buick', 'saturn', 'geo', 'dacia', 'jetour', 'baic', 'haval',
        'faw', 'perodua', 'lancia', 'mercury', 'kaicene', 'shineray', 'jinbei', 'karry',
        'qmc', 'keyton', 'aeolus',
    ];

    protected array $variantNoiseTokens = [
        'gen', '1ra', '2da', '3ra', '4ta', '5ta', '6ta', '7ma', '8va', '9na', '10ma',
        'nuevo', 'nueva', 'antiguo', 'antigua', 'clasico', 'clásico', 'clasica',
        'sedan', 'sedán', 'hatchback', 'full', 'equipo', 'plus', 'plataforma',
        'compartida', 'pick-up', 'pickup', 'camiones', 'livianos', 'vehiculos', 'vehículos',
        'escasos', 'segun', 'según', 'ano', 'año', 'del', 'pos', 'posterior', 'delantero',
        'bases', 'verificar', 'carga', 'traccion', 'tracción', 'altura', 'parcial',
        'serie', 'india', 'latino', 'compact', 'creativo', 'creative', 'de', 'y', 'o',
        '4x2', '4x4', 'awd', 'fwd', 'rwd', 'std', 'gl', 'lx', 'lt', 'ls',
    ];

    /**
     * Perform smart bidirectional equivalence search + find registered spare parts
     * for the sibling/compatible vehicles.
     */
    public function searchWithCompatibleSpareParts(
        string $rawQuery,
        array $excludeSparePartIds = [],
        ?string $categoryFilter = null,
        ?string $tractionFilter = null,
        int $maxEquivalences = 15,
        int $maxSpareParts = 15
    ): array {
        $rawQuery = trim($rawQuery);
        if (mb_strlen($rawQuery, 'UTF-8') < 2) {
            return [
                'equivalences' => [],
                'compatible_spare_parts' => [],
                'detected_sibling_models' => [],
            ];
        }

        $equivalences = $this->findMatchingEquivalences($rawQuery, $maxEquivalences);

        if ($equivalences->isEmpty()) {
            return [
                'equivalences' => [],
                'compatible_spare_parts' => [],
                'detected_sibling_models' => [],
            ];
        }

        // Extract sibling descriptors from matched equivalences
        $siblingDescriptors = [];
        $equivalenceArray = [];

        foreach ($equivalences as $eq) {
            $eqData = $eq->toArray();
            $eqData['matched_side'] = $eq->matched_side;
            $eqData['suggested_vehicle'] = $eq->suggested_vehicle;
            $equivalenceArray[] = $eqData;

            $targetStrings = [];
            if ($eq->matched_side === 'source') {
                $targetStrings[] = $eq->compatible_model;
            } elseif ($eq->matched_side === 'compatible') {
                $targetStrings[] = $eq->source_model;
            } else {
                // Matched by both or reference_code: check both sides
                $targetStrings[] = $eq->source_model;
                $targetStrings[] = $eq->compatible_model;
            }

            foreach ($targetStrings as $targetStr) {
                $variants = $this->parseVehicleVariants($targetStr);
                foreach ($variants as $variant) {
                    $variant['equivalence_id'] = $eq->id;
                    $variant['fit_type'] = $eq->fit_type;
                    $variant['position'] = $eq->position;
                    $variant['source_model'] = $eq->source_model;
                    $variant['compatible_model'] = $eq->compatible_model;
                    $siblingDescriptors[] = $variant;
                }
            }
        }

        // Deduplicate sibling labels for display
        $detectedSiblingModels = collect($siblingDescriptors)
            ->pluck('label')
            ->filter()
            ->unique(fn ($v) => mb_strtolower($v, 'UTF-8'))
            ->values()
            ->all();

        $compatibleSpareParts = $this->findCompatibleSparePartRequests(
            $siblingDescriptors,
            $excludeSparePartIds,
            $categoryFilter,
            $tractionFilter,
            $maxSpareParts
        );

        return [
            'equivalences' => $equivalenceArray,
            'compatible_spare_parts' => $compatibleSpareParts,
            'detected_sibling_models' => $detectedSiblingModels,
        ];
    }

    /**
     * Quick lookup of equivalences for a given brand + model (used in form modal alerts).
     */
    public function findSuggestionsForVehicle(?string $brand, ?string $model, int $limit = 8): array
    {
        $brand = trim((string) $brand);
        $model = trim((string) $model);

        $combined = trim($brand . ' ' . $model);
        if (mb_strlen($combined, 'UTF-8') < 2) {
            return [];
        }

        // Prefer searching with full brand+model; if nothing and model alone has >=2 chars, fallback to model
        $results = $this->findMatchingEquivalences($combined, $limit);

        if ($results->isEmpty() && mb_strlen($model, 'UTF-8') >= 2) {
            $results = $this->findMatchingEquivalences($model, $limit);
        }

        return $results->map(function (VehicleEquivalence $eq) {
            return array_merge($eq->toArray(), [
                'matched_side' => $eq->matched_side,
                'suggested_vehicle' => $eq->suggested_vehicle,
            ]);
        })->values()->all();
    }

    /**
     * Find matching VehicleEquivalence rows bidirectionally.
     */
    public function findMatchingEquivalences(string $rawQuery, int $limit = 15): Collection
    {
        $tokens = $this->extractSearchTokens($rawQuery, false);
        if (empty($tokens)) {
            return collect();
        }

        $matches = $this->queryEquivalencesByTokens($tokens, $limit);

        // If no strict match, retry stripping 4-digit years and part stop-words (e.g. "Sail 1.4 2015 amortiguador")
        if ($matches->isEmpty()) {
            $cleanTokens = $this->extractSearchTokens($rawQuery, true);
            if (!empty($cleanTokens) && $cleanTokens !== $tokens) {
                $matches = $this->queryEquivalencesByTokens($cleanTokens, $limit);
                $tokens = $cleanTokens;
            }
        }

        // If still empty and we had brand + model (e.g. "CHEVROLET SAIL" where entry might have "VW" vs "Volkswagen" or model-only)
        if ($matches->isEmpty() && count($tokens) >= 2) {
            $nonBrandTokens = array_values(array_filter($tokens, function ($token) {
                return !in_array(mb_strtolower($token, 'UTF-8'), $this->knownBrands, true)
                    && mb_strlen($token, 'UTF-8') >= 3;
            }));
            if (!empty($nonBrandTokens) && count($nonBrandTokens) < count($tokens)) {
                $matches = $this->queryEquivalencesByTokens($nonBrandTokens, $limit);
                $tokens = $nonBrandTokens;
            }
        }

        // Annotate matched_side and suggested_vehicle on each match
        return $matches->map(function (VehicleEquivalence $eq) use ($tokens) {
            $sourceHit = $this->allTokensMatchText($tokens, $eq->source_model);
            $compatibleHit = $eq->is_bidirectional && $this->allTokensMatchText($tokens, $eq->compatible_model);
            $codeHit = $this->allTokensMatchText($tokens, (string) $eq->reference_codes);

            if ($sourceHit && $compatibleHit) {
                $eq->matched_side = 'both';
                $eq->suggested_vehicle = $eq->compatible_model;
            } elseif ($sourceHit) {
                $eq->matched_side = 'source';
                $eq->suggested_vehicle = $eq->compatible_model;
            } elseif ($compatibleHit) {
                $eq->matched_side = 'compatible';
                $eq->suggested_vehicle = $eq->source_model;
            } elseif ($codeHit) {
                $eq->matched_side = 'reference_code';
                $eq->suggested_vehicle = $eq->source_model . ' ↔ ' . $eq->compatible_model;
            } else {
                $eq->matched_side = 'source';
                $eq->suggested_vehicle = $eq->compatible_model;
            }

            return $eq;
        });
    }

    protected function queryEquivalencesByTokens(array $tokens, int $limit): Collection
    {
        return VehicleEquivalence::query()
            ->where(function ($q) use ($tokens) {
                // Coincidencia en Vehículo Origen (source_model)
                $q->where(function ($src) use ($tokens) {
                    foreach ($tokens as $token) {
                        $src->where('source_model', 'like', "%{$token}%");
                    }
                })
                // Coincidencia bidireccional en Vehículo Compatible (compatible_model)
                ->orWhere(function ($comp) use ($tokens) {
                    $comp->where('is_bidirectional', true);
                    foreach ($tokens as $token) {
                        $comp->where('compatible_model', 'like', "%{$token}%");
                    }
                })
                // Coincidencia por código de referencia
                ->orWhere(function ($ref) use ($tokens) {
                    foreach ($tokens as $token) {
                        $ref->where('reference_codes', 'like', "%{$token}%");
                    }
                });
            })
            ->orderByRaw("CASE WHEN LOWER(fit_type) LIKE '%directo%' THEN 0 ELSE 1 END")
            ->orderBy('id', 'asc')
            ->limit($limit)
            ->get();
    }

    /**
     * Find registered SparePartRequest rows matching any of the sibling vehicle descriptors.
     */
    protected function findCompatibleSparePartRequests(
        array $siblingDescriptors,
        array $excludeIds,
        ?string $categoryFilter,
        ?string $tractionFilter,
        int $limit
    ): array {
        $usableDescriptors = array_values(array_filter($siblingDescriptors, function ($d) {
            return !empty($d['model_tokens']);
        }));

        if (empty($usableDescriptors)) {
            return [];
        }

        $query = SparePartRequest::query()->with('user');

        if (!empty($excludeIds)) {
            $query->whereNotIn('id', $excludeIds);
        }

        if ($tractionFilter && $tractionFilter !== 'ALL') {
            $query->where('traction', $tractionFilter);
        }

        if ($categoryFilter && $categoryFilter !== 'ALL') {
            $catLower = strtolower(trim($categoryFilter));
            $query->where(function ($q) use ($catLower) {
                $q->whereRaw("JSON_SEARCH(LOWER(items), 'one', ?, null, '$[*].category') IS NOT NULL", ['%' . $catLower . '%'])
                    ->orWhereRaw('LOWER(items) LIKE ?', ['%"category":"%' . $catLower . '%"%'])
                    ->orWhereRaw('LOWER(items) LIKE ?', ['%"category": "%' . $catLower . '%"%']);
            });
        }

        // Limit OR clauses to a reasonable subset of distinct descriptors
        $uniqueDescriptors = [];
        $seenKeys = [];
        foreach ($usableDescriptors as $desc) {
            $key = ($desc['brand'] ?? '') . '|' . implode(' ', $desc['model_tokens']);
            if (!isset($seenKeys[$key])) {
                $seenKeys[$key] = true;
                $uniqueDescriptors[] = $desc;
            }
            if (count($uniqueDescriptors) >= 25) {
                break;
            }
        }

        $query->where(function ($outer) use ($uniqueDescriptors) {
            foreach ($uniqueDescriptors as $desc) {
                $brand = $desc['brand'];
                $primaryToken = $desc['model_tokens'][0] ?? null;

                if (!$primaryToken) {
                    continue;
                }

                $outer->orWhere(function ($sub) use ($brand, $primaryToken) {
                    if ($brand) {
                        $brandAliases = $this->expandBrandAliases($brand);
                        $sub->where(function ($bq) use ($brandAliases) {
                            foreach ($brandAliases as $alias) {
                                $bq->orWhere('brand', 'like', "%{$alias}%");
                            }
                        });
                    }

                    $upperToken = mb_strtoupper($primaryToken, 'UTF-8');
                    if (mb_strlen($upperToken, 'UTF-8') <= 2) {
                        // Exact word-boundary match for short model codes (e.g. "2", "3", "F3", "C3", "QQ")
                        $sub->where(function ($mq) use ($upperToken) {
                            $mq->whereRaw('UPPER(model) = ?', [$upperToken])
                                ->orWhereRaw("CONCAT(' ', UPPER(REPLACE(REPLACE(model, '-', ' '), '/', ' ')), ' ') LIKE ?", ["% {$upperToken} %"]);
                        });
                    } else {
                        $sub->where('model', 'like', "%{$primaryToken}%");
                    }
                });
            }
        });

        $records = $query->orderBy('id', 'desc')->limit($limit)->get();

        // Annotate each returned SparePartRequest with the equivalence(s) that matched it
        return $records->map(function (SparePartRequest $req) use ($siblingDescriptors) {
            $reqBrand = mb_strtolower((string) $req->brand, 'UTF-8');
            $reqModel = mb_strtolower((string) $req->model, 'UTF-8');
            $paddedModel = ' ' . str_replace(['-', '/'], ' ', $reqModel) . ' ';

            $reasons = [];
            foreach ($siblingDescriptors as $desc) {
                if (empty($desc['model_tokens'])) {
                    continue;
                }

                if (!empty($desc['brand'])) {
                    $aliases = $this->expandBrandAliases($desc['brand']);
                    $brandOk = false;
                    foreach ($aliases as $alias) {
                        if (str_contains($reqBrand, mb_strtolower($alias, 'UTF-8'))) {
                            $brandOk = true;
                            break;
                        }
                    }
                    if (!$brandOk) {
                        continue;
                    }
                }

                $token = mb_strtolower($desc['model_tokens'][0], 'UTF-8');
                $modelOk = mb_strlen($token, 'UTF-8') <= 2
                    ? ($reqModel === $token || str_contains($paddedModel, " {$token} "))
                    : str_contains($reqModel, $token);

                if ($modelOk) {
                    $reasons[$desc['equivalence_id']] = [
                        'equivalence_id' => $desc['equivalence_id'],
                        'fit_type' => $desc['fit_type'],
                        'position' => $desc['position'],
                        'matched_label' => $desc['label'],
                    ];
                }
            }

            $arr = $req->toArray();
            $arr['matched_equivalences'] = array_values($reasons);

            return $arr;
        })->values()->all();
    }

    /**
     * Parse a slash-separated vehicle string (e.g. "Chevrolet Aveo Family / Emotion")
     * into individual brand + model token descriptors.
     */
    protected function parseVehicleVariants(string $vehicleString): array
    {
        // Remove parenthetical metadata like "(2da Gen, 2000-2005)" or "(4x2 y 4x4)"
        $withoutParens = preg_replace('/\([^)]*\)/u', ' ', $vehicleString);
        $segments = array_filter(array_map('trim', explode('/', (string) $withoutParens)));

        $variants = [];
        $inheritedBrand = null;
        $inheritedPrimaryModel = null;

        foreach ($segments as $segment) {
            $clean = preg_replace('/\s+/u', ' ', trim($segment));
            if ($clean === '') {
                continue;
            }

            // Skip purely descriptive segments like "Plataforma PSA-Dongfeng"
            $lowerClean = mb_strtolower($clean, 'UTF-8');
            if (str_starts_with($lowerClean, 'plataforma')) {
                continue;
            }

            [$brand, $rest] = $this->extractLeadingBrand($clean);

            if ($brand !== null) {
                $inheritedBrand = $brand;
            } else {
                $brand = $inheritedBrand;
            }

            $tokens = $this->tokenizeModelPart($rest);

            // If segment is e.g. "Emotion" after "Chevrolet Aveo Family", keep token as-is
            // If segment is e.g. "Tiggo 3" and next is "Tiggo", both have valid model tokens
            if (empty($tokens) && $inheritedPrimaryModel) {
                $tokens = [$inheritedPrimaryModel];
            } elseif (!empty($tokens)) {
                $inheritedPrimaryModel = $tokens[0];
            }

            // Require either a brand + any model token, or a model token of length >= 3
            if (empty($tokens)) {
                continue;
            }
            if ($brand === null && mb_strlen($tokens[0], 'UTF-8') < 3) {
                continue;
            }

            $variants[] = [
                'label' => trim(($brand ? ucwords($brand) . ' ' : '') . implode(' ', $tokens)),
                'brand' => $brand,
                'model_tokens' => $tokens,
            ];
        }

        return $variants;
    }

    protected function extractLeadingBrand(string $text): array
    {
        $lower = mb_strtolower($text, 'UTF-8');

        // Sort brands by length desc so "great wall" matches before shorter names
        $brands = $this->knownBrands;
        usort($brands, fn ($a, $b) => mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8'));

        foreach ($brands as $brand) {
            if ($lower === $brand) {
                return [$brand, ''];
            }
            if (str_starts_with($lower, $brand . ' ')) {
                $rest = trim(mb_substr($text, mb_strlen($brand, 'UTF-8'), null, 'UTF-8'));
                return [$brand, $rest];
            }
        }

        return [null, $text];
    }

    protected function tokenizeModelPart(string $text): array
    {
        // Strip engine sizes like 1.4, 1.5T, 2.0 and year ranges like 2006-2021 or 08-12
        $cleaned = preg_replace('/\b(19|20)\d{2}\s*[–\-]\s*(19|20)?\d{2}\b/u', ' ', $text);
        $cleaned = preg_replace('/\b\d{2}\s*[–\-]\s*\d{2}\b/u', ' ', (string) $cleaned);
        $cleaned = preg_replace('/\b(19|20)\d{2}\+?\b/u', ' ', (string) $cleaned);
        $cleaned = preg_replace('/\b\d\.\d[a-zA-Z]?\b/u', ' ', (string) $cleaned);
        $cleaned = preg_replace('/[,;:+]+/u', ' ', (string) $cleaned);

        $rawTokens = preg_split('/\s+/u', trim((string) $cleaned)) ?: [];
        $result = [];

        foreach ($rawTokens as $tok) {
            $tok = trim($tok, " \t\n\r\0\x0B.-");
            if ($tok === '') {
                continue;
            }
            $lower = mb_strtolower($tok, 'UTF-8');
            if (in_array($lower, $this->variantNoiseTokens, true)) {
                continue;
            }
            // Skip standalone years or 1-letter non-numeric noise
            if (preg_match('/^\d{4}$/', $tok)) {
                continue;
            }
            if (mb_strlen($tok, 'UTF-8') === 1 && !ctype_digit($tok)) {
                continue;
            }
            $result[] = $tok;
        }

        return $result;
    }

    protected function extractSearchTokens(string $rawQuery, bool $stripYearsAndStopWords): array
    {
        $normalized = preg_replace('/[,;|]+/u', ' ', trim($rawQuery));
        $parts = preg_split('/\s+/u', trim((string) $normalized)) ?: [];

        $tokens = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            $lower = mb_strtolower($part, 'UTF-8');

            if ($stripYearsAndStopWords) {
                if (in_array($lower, $this->partStopWords, true)) {
                    continue;
                }
                if (preg_match('/^(19|20)\d{2}$/', $part)) {
                    continue;
                }
            }

            $tokens[] = $part;
        }

        return array_values(array_unique($tokens));
    }

    protected function allTokensMatchText(array $tokens, string $text): bool
    {
        if (empty($tokens) || trim($text) === '') {
            return false;
        }

        $haystack = $this->foldAccents(mb_strtolower($text, 'UTF-8'));

        foreach ($tokens as $token) {
            $needle = $this->foldAccents(mb_strtolower($token, 'UTF-8'));
            if ($needle !== '' && !str_contains($haystack, $needle)) {
                return false;
            }
        }

        return true;
    }

    protected function foldAccents(string $text): string
    {
        return strtr($text, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
            'ü' => 'u', 'ñ' => 'n',
        ]);
    }

    protected function expandBrandAliases(string $brand): array
    {
        $lower = mb_strtolower(trim($brand), 'UTF-8');

        return match ($lower) {
            'vw', 'volkswagen' => ['VOLKSWAGEN', 'VW'],
            'citroen', 'citroën' => ['CITROEN', 'CITROËN'],
            'mercedes', 'mercedes-benz' => ['MERCEDES', 'MERCEDES-BENZ'],
            default => [mb_strtoupper($brand, 'UTF-8')],
        };
    }
}
