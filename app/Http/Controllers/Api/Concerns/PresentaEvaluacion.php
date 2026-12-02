<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Enums\Role;
use App\Models\Evaluacion;
use App\Models\Parametro;
use App\Models\Postulacion;
use App\Models\User;
use App\Services\Documentos\ReglaLibreta;
use App\Services\Evaluacion\PuntajeDeEvaluacion;
use App\Services\RondasCorreccion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

trait PresentaEvaluacion
{
    /**
     * El Instructor/super_admin administra el proceso: cuando una postulación
     * tiene varias evaluaciones, trabaja sobre la más representativa. Primero
     * prioriza la que realizó un aprendiz con subrol evaluador (es el trabajo
     * que el admin/super_admin supervisa); luego el estado (finalizada, en
     * corrección, borrador) y por último la más reciente.
     *
     * @param  Collection<int, Evaluacion>  $evaluaciones
     */
    private function seleccionarEvaluacionVisible($evaluaciones): ?Evaluacion
    {
        return $evaluaciones
            ->sortByDesc(fn (Evaluacion $e) => [
                $e->evaluador?->subrole === 'evaluador' ? 1 : 0,
                match ($e->estado) {
                    'finalizada' => 3,
                    'correccion_solicitada' => 2,
                    default => 1,
                },
                $e->updated_at?->getTimestamp() ?? 0,
                $e->id,
            ])
            ->first();
    }

    /**
     * La evaluación que ve y edita `$actor` entre las de una postulación. Cada aspirante tiene UNA evaluación compartida por
     * todo el que califica; quien ya tenía una propia de datos antiguos (una fila por evaluador) sigue con la suya, para no
     * cambiar en silencio lo que otra persona dejó guardado ni las referencias que se designaron sobre ella.
     */
    private function evaluacionDe(User $actor, $evaluaciones): ?Evaluacion
    {
        // El Instructor/super_admin siempre trabaja sobre la más representativa (ver seleccionarEvaluacionVisible).
        if (in_array($actor->role, [Role::Instructor, Role::SuperAdmin], true)) {
            return $this->seleccionarEvaluacionVisible($evaluaciones);
        }

        return $evaluaciones->firstWhere('evaluador_id', $actor->id) ?? $this->seleccionarEvaluacionVisible($evaluaciones);
    }

