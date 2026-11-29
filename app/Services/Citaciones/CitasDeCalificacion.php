<?php

namespace App\Services\Citaciones;

use App\Models\SeleccionCalificacion;
use App\Models\SeleccionCitacion;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Vínculo entre citaciones y calificaciones de Selección (por candidato y actividad):
 *  - Primero se cita y después se registra la nota: una nota NUEVA exige la cita vigente (programada) de esa misma actividad. Una cita
 *    de otra actividad o cancelada no sirve. No se exige que la fecha de la cita ya haya pasado.
 *  - Al registrar esa nota, la cita pasa a «realizada» (deja de ser vigente y queda como antecedente con su evento). Todo ocurre dentro
 *    de la transacción de la nota: si la nota falla, la cita sigue programada.
 *  - Corregir una nota existente no exige cita ni vuelve a cerrar nada (las notas anteriores a esta regla pueden no tener cita).
 *  - Una actividad ya calificada no admite citas nuevas.
 */
final class CitasDeCalificacion
{
    public const MENSAJE_SIN_CITA = 'Primero programa la cita de esta actividad; después podrás registrar la nota.';

    /** La cita vigente de la actividad, bloqueada para la transacción. Sin ella, rechaza el registro de la nota. */
    public function exigirVigente(int $postulacionId, string $actividad): SeleccionCitacion
    {
        $cita = SeleccionCitacion::query()
            ->where('postulacion_id', $postulacionId)->where('actividad', $actividad)
            ->where('estado', SeleccionCitacion::PROGRAMADA)->where('vigente', true)
            ->lockForUpdate()->first();

        return $cita ?? throw ValidationException::withMessages(['citacion' => self::MENSAJE_SIN_CITA]);
    }

    /** Marca la cita como realizada al registrarse su nota. Sin aviso nuevo para el aspirante. */
    public function marcarRealizada(SeleccionCitacion $cita, User $actor, SeleccionCalificacion $nota): void
    {
        $cita->update(['estado' => SeleccionCitacion::REALIZADA, 'vigente' => null]);
        $cita->eventos()->create(['tipo' => 'realizada', 'usuario_id' => $actor->id, 'detalle' => ['calificacion_id' => $nota->id]]);
    }

    /** ¿La actividad del candidato ya tiene nota? Entonces no admite citas nuevas. */
    public function yaCalificada(int $postulacionId, string $actividad): bool
    {
        return SeleccionCalificacion::query()->where('postulacion_id', $postulacionId)->where('actividad', $actividad)->exists();
    }

    /**
     * Para la pantalla de calificaciones: la cita vigente de cada actividad (o null), para mostrar si ya se puede registrar la nota.
     *
     * @return array<string, array|null>
     */
    public function vigentesPorActividad(int $postulacionId): array
    {
        $citas = SeleccionCitacion::query()
            ->where('postulacion_id', $postulacionId)->where('estado', SeleccionCitacion::PROGRAMADA)->where('vigente', true)
            ->get()->keyBy('actividad');

        return collect(SeleccionCalificacion::ACTIVIDADES)
            ->mapWithKeys(fn (string $a) => [$a => $citas->has($a) ? PresentaCitaciones::presentar($citas->get($a)) : null])
            ->all();
    }
}
