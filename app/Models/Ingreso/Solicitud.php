<?php

namespace App\Models\Ingreso;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class Solicitud extends Model
{
    public const ESTADOS_POR_REVISAR = ['enviada', 'revision'];

    protected $table = 'ingreso_solicitudes';

    protected $guarded = ['id'];

    protected $hidden = ['pin_hash', 'access_lookup', 'pin_intentos', 'sesion_version'];

    /** Trámites que aún se pueden gestionar desde las bandejas del colegio. */
    public function scopePorAtender(Builder $query): Builder
    {
        $now = now();
        $local = $now->copy()->setTimezone(tenant()->zonaHorariaInstitucional());
        $today = $local->toDateString();
        $openForPin = Campana::select('id')->where('abierta', true)->whereDate('desde', '<=', $today)
            ->where(fn ($q) => $q->whereNull('hasta')->orWhereDate('hasta', '>=', $today))
            ->where(fn ($q) => $q->whereNull('apertura_en')->orWhere('apertura_en', '<=', $now))
            ->where(fn ($q) => $q->whereNull('cierre_en')->orWhere('cierre_en', '>=', $now))
            ->where(fn ($q) => $q->whereNull('configuracion->pin_expira_en')
                ->orWhere('configuracion->pin_expira_en', '>', $local->format('Y-m-d\TH:i')));

        return $query->whereHas('campana.anoLectivo', fn ($year) => $year->whereIn('estado', ['planificado', 'en_curso']))
            ->where(fn ($states) => $states->where('estado', '!=', 'pin_pendiente')
                ->orWhere(fn ($pin) => $pin->where('pin_manual', true)->whereNull('enviada_en')
                    ->whereIn('campana_id', $openForPin)));
    }

    protected function casts(): array
    {
        return ['datos' => 'array', 'validacion_edad' => 'array', 'consentimiento_privacidad' => 'array',
            'requisitos_snapshot' => 'array', 'correcciones' => 'array', 'pin_manual' => 'boolean',
            'pin_activado_en' => 'datetime', 'validada_en' => 'datetime',
            'pin_expira' => 'datetime', 'email_verificado' => 'datetime', 'enviada_en' => 'datetime'];
    }

    public function campana()
    {
        return $this->belongsTo(Campana::class);
    }

    public function documentos()
    {
        return $this->hasMany(Documento::class);
    }
}
