<?php

namespace App\Services\Seleccion;

use App\Enums\ConvocatoriaEstado;
use App\Enums\PostulacionEstado;
use App\Http\Controllers\Api\Concerns\DecisionesDeSeleccion;
use App\Http\Controllers\Api\Concerns\RankingSeleccion;
use App\Http\Controllers\Api\Concerns\ResultadoAdicional;
use App\Http\Controllers\Api\Concerns\ResultadosDocumentales;
use App\Models\Convocatoria;
use App\Models\Parametro;
use App\Models\Postulacion;
use App\Models\SeleccionDecision;
use App\Models\SeleccionDecisionEvento;
use App\Models\SeleccionResultadoPublico;
use App\Models\User;
use App\Services\Notificaciones\AvisosResultados;
use App\Services\RondasCorreccion;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Publicación explícita de los resultados de Selección.
 *
 * Participantes: postulaciones en estado «postulada», sin marca de descarte y de usuarios activos (borradores, retiradas y
 * descartadas no participan). Las decisiones internas (seleccion_decisiones) NO se tocan: el resultado público vive aparte y un
 * no finalista recibe «no_seleccionado» sin tener ninguna decisión interna.
 *
 * Se puede publicar con la convocatoria en proceso o cerrada, con la lista de finalistas confirmada, vigente y sin revisión,
 * con todos sus finalistas decididos y sin participantes con evaluación documental pendiente ni corrección vigente.
 * Idempotente: bajo el bloqueo de la convocatoria, una segunda publicación no repite nada ni avisa otra vez.
 */
class PublicadorResultados
{
    use DecisionesDeSeleccion;
    use RankingSeleccion;
    use ResultadoAdicional;
    use ResultadosDocumentales;

    /** Cuántos nombres se muestran por cada bloqueo (el resto se cuenta). */
    private const EJEMPLOS = 8;

    /** Motivo interno de los finalistas que quedan sin cupo al publicar. */
    public const MOTIVO_SIN_CUPO = 'No alcanzó cupo disponible al publicar los resultados.';

    public function __construct(private readonly AvisosResultados $avisos, private readonly RondasCorreccion $rondas) {}

