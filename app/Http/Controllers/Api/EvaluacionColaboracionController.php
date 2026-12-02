<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Http\Controllers\Api\Concerns\PresentaEvaluacion;
use App\Http\Controllers\Api\Concerns\ValidaEvaluacion;
use App\Http\Controllers\Controller;
use App\Models\Evaluacion;
use App\Models\Postulacion;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Cada aspirante tiene UNA evaluación, compartida por todo el que califica (aprendices, instructor, super admin). Este servicio
 * avisa quién más tiene abierta la pantalla y dice en qué revisión va la evaluación, para que la pantalla se mantenga al día
 * sola: si la revisión cambió, la pantalla pide la evaluación completa y mezcla los cambios del otro con los suyos.
 */
class EvaluacionColaboracionController extends Controller
{
    use PresentaEvaluacion;
    use ValidaEvaluacion;

    /** Una persona cuenta como «presente» si su pantalla avisó hace menos de este tiempo (la pantalla avisa cada pocos segundos). */
    public const SEGUNDOS_PRESENCIA = 30;

    /** La lista de quiénes han pasado por la evaluación se conserva un poco más que cada aviso, para poder depurarla. */
    private const SEGUNDOS_INDICE = 300;

    /**
     * Registra que quien llama tiene abierta la evaluación y devuelve quién más la tiene abierta y la revisión actual.
     * Es POST porque deja constancia de la presencia; no cambia ninguna evaluación.
     */
    public function latido(Request $request, Postulacion $postulacion): JsonResponse
    {
        $this->autorizar($request, $postulacion);
        $actor = $request->user();

        $this->marcarPresente($postulacion, $actor);

        $evaluacion = $this->evaluacionDe($actor, Evaluacion::query()->where('postulacion_id', $postulacion->id)->get());

        return response()->json(['data' => [
            'presentes' => $this->presentes($postulacion, $actor),
            // null = todavía nadie guardó la evaluación.
            'revision' => $evaluacion ? (int) $evaluacion->revision : null,
            'estado' => $evaluacion?->estado,
            'actualizada_en' => $evaluacion?->updated_at?->toIso8601String(),
        ]]);
    }

    private function claveIndice(Postulacion $postulacion): string
    {
        return "evaluacion.presencia.{$postulacion->id}";
    }

    private function clavePersona(Postulacion $postulacion, int $userId): string
    {
        return "evaluacion.presencia.{$postulacion->id}.{$userId}";
    }

    private function marcarPresente(Postulacion $postulacion, User $actor): void
    {
        Cache::put($this->clavePersona($postulacion, $actor->id), true, self::SEGUNDOS_PRESENCIA);

        // Dos avisos simultáneos pueden pisarse en la lista; el siguiente aviso (en pocos segundos) la repone.
        $ids = Cache::get($this->claveIndice($postulacion), []);
        if (! in_array($actor->id, $ids, true)) {
            $ids[] = $actor->id;
        }
        Cache::put($this->claveIndice($postulacion), $ids, self::SEGUNDOS_INDICE);
    }

    /** @return array<int, array{id: int, name: string, rol: string}> */
    private function presentes(Postulacion $postulacion, User $actor): array
    {
        $ids = array_values(array_filter(
            Cache::get($this->claveIndice($postulacion), []),
            fn ($id) => (int) $id !== (int) $actor->id && Cache::has($this->clavePersona($postulacion, (int) $id)),
        ));

        if ($ids === []) {
            return [];
        }

        return User::query()->whereIn('id', $ids)->orderBy('name')->get(['id', 'name', 'email', 'role', 'subrole'])
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name ?: $u->email, 'rol' => $this->etiquetaDeRol($u)])
            ->values()->all();
    }

    /** Nombre legible del rol de quien califica. */
    private function etiquetaDeRol(User $usuario): string
    {
        return match ($usuario->role) {
            Role::SuperAdmin => 'Super administrador',
            Role::Instructor => 'Instructor',
            default => $usuario->subrole === 'evaluador' ? 'Aprendiz evaluador' : 'Aprendiz',
        };
    }
}
