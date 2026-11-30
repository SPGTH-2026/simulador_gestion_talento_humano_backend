<?php

namespace App\Http\Controllers\Api;

use App\Enums\PostulacionEstado;
use App\Http\Controllers\Controller;
use App\Models\Postulacion;
use App\Models\SeleccionResultadoPublico;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Resultado final de Selección de UNA postulación propia. Una postulación ajena responde 404. Solo expone el resultado público y su
 * fecha: nunca la decisión interna, el motivo, quién decidió, el historial ni datos de otros aspirantes.
 */
class ResultadoSeleccionPropioController extends Controller
{
    public function show(Request $request, Postulacion $postulacion): JsonResponse
    {
        if ($postulacion->user_id !== $request->user()->id) {
            abort(404, 'Postulación no encontrada.');
        }

        $publico = SeleccionResultadoPublico::query()->where('postulacion_id', $postulacion->id)->first();
        if ($publico !== null) {
            return response()->json(['data' => [
                'aplica' => true,
                'publicado' => true,
                'resultado' => $publico->resultado,
                'publicado_at' => $publico->publicado_at->toIso8601String(),
            ]]);
        }

        // Sin resultado publicado, solo participa quien está postulada y no la descartó: el resto (borrador, retirada) no tiene bloque.
        $participa = $postulacion->estado?->codigo === PostulacionEstado::Postulada->value && $postulacion->descartada_at === null;

        return response()->json(['data' => ['aplica' => $participa, 'publicado' => false]]);
    }
}