    /** Resumen de lo que se haría visible y de lo que lo impide, sin cambiar nada. */
    public function analizar(Convocatoria $convocatoria): array
    {
        $participantes = $this->participantes($convocatoria);
        $nombres = $participantes->mapWithKeys(fn (Postulacion $p) => [$p->id => $p->user->name]);
        $candidatos = $participantes->isEmpty()
            ? collect()
            : $this->evaluarCandidatos($convocatoria, $participantes)['candidatos']->keyBy('id');

        $lista = $this->ultimaLista($convocatoria->id);
        $revisar = $lista === null ? [] : $this->revisionDeLista($lista, $this->construirRanking($convocatoria));
        $finalistas = $lista === null ? collect() : $lista->miembros->pluck('postulacion_id');
        $decisiones = SeleccionDecision::query()->where('convocatoria_id', $convocatoria->id)->pluck('resultado', 'postulacion_id');

        $bloqueos = [];
        $estado = $convocatoria->estado()->value('codigo');
        if (! in_array($estado, [ConvocatoriaEstado::EnProceso->value, ConvocatoriaEstado::Cerrada->value], true)) {
            $bloqueos[] = $this->bloqueo('estado_convocatoria', 'Solo se publican resultados con la convocatoria en proceso o cerrada.', collect());
        }
        if ($participantes->isEmpty()) {
            $bloqueos[] = $this->bloqueo('sin_participantes', 'No hay postulaciones activas a las que publicar un resultado.', collect());
        }
        if ($lista === null) {
            $bloqueos[] = $this->bloqueo('lista_no_confirmada', 'La convocatoria aún no tiene una lista de finalistas confirmada.', collect());
        } elseif ($revisar !== []) {
            $bloqueos[] = $this->bloqueo('lista_requiere_revision', 'La lista de finalistas requiere revisión: cambió una nota o la habilitación de algún finalista.', collect($revisar)->pluck('postulacion_id')->map(fn ($id) => ['id' => $id, 'nombre' => $nombres[$id] ?? null]));
        }
        $sinDecision = $finalistas->reject(fn ($id) => $decisiones->has($id))->values();
        // Con los cupos agotados, un finalista sin decisión ya no puede ser seleccionado: no bloquea. Al publicar (con confirmación) queda
        // «No seleccionado» con un motivo predeterminado. Con cupos disponibles sí hay que decidirlo a mano, porque puede cambiar el resultado.
        $cupos = $this->cupos($convocatoria);
        $porCupos = $cupos['cupos_disponibles'] === 0 ? $sinDecision : collect();
        if ($porCupos->isNotEmpty()) {
            $sinDecision = collect();
        }
        if ($sinDecision->isNotEmpty()) {
            $bloqueos[] = $this->bloqueo('decisiones_pendientes', 'Hay finalistas sin decisión registrada.', $sinDecision->map(fn ($id) => ['id' => $id, 'nombre' => $lista->miembros->firstWhere('postulacion_id', $id)?->postulacion?->user?->name]));
        }
        $evaluacionPendiente = $participantes->filter(fn (Postulacion $p) => in_array($candidatos[$p->id]['estado_documental'] ?? 'pendiente', ['pendiente', 'requiere_revision'], true));
        if ($evaluacionPendiente->isNotEmpty()) {
            $bloqueos[] = $this->bloqueo('evaluacion_pendiente', 'Hay participantes con la evaluación documental pendiente o por revisar.', $evaluacionPendiente->map(fn (Postulacion $p) => ['id' => $p->id, 'nombre' => $p->user->name, 'motivo' => $this->motivoDocumental($candidatos[$p->id] ?? [])]));
        }
        $conCorreccion = $participantes->filter(fn (Postulacion $p) => $this->rondas->rondaVigente($p) !== null);
        if ($conCorreccion->isNotEmpty()) {
            $bloqueos[] = $this->bloqueo('correccion_vigente', 'Hay participantes con una corrección vigente que todavía puede afectar su resultado.', $conCorreccion->map(fn (Postulacion $p) => ['id' => $p->id, 'nombre' => $p->user->name]));
        }

        $resultados = $participantes->mapWithKeys(fn (Postulacion $p) => [$p->id => $decisiones[$p->id] ?? 'no_seleccionado']);
        $sel = $resultados->filter(fn ($r) => $r === 'seleccionado')->count();
        $finalistasNo = $participantes->filter(fn (Postulacion $p) => $finalistas->contains($p->id) && $resultados[$p->id] === 'no_seleccionado')->count();
        $versionLista = $lista?->version;

        return [
            'estado_convocatoria' => $estado,
            'ya_publicada' => $convocatoria->resultados_publicados_at !== null,
            'publicada_en' => $convocatoria->resultados_publicados_at?->toIso8601String(),
            'publicada_por' => $convocatoria->publicador?->name,
            'puede_publicar' => $bloqueos === [] && $convocatoria->resultados_publicados_at === null,
            'resumen' => [
                'participantes' => $participantes->count(),
                'seleccionados' => $sel,
                'finalistas_no_seleccionados' => $finalistasNo,
                'no_finalistas' => $participantes->count() - $sel - $finalistasNo,
                'cupos' => $cupos,
                'por_cupos' => $porCupos->count(),
            ],
            'requiere_confirmacion' => $porCupos->isNotEmpty(),
            'motivo_por_cupos' => self::MOTIVO_SIN_CUPO,
            'bloqueos' => $bloqueos,
            'limitaciones' => $estado === ConvocatoriaEstado::Cerrada->value
                ? ['La convocatoria está cerrada: después de publicar ya no se podrán rectificar decisiones.']
                : ['Con la convocatoria en proceso se pueden rectificar decisiones; cada cambio de resultado se avisa al aspirante. Al cerrarla ya no se podrá rectificar.'],
            'resultados' => $resultados->all(),
            'por_cupos_ids' => $porCupos->all(),
            'lista_version' => $versionLista,
        ];
    }

