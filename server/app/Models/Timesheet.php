<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Timesheet extends Model
{
    public const DRAFT = 'draft';
    public const SUBMITTED = 'submitted';
    public const APPROVED = 'approved';
    public const RETURNED = 'returned';
    public const VOID = 'void';

    /** Etapa mientras status = submitted. */
    public const STAGE_INTERNAL = 'internal';
    public const STAGE_EXTERNAL = 'external';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'week_ending' => 'date:Y-m-d',
            'period_start' => 'date:Y-m-d',
            'period_end' => 'date:Y-m-d',
            'total_hours' => 'decimal:2',
            'late' => 'boolean',
            'invoiced_snapshot' => 'array',
            'closed_by_company' => 'boolean',
            'hold_until' => 'date:Y-m-d',
            'voided_at' => 'datetime',
            'submitted_at' => 'datetime',
            'decided_at' => 'datetime',
            'change_notice_due_at' => 'datetime',
            'last_reminded_at' => 'datetime',
            'internal_reminded_at' => 'datetime',
        ];
    }

    /** Hojas que el aprobador externo ya puede ver: las que no están (todavía) en la etapa interna. */
    public function scopeReleasedToExternal($q)
    {
        return $q->where(fn ($x) => $x->whereNull('stage')->orWhere('stage', '!=', self::STAGE_INTERNAL));
    }

    /**
     * Hojas cuyas horas ya cuentan para una comisión: las aprobadas por completo y, de los consultores con la opción de facturar con la
     * aprobación interna, las que ya tienen esa aprobación y esperan al cliente. Estas últimas NO liberan comisión hasta que el cliente apruebe
     * o el dueño cierre la hoja (ver CommissionService::awaitingClient).
     */
    public function scopeCountsForCommission($q)
    {
        return $q->where(fn ($x) => $x->where('status', self::APPROVED)
            ->orWhere(fn ($y) => $y->where('status', self::SUBMITTED)->where('stage', self::STAGE_EXTERNAL)->whereHas('internalApprovals')
                ->whereHas('user.terms', fn ($t) => $t->where('bill_on_internal_approval', true))));
    }

    /** ¿Está en pausa (el dueño la puso en espera hasta una fecha)? */
    public function isOnHold(): bool
    {
        return $this->hold_until !== null && $this->hold_until->toDateString() >= now()->toDateString();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(Approver::class);
    }

    public function decidedByApprover(): BelongsTo
    {
        return $this->belongsTo(Approver::class, 'decided_by_approver_id');
    }

    public function decidedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(ContractorInvoice::class, 'contractor_invoice_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(TimeEntry::class)->orderBy('work_date')->orderBy('start_time')->orderBy('id');
    }

    /** El proyecto de una hoja separada por devolución (null en una hoja normal, que lleva todos los proyectos). */
    public function projectScope(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    public function internalApprovals(): HasMany
    {
        return $this->hasMany(TimesheetInternalApproval::class, 'timesheet_id')->orderBy('id');
    }

    public function externalApprovals(): HasMany
    {
        return $this->hasMany(TimesheetExternalApproval::class, 'timesheet_id')->orderBy('id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(TimesheetEvent::class)->orderBy('id');
    }

    /** Primer día que cubre la hoja: el inicio de su periodo, o el lunes de la semana. */
    public function periodStarting(): string
    {
        return $this->period_start?->toDateString() ?? \App\Support\Week::starting($this->week_ending->toDateString());
    }

    /** Último día que cubre la hoja: el final de su periodo, o el domingo de la semana. */
    public function periodEnding(): string
    {
        return $this->period_end?->toDateString() ?? $this->week_ending->toDateString();
    }

    /** ¿Esta hoja (enviada, devuelta o aprobada) cubre ese día? Una hoja en borrador nunca cubre: solo guarda lo que falta por enviar. */
    public function covers(string $date): bool
    {
        return $this->status !== self::DRAFT && $date >= $this->periodStarting() && $date <= $this->periodEnding();
    }

    /** La semana de la hoja escrita para mensajes: la fecha de siempre y, si es una parte, los días que cubre. */
    public function weekLabel(): string
    {
        $end = $this->week_ending->toDateString();
        $project = $this->project_id ? ' · '.($this->projectScope?->code ?? '') : '';
        if (! $this->period_start || ! $this->period_end) {
            return $end.$project;
        }
        return $end.' ('.__('parte :n: del :from al :to', ['n' => $this->part, 'from' => $this->periodStarting(), 'to' => $this->periodEnding()]).')'.$project;
    }

    /** Enviada (a la espera de decisión) o aprobada = bloqueada: ya no se cambia nada hasta que se devuelva (o el dueño la reabra). */
    public function isLocked(): bool
    {
        return in_array($this->status, [self::SUBMITTED, self::APPROVED], true);
    }

    public function isEditable(): bool
    {
        return ! $this->isLocked();
    }

    public function recalcTotal(): void
    {
        $this->total_hours = (float) $this->entries()->sum('hours');
        $this->save();
    }

    /** Horas facturables y no facturables (a partir de las entradas, si ya se cargaron). */
    public function hoursSplit(?\Illuminate\Support\Collection $entries = null): array
    {
        $entries ??= $this->entries()->get(['hours', 'billable']);
        $billable = round((float) $entries->where('billable', true)->sum('hours'), 2);
        $non = round((float) $entries->where('billable', false)->sum('hours'), 2);
        return ['billable_hours' => $billable, 'non_billable_hours' => $non, 'total_hours' => round($billable + $non, 2)];
    }

    /** Advertencias que no bloquean (empleados: pasa de sus horas por semana). */
    public function warnings(): array
    {
        $w = [];
        $user = $this->user;
        // El límite es de la semana: cuentan todas las partes de la semana, no solo esta hoja.
        $week = (float) self::where('user_id', $this->user_id)->where('week_ending', $this->week_ending->toDateString())->where('status', '!=', self::VOID)->sum('total_hours');
        $week = max($week, (float) $this->total_hours);
        if ($user && $user->isEmployee() && $user->weekly_hours !== null && $week > (float) $user->weekly_hours) {
            $w[] = ['code' => 'over_weekly_hours', 'message' => __(
                'Pasa de :limit h por semana (:hours h).', ['limit' => rtrim(rtrim((string) $user->weekly_hours, '0'), '.'), 'hours' => $week]
            )];
        }
        return $w;
    }
}
