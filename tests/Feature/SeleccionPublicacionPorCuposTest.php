<?php

namespace Tests\Feature;

use App\Models\Notificacion;
use App\Models\SeleccionDecision;
use App\Models\SeleccionDecisionEvento;
use App\Models\SeleccionResultadoPublico;
use App\Services\Seleccion\PublicadorResultados;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SeleccionDecisionAyudas;
use Tests\TestCase;

/** Publicar con los cupos agotados: los finalistas sin decisión quedan «No seleccionado» con motivo predeterminado y confirmación. */
class SeleccionPublicacionPorCuposTest extends TestCase
{
    use RefreshDatabase;
    use SeleccionDecisionAyudas;

    private function ruta($convocatoria): string
    {
        return "/api/seleccion/convocatorias/{$convocatoria->id}/resultados";
    }

    public function test_con_cupos_agotados_no_bloquea_pero_exige_confirmacion_y_dice_cuantos(): void
    {
        [$seleccionador, $convocatoria, [$a, $b, $c], $version] = $this->escenario(1, 3);
        $this->decidir($seleccionador, $convocatoria, $a, 'seleccionado', $version)->assertCreated();

        $vista = $this->actingAs($seleccionador)->getJson($this->ruta($convocatoria))->assertOk();
        $vista->assertJsonPath('data.puede_publicar', true)->assertJsonPath('data.requiere_confirmacion', true)
            ->assertJsonPath('data.resumen.por_cupos', 2)->assertJsonPath('data.resumen.finalistas_no_seleccionados', 2);
        $this->assertSame([], $vista->json('data.bloqueos'));

        // Sin confirmar no se publica ni se crea nada.
        $this->actingAs($seleccionador)->postJson($this->ruta($convocatoria).'/publicar')->assertStatus(409)->assertJsonPath('codigo', 'confirmacion_requerida');
        $this->assertSame(1, SeleccionDecision::count());
        $this->assertSame(0, SeleccionResultadoPublico::count());
    }

    public function test_al_confirmar_quedan_no_seleccionados_con_motivo_historial_y_aviso(): void
    {
        [$seleccionador, $convocatoria, [$a, $b, $c]] = $this->escenario(1, 3);
        $version = $this->actingAs($seleccionador)->getJson("/api/seleccion/convocatorias/{$convocatoria->id}/decisiones")->json('meta.lista.version');
        $this->decidir($seleccionador, $convocatoria, $a, 'seleccionado', $version)->assertCreated();

        $this->actingAs($seleccionador)->postJson($this->ruta($convocatoria).'/publicar', ['confirmar_pendientes' => true])->assertCreated()->assertJsonPath('data.publicados', 3);

        foreach ([$b, $c] as $p) {
            $decision = SeleccionDecision::where('postulacion_id', $p->id)->sole();
            $this->assertSame('no_seleccionado', $decision->resultado);
            $this->assertSame(PublicadorResultados::MOTIVO_SIN_CUPO, $decision->motivo);
            $this->assertSame($seleccionador->id, (int) $decision->decidido_por);
            $this->assertSame(1, SeleccionDecisionEvento::where('decision_id', $decision->id)->count());
            $this->assertSame('no_seleccionado', SeleccionResultadoPublico::where('postulacion_id', $p->id)->value('resultado'));
        }
        $this->assertSame('seleccionado', SeleccionResultadoPublico::where('postulacion_id', $a->id)->value('resultado'));
        $this->assertSame(3, Notificacion::where('tipo', 'resultado_seleccion')->count());
        // Cupos: el seleccionado sigue ocupando el único cupo; nada se seleccionó automáticamente.
        $this->assertSame(1, SeleccionDecision::where('resultado', 'seleccionado')->count());
    }

    public function test_con_cupos_disponibles_sigue_siendo_obligatorio_decidir_a_mano(): void
    {
        [$seleccionador, $convocatoria, [$a, $b, $c], $version] = $this->escenario(2, 3);
        $this->decidir($seleccionador, $convocatoria, $a, 'seleccionado', $version)->assertCreated();

        $vista = $this->actingAs($seleccionador)->getJson($this->ruta($convocatoria))->assertOk();
        $vista->assertJsonPath('data.puede_publicar', false)->assertJsonPath('data.requiere_confirmacion', false)
            ->assertJsonPath('data.bloqueos.0.codigo', 'decisiones_pendientes');
        $this->actingAs($seleccionador)->postJson($this->ruta($convocatoria).'/publicar', ['confirmar_pendientes' => true])->assertStatus(409)->assertJsonPath('codigo', 'publicacion_bloqueada');
        $this->assertSame(1, SeleccionDecision::count());
    }

    public function test_publicar_dos_veces_no_repite_decisiones_ni_avisos(): void
    {
        [$seleccionador, $convocatoria, [$a], $version] = $this->escenario(1, 3);
        $this->decidir($seleccionador, $convocatoria, $a, 'seleccionado', $version)->assertCreated();

        $this->actingAs($seleccionador)->postJson($this->ruta($convocatoria).'/publicar', ['confirmar_pendientes' => true])->assertCreated();
        $this->actingAs($seleccionador)->postJson($this->ruta($convocatoria).'/publicar', ['confirmar_pendientes' => true])->assertOk()->assertJsonPath('data.ya_publicada', true);

        $this->assertSame(3, SeleccionDecision::count());
        $this->assertSame(3, Notificacion::where('tipo', 'resultado_seleccion')->count());
    }
}