    private function presentar(Postulacion $p, ?Evaluacion $e, ?User $actor = null, bool $conCorreccion = false): array
    {
        // Solo cuentan los documentos OBLIGATORIOS y APLICABLES que el
        // aspirante ya cargó (misma regla que el cálculo del 60 %). No existe
        // un estado de validación en la base: "cargado" es lo único que se
        // puede afirmar. La libreta militar de una mujer no aplica.
        $libretaNoAplica = ReglaLibreta::noAplica($p->user?->perfilAspirante, $p->datosPersonales);

        $requeridos = ($p->convocatoria?->documentos ?? collect())
            ->filter(fn (Parametro $d) => (bool) $d->pivot->obligatorio
                && ! ($d->codigo === Parametro::DOC_LIBRETA_MILITAR && $libretaNoAplica));

        $docsRequeridos = $requeridos->count();
        $docsCargados = $p->documentos
            ->whereIn('parametro_id', $requeridos->pluck('id'))
            ->count();

        return [
            'id' => $p->id,
            // Rondas de corrección de la postulación (compartidas entre evaluadores): solo en el detalle, no en el listado.
            'correccion' => $conCorreccion ? app(RondasCorreccion::class)->resumen($p, $actor) : null,
            'estado' => $p->estado?->nombre ?? $p->estado?->codigo,
            'aspirante' => [
                'id' => $p->user_id,
                'name' => $p->user?->name,
                'email' => $p->user?->email,
            ],
            'convocatoria' => [
                'id' => $p->convocatoria?->id,
                'titulo' => $p->convocatoria?->nombre,
                'estado' => $p->convocatoria?->estado?->codigo,
                // Fecha informativa de inicio de la evaluación: no bloquea nada.
                'fecha_evaluacion' => $p->convocatoria?->fecha_evaluacion?->toDateString(),
                // Requisitos que pidió la convocatoria: cada línea es un ítem del checklist del evaluador.
                'requisitos' => [
                    'formacion' => $p->convocatoria?->formacion,
                    'experiencia' => $p->convocatoria?->experiencia,
                    'competencias' => $p->convocatoria?->competencias,
                    'conocimientos_especificos' => $p->convocatoria?->conocimientos_especificos,
                ],
            ],
            // Puntos máximos de cada documento y habilidad y de cada bloque (solo en el detalle; ver PuntajeDeEvaluacion).
            'puntos' => $conCorreccion ? app(PuntajeDeEvaluacion::class)->puntos($p) : null,
            'documentos' => [
                'total' => $docsRequeridos,
                'cargados' => $docsCargados,
            ],
            'skills' => $p->convocatoria?->skills?->map(function ($cs) use ($p, $e) {
                $declarada = $p->skills->firstWhere('convocatoria_skill_id', $cs->id);

                return [
                    'id' => $cs->id,
                    'nombre' => $cs->nombre,
                    'declarada' => $declarada !== null,
                    'certificada' => $declarada?->tieneCertificado() ?? false,
                    // Id de la habilidad del aspirante: sirve para abrir su certificado (null si no la declaró).
                    'postulacion_skill_id' => $declarada?->id,
                    // Porcentaje de la habilidad (null = sin porcentaje) y lo que marcó el evaluador («skill-{id}»).
                    'ponderacion' => $cs->ponderacion !== null ? (float) $cs->ponderacion : null,
                    'marca' => $e?->perfil['skill-'.$cs->id] ?? null,
                ];
            })->values() ?? [],
            'evaluacion' => $e ? [
                'id' => $e->id,
                'evaluador_id' => $e->evaluador_id,
                'evaluador' => $e->evaluador?->name ?? $e->evaluador?->email,
                'es_propia' => $actor !== null && (int) $e->evaluador_id === (int) $actor->id,
                'puntaje_total' => $e->puntaje_total,
                // Sube con cada cambio real: la pantalla lo manda al guardar para no pisar lo que otra persona guardó antes.
                'revision' => (int) $e->revision,
                'estado' => $e->estado,
                'observaciones' => $e->observaciones,
                'cumplimiento' => $e->cumplimiento,
                'pasa_seleccion' => $e->pasa_seleccion,
                'fecha' => $e->created_at?->toDateString(),
                'correccion_enviada_at' => $e->correccion_enviada_at?->toIso8601String(),
                'fecha_limite_correccion' => $e->fecha_limite_correccion?->toIso8601String(),
                'correccion_estado' => $e->estadoCorreccion($p),
                'perfil' => $e->perfil,
                'documentos_actualizados' => $this->documentosActualizados($p, $e),
                // Aviso de reapertura: la evaluación finalizada volvió a «en proceso» por un cambio documental.
                'reabierta' => $e->motivo_reapertura !== null
                    ? ['motivo' => $e->motivo_reapertura, 'at' => $e->reabierta_at?->toIso8601String()]
                    : null,
                'criterios' => $e->relationLoaded('detalles')
                    ? $e->detalles->map(fn ($d) => [
                        'criterio' => $d->criterio,
                        'puntaje' => $d->puntaje,
                        'ponderacion' => $d->ponderacion,
                    ])
                    : [],
            ] : null,
        ];
    }

    /**
     * Identificadores "doc-{parametro_id}" de los documentos requeridos cuyo
     * archivo se subió o reemplazó DESPUÉS de la última revisión del evaluador.
     *
     * @return array<int, string>
     */
    private function documentosActualizados(?Postulacion $p, ?Evaluacion $e): array
    {
        if (! $p || ! $e || ! $e->updated_at) {
            return [];
        }

        // Con rondas de corrección: documentos marcados que cambiaron de archivo DESDE la última solicitud (no depende de
        // que otro evaluador vuelva a guardar su evaluación).
        $servicio = app(RondasCorreccion::class);
        $ronda = $servicio->rondas($p)->last();
        if ($ronda) {
            return array_map(
                fn ($id) => 'doc-'.$id,
                $servicio->reemplazados($p, $ronda, array_map('intval', $ronda->documentos_marcados ?? [])),
            );
        }

        $evalUpdated = Carbon::parse($e->updated_at);

        return $p->documentos
            ->whereNotNull('parametro_id')
            ->filter(fn ($doc) => $doc->updated_at && Carbon::parse($doc->updated_at)->gt($evalUpdated))
            ->map(fn ($doc) => 'doc-'.$doc->parametro_id)
            ->values()
            ->all();
    }
}
