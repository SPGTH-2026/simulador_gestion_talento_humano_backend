<?php

// «Corrección respondida» se presenta como «Corrección enviada»: los avisos nuevos se guardan así y los antiguos se muestran así sin
// reescribir sus filas (el tipo interno `correccion_respondida` no cambia).

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\TipoNotificacion;
use App\Models\Notificacion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotificacionCorreccionEnviadaTest extends TestCase
{
    use RefreshDatabase;

    public function test_un_aviso_antiguo_de_correccion_respondida_se_muestra_como_enviada_sin_cambiar_la_fila(): void
    {
        $usuario = User::factory()->create(['role' => Role::SuperAdmin->value]);
        $antiguo = Notificacion::forceCreate([
            'user_id' => $usuario->id, 'tipo' => TipoNotificacion::CorreccionRespondida->value,
            'titulo' => 'Corrección respondida', 'mensaje' => 'Ana Ruiz respondió la corrección de su postulación a Instructor ADSO.',
        ]);
        $otro = Notificacion::forceCreate([
            'user_id' => $usuario->id, 'tipo' => TipoNotificacion::PostulacionEnviada->value,
            'titulo' => 'Postulación enviada', 'mensaje' => 'Ana Ruiz respondió la corrección de algo.',
        ]);

        $datos = collect($this->actingAs($usuario)->getJson('/api/notificaciones?estado=todas')->assertOk()->json('data'))->keyBy('id');

        $this->assertSame('correccion_respondida', $datos[$antiguo->id]['tipo']);
        $this->assertSame('Corrección enviada', $datos[$antiguo->id]['titulo']);
        $this->assertSame('Ana Ruiz envió la corrección de su postulación a Instructor ADSO. Queda pendiente de revisión.', $datos[$antiguo->id]['mensaje']);
        // Otro tipo no se toca, aunque su texto se parezca.
        $this->assertSame('Ana Ruiz respondió la corrección de algo.', $datos[$otro->id]['mensaje']);
        // La fila conserva lo que se guardó.
        $this->assertSame('Corrección respondida', $antiguo->fresh()->titulo);
    }
}
