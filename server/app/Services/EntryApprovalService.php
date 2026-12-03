<?php

namespace App\Services;

use App\Models\TimeEntry;
use App\Models\Timesheet;
use Illuminate\Support\Collection;

/**
 * ESTADO DE APROBACIÓN POR LÍNEA. Una hoja puede estar a medias: el cliente A ya aprobó su servicio y el cliente B todavía no. Las horas del
 * servicio aprobado ya son horas aprobadas aunque la hoja siga «enviada». Una línea está aprobada cuando están hechas todas las aprobaciones
 * que pide SU servicio (la interna y la del cliente); si falta alguna está pendiente. Una hoja aprobada es toda aprobada; devuelta o en
 * borrador, todas sus líneas lo están. (La factura del consultor y la devolución siguen siendo por hoja: esto no las toca.)
 *
 * Estados: approved | pending | returned | draft.
 */
class EntryApprovalService
{
    public function __construct(private InternalApprovalService $internal, private ExternalApprovalService $external)
    {
    }

    /** @return array<int,string> id de la línea => estado */
    public function states(Timesheet $sheet, ?Collection $entries = null): array
    {
        $entries ??= $sheet->relationLoaded('entries') ? $sheet->entries : $sheet->entries()->get();
        $fixed = match ($sheet->status) {
            Timesheet::APPROVED => 'approved',
            Timesheet::RETURNED => 'returned',
            Timesheet::SUBMITTED => null,
            default => 'draft',
        };
        if ($fixed !== null || $entries->isEmpty()) {
            return $entries->mapWithKeys(fn ($e) => [$e->id => $fixed ?? 'pending'])->all();
        }

        $entries->loadMissing('service');
        $internal = $this->internal->parts($sheet)->keyBy(fn ($p) => $p['service']->id);
        $external = $this->external->parts($sheet)->keyBy('key');
        $done = fn ($part) => $part !== null && in_array($part['status'], ['approved', 'skipped'], true);
        return $entries->mapWithKeys(function ($e) use ($internal, $external, $done) {
            $needsInternal = (bool) $e->service?->needsInternal();
            $needsExternal = ! $e->service || $e->service->needsExternal();
            $ok = (! $needsInternal || $done($internal->get((int) $e->service_id)))
                && (! $needsExternal || $done($external->get((int) $e->service_id)));
            return [$e->id => $ok ? 'approved' : 'pending'];
        })->all();
    }

    /**
     * Le pone a cada línea el atributo `approval_state` (una consulta por hoja enviada, ninguna por las demás). Las líneas deben traer
     * la relación `timesheet`.
     */
    public function annotate(Collection $entries): Collection
    {
        $entries->loadMissing('timesheet');
        $bySheet = [];
        foreach ($entries->groupBy('timesheet_id') as $sheetId => $group) {
            $sheet = $group->first()->timesheet;
            // Las hojas enviadas se cargan completas: las partes de aprobación necesitan a la persona y todas sus líneas.
            if ($sheet && $sheet->status === Timesheet::SUBMITTED) {
                $bySheet[$sheetId] = $this->states(Timesheet::findOrFail($sheetId));
            } else {
                $bySheet[$sheetId] = $sheet ? $this->states($sheet, $group) : [];
            }
        }
        foreach ($entries as $e) {
            $e->setAttribute('approval_state', $bySheet[$e->timesheet_id][$e->id] ?? 'draft');
        }
        return $entries;
    }
}