    /**
     * Publica. Con cupos agotados y finalistas sin decisión, exige `$confirmado` y los deja «No seleccionado» (decisión interna con su
     * historial y el motivo predeterminado). @return array{ya_publicada: bool, publicados: int}
     */
    public function publicar(Convocatoria $convocatoria, User $actor, bool $confirmado = false): array
    {
        return DB::transaction(function () use ($convocatoria, $actor, $confirmado) {
            $fila = Convocatoria::query()->whereKey($convocatoria->id)->lockForUpdate()->firstOrFail();
            if ($fila->resultados_publicados_at !== null) {
                return ['ya_publicada' => true, 'publicados' => 0];
            }

            $analisis = $this->analizar($fila);
            if ($analisis['bloqueos'] !== []) {
                $this->conflicto('publicacion_bloqueada', 'No se pueden publicar los resultados todavía.', ['bloqueos' => $analisis['bloqueos']]);
            }

            if ($analisis['requiere_confirmacion'] && ! $confirmado) {
                $this->conflicto('confirmacion_requerida', 'Confirma que los finalistas sin decisión quedarán como «No seleccionado» por falta de cupo.', ['por_cupos' => $analisis['resumen']['por_cupos']]);
            }
            foreach ($analisis['por_cupos_ids'] as $postulacionId) {
                $decision = SeleccionDecision::create([
                    'convocatoria_id' => $fila->id, 'postulacion_id' => $postulacionId, 'resultado' => 'no_seleccionado',
                    'motivo' => self::MOTIVO_SIN_CUPO, 'lista_version' => $analisis['lista_version'], 'decidido_por' => $actor->id,
                ]);
                SeleccionDecisionEvento::create([
                    'decision_id' => $decision->id, 'resultado_anterior' => null, 'resultado_nuevo' => 'no_seleccionado',
                    'motivo' => self::MOTIVO_SIN_CUPO, 'lista_version' => $analisis['lista_version'], 'actor_id' => $actor->id,
                ]);
            }

            $ahora = now();
            $participantes = $this->participantes($fila)->keyBy('id');
            foreach ($analisis['resultados'] as $postulacionId => $resultado) {
                SeleccionResultadoPublico::create([
                    'convocatoria_id' => $fila->id,
                    'postulacion_id' => $postulacionId,
                    'resultado' => $resultado,
                    'publicado_at' => $ahora,
                    'publicado_por' => $actor->id,
                ]);
                $this->avisos->publicado($participantes[$postulacionId]);
            }
            $fila->forceFill(['resultados_publicados_at' => $ahora, 'resultados_publicados_por' => $actor->id])->save();

            return ['ya_publicada' => false, 'publicados' => count($analisis['resultados'])];
        });
    }

    /**
     * Rectificación (o primera decisión) DESPUÉS de publicar: actualiza el resultado público de esa postulación y avisa solo si
     * cambió. Se llama dentro de la transacción de la decisión, que ya tiene el bloqueo de la convocatoria. Sin publicación no hace nada.
     */
    public function alDecidir(Convocatoria $convocatoria, int $postulacionId, string $resultado, User $actor): void
    {
        if ($convocatoria->resultados_publicados_at === null) {
            return;
        }
        $postulacion = $this->participantes($convocatoria)->firstWhere('id', $postulacionId);
        if ($postulacion === null) {
            return;
        }

        $publico = SeleccionResultadoPublico::query()->where('postulacion_id', $postulacionId)->lockForUpdate()->first();
        if ($publico?->resultado === $resultado) {
            return;
        }

        if ($publico === null) {
            SeleccionResultadoPublico::create(['convocatoria_id' => $convocatoria->id, 'postulacion_id' => $postulacionId, 'resultado' => $resultado, 'publicado_at' => now(), 'publicado_por' => $actor->id]);
            $this->avisos->publicado($postulacion);

            return;
        }

        $publico->update(['resultado' => $resultado, 'publicado_at' => now(), 'publicado_por' => $actor->id]);
        $this->avisos->actualizado($postulacion);
    }

    /** @return Collection<int, Postulacion> */
    private function participantes(Convocatoria $convocatoria): Collection
    {
        $postulada = Parametro::porTemaYCodigo('estado_postulacion', PostulacionEstado::Postulada->value);

        return Postulacion::query()
            ->select('id', 'user_id', 'convocatoria_id')
            ->with('user:id,name')
            ->where('convocatoria_id', $convocatoria->id)
            ->where('estado_id', $postulada->id)
            ->whereNull('descartada_at')
            ->whereHas('user', fn ($u) => $u->where('active', true))
            ->orderBy('id')
            ->get();
    }

    /** @param  Collection<int, array{id: int, nombre: ?string}>  $afectados */
    /**
     * Por qué la evaluación documental de un participante no está lista, con el mismo código que usa el Ranking: habilitacion_pendiente
     * (sin finalizar), referencia_requerida (sin designar), referencia_invalidada (hay que designarla de nuevo) o revision_documental.
     * Si el Ranking no lo distingue devuelve null y quien lo muestra usa el mensaje genérico.
     */
    private function motivoDocumental(array $candidato): ?string
    {
        $codigos = ['habilitacion_pendiente', 'referencia_requerida', 'referencia_invalidada', 'revision_documental'];
        foreach ($candidato['bloqueos'] ?? [] as $b) {
            if (in_array($b['codigo'] ?? null, $codigos, true)) {
                return $b['codigo'];
            }
        }

        return null;
    }

    private function bloqueo(string $codigo, string $mensaje, Collection $afectados): array
    {
        return [
            'codigo' => $codigo,
            'mensaje' => $mensaje,
            'cantidad' => $afectados->count(),
            'afectados' => $afectados->take(self::EJEMPLOS)->values()->all(),
        ];
    }
}
