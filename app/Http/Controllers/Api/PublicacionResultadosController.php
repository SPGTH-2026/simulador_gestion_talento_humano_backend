<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResultadosDocumentales;
use App\Http\Controllers\Controller;
use App\Services\Seleccion\PublicadorResultados;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Publicación de los resultados de Selección (personal con seleccion:decidir y alcance sobre la ficha de la convocatoria).
 * Una convocatoria fuera de las fichas del actor responde 404. Los ids llegan como enteros para resolver el 403 antes que el 404.
 */
class PublicacionResultadosController extends Controller
{
    use ResultadosDocumentales;

    public function __construct(private readonly PublicadorResultados $publicador) {}

    /** Resumen de lo que se publicaría y de lo que lo impide (no cambia nada). */
    public function show(Request $request, int $convocatoria): JsonResponse
    {
        $convocatoria = $this->convocatoriaEnAlcance($request->user(), $convocatoria);
        $analisis = $this->publicador->analizar($convocatoria);
        unset($analisis['resultados'], $analisis['por_cupos_ids'], $analisis['lista_version']);

        return response()->json(['data' => $analisis]);
    }

    public function store(Request $request, int $convocatoria): JsonResponse
    {
        $convocatoria = $this->convocatoriaEnAlcance($request->user(), $convocatoria);
        $resultado = $this->publicador->publicar($convocatoria, $request->user(), $request->boolean('confirmar_pendientes'));

        return response()->json(['data' => $resultado], $resultado['ya_publicada'] ? 200 : 201);
    }
}
