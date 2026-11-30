<?php

namespace Tests\Feature;

use App\Models\CorreccionPostulacion;
use App\Models\Evaluacion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\EvaluacionAyudas;
use Tests\TestCase;

/** Al finalizar una evaluación, la ronda de corrección que siga vigente termina: el aspirante ya no puede seguir corrigiendo. */
class EvaluacionFinalizarConCorreccionVigenteTest extends TestCase
{
    use RefreshDatabase;
    use EvaluacionAyudas;

    private function finalizarConRondaVigente(): array
    {
        Storage::fake('local');
        [$evaluador, $aspirante, $postulacion, $cuerpo] = $this->escenarioCorreccion();
        $hoja = $this->parametroId('tipo_documento', 'hoja_de_vida');

        $this->actingAs($evaluador)->putJson("/api/evaluaciones/{$postulacion->id}", $cuerpo('Falta la hoja de vida.'))->assertOk();
        $this->actingAs($aspirante)->withHeaders(['Accept' => 'application/json'])
            ->post("/api/postulaciones/{$postulacion->id}/documentos", ['codigo' => 'hoja_de_vida', 'archivo' => UploadedFile::fake()->create('hoja.pdf', 100, 'application/pdf')])
            ->assertCreated();
        $this->assertSame('vigente', CorreccionPostulacion::where('postulacion_id', $postulacion->id)->sole()->estado());

        $this->actingAs($evaluador)->putJson("/api/evaluaciones/{$postulacion->id}", [
            'estado' => 'finalizada',
            'observaciones' => 'Todo en orden.',
            'criterios' => [['criterio' => 'Evaluación', 'puntaje' => 90, 'ponderacion' => 1]],
            'perfil' => ['doc-'.$hoja => true],
        ])->assertOk();

        return [$aspirante, $postulacion];
    }

    public function test_finalizar_cierra_la_ronda_vigente_sin_marcarla_como_enviada(): void
    {
        [, $postulacion] = $this->finalizarConRondaVigente();

        $ronda = CorreccionPostulacion::where('postulacion_id', $postulacion->id)->sole();
        $this->assertSame('vencida', $ronda->estado());
        $this->assertNull($ronda->respondida_at);
        $this->assertNull($ronda->abierta);
        $this->assertNotNull($ronda->cerrada_at);
        $this->assertSame('finalizada', Evaluacion::where('postulacion_id', $postulacion->id)->value('estado'));
    }

    public function test_el_aspirante_ve_la_ronda_cerrada_y_no_puede_seguir_reemplazando_documentos(): void
    {
        [$aspirante, $postulacion] = $this->finalizarConRondaVigente();

        $this->actingAs($aspirante)->getJson("/api/postulaciones/{$postulacion->id}/correccion")->assertOk()
            ->assertJsonPath('data.correccion.ronda_actual.estado', 'vencida');
        $this->actingAs($aspirante)->postJson("/api/postulaciones/{$postulacion->id}/correccion/enviar")->assertStatus(422);
    }
}
