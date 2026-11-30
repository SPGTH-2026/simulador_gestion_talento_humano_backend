<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Resultado de Selección visible para el participante. Aparte de la decisión interna (SeleccionDecision). */
class SeleccionResultadoPublico extends Model
{
    public const RESULTADOS = ['seleccionado', 'no_seleccionado'];

    protected $table = 'seleccion_resultados_publicos';

    protected $fillable = ['convocatoria_id', 'postulacion_id', 'resultado', 'publicado_at', 'publicado_por'];

    protected function casts(): array
    {
        return ['publicado_at' => 'datetime'];
    }

    public function postulacion(): BelongsTo
    {
        return $this->belongsTo(Postulacion::class);
    }
}
