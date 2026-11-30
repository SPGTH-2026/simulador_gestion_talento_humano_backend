<?php

namespace App\Services\Notificaciones;

use App\Enums\TipoNotificacion;
use App\Models\Postulacion;

/**
 * Avisos del resultado final de Selección. Se crean dentro de la transacción que publica o rectifica: si esta se deshace,
 * el aviso también. El texto no dice el resultado (la lista de avisos no lo revela): se consulta en la postulación.
 */
final class AvisosResultados
{
    public const DESTINO = '#resultado-seleccion';

    public function __construct(private readonly Notificador $notificador) {}

    public function publicado(Postulacion $postulacion): void
    {
        $this->enviar($postulacion, 'Resultado de selección publicado', 'Ya puedes consultar el resultado de selección de tu postulación a %s.');
    }

    public function actualizado(Postulacion $postulacion): void
    {
        $this->enviar($postulacion, 'Resultado de selección actualizado', 'El resultado de selección de tu postulación a %s cambió. Consúltalo en tu postulación.');
    }

    private function enviar(Postulacion $postulacion, string $titulo, string $plantilla): void
    {
        $postulacion->loadMissing('user', 'convocatoria:id,nombre');

        $this->notificador->enviar(
            $postulacion->user,
            TipoNotificacion::ResultadoSeleccion,
            $titulo,
            sprintf($plantilla, $postulacion->convocatoria->nombre),
            "/postulaciones/{$postulacion->id}/documentos".self::DESTINO,
        );
    }
}
