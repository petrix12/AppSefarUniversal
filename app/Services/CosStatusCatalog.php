<?php

namespace App\Services;

use App\Models\Cos;
use Illuminate\Support\Facades\Schema;

/** Resolve calculated positions to the actual, editable COS definitions. */
class CosStatusCatalog
{
    public function resolve(array $calculated, ?\Illuminate\Database\Eloquent\Collection $definitions = null): array
    {
        if ($definitions === null && (! Schema::hasTable('cos') || ! Schema::hasTable('cos_fases')
            || ! Schema::hasTable('cos_pasos') || ! Schema::hasTable('cos_subfases'))) return [];

        $definitions ??= Cos::with(['fases.pasos.subfases'])->get();
        $result = [];
        foreach ($calculated as $status) {
            if (! is_array($status)) continue;
            $name = $this->serviceName((string) ($status['servicio'] ?? ''));
            $cos = $definitions->first(fn ($cos) => $this->serviceName($cos->nombre) === $name);
            if (! $cos) continue;
            $juridical = (int) ($status['currentStepJur'] ?? -1) >= 0;
            $branch = $juridical ? 'juridico' : 'genealogico';
            $position = $juridical ? ($status['currentStepJur'] ?? -1) : ($status['currentStepGen'] ?? -1);
            if (! is_numeric($position) || (int) $position < 0) continue;
            $phase = $cos->fases->first(fn ($phase) => $this->normalize($phase->titulo) === $branch);
            $step = $phase?->pasos->firstWhere('numero', (int) $position + 1);
            if (! $phase || ! $step) continue;
            $subphase = null;
            $subposition = $status['subproceso'] ?? null;
            if (is_numeric($subposition) && (int) $subposition >= 0) {
                $subphase = $step->subfases->sortBy('id')->values()->get((int) $subposition);
            }
            $result[(string) $cos->id] = [
                'cos_id' => (int) $cos->id, 'fase_id' => (int) $phase->id,
                'paso_id' => (int) $step->id, 'subfase_id' => $subphase?->id,
                'process_name' => $this->text($cos->nombre), 'phase_name' => $this->text($phase->titulo),
                'status_name' => $this->text($subphase?->titulo ?: ($step->nombre_corto ?: $step->titulo)),
                'description' => $this->text($step->promesa ?: $step->titulo),
            ];
        }
        ksort($result, SORT_NUMERIC);
        return $result;
    }

    public function fingerprint(array $status): string
    {
        return hash('sha256', json_encode(array_intersect_key($status, array_flip([
            'cos_id', 'fase_id', 'paso_id', 'subfase_id',
        ])), JSON_THROW_ON_ERROR));
    }

    public function snapshotFingerprint(array $statuses): string
    {
        return hash('sha256', json_encode(array_map(fn ($status) => $this->fingerprint($status), $statuses), JSON_THROW_ON_ERROR));
    }

    private function normalize(string $value): string
    {
        return mb_strtolower(\Illuminate\Support\Str::ascii(trim($value)));
    }

    private function serviceName(string $value): string
    {
        $value = $this->normalize($value);
        return match ($value) {
            'espanola - carta de naturaleza general' => 'nacionalidad por carta de naturaleza',
            'portuguesa - sefardi', 'nacionalidad portuguesa por origen sefardi' => 'portuguesa sefardi',
            default => $value,
        };
    }

    private function text(?string $value): string
    {
        return \App\Support\RepresentedLanguage::label(trim(html_entity_decode(strip_tags($value ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }
}
