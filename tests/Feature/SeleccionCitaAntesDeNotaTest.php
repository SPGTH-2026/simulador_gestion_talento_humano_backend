<?php

// Selección: primero se cita y después se registra la nota. Una nota nueva exige la cita vigente de SU actividad y la deja «realizada»
// en la misma transacción; corregir una nota existente (también las históricas sin cita) no exige ni cierra nada; una actividad
// calificada no admite citas nuevas y su cita realizada ya no se reprograma ni se cancela.

namespace Tests\Feature;

use App\Models\Notificacion;
use App\Models\SeleccionCalificacion;
use App\Models\SeleccionCitacion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CitacionesAyudas;
use Tests\Concerns\SeleccionCalificacionAyudas;
use Tests\TestCase;

class SeleccionCitaAntesDeNotaTest extends TestCase
{
    use CitacionesAyudas;
    use RefreshDatabase;
    use SeleccionCalificacionAyudas;

    public function test_sin_cita_no_se_registra_la_nota_y_la_pantalla_lo_explica(): void
    {
        [$seleccionador, $convocatoria, $postulacion] = $this->escenario();

        $this->actingAs($seleccionador)->getJson($this->url($convocatoria, $postulacion))
            ->assertOk()
            ->assertJsonPath('data.actividades.entrevista.requiere_cita', true)
            ->assertJsonPath('data.actividades.entrevista.cita_vigente', null);

        $this->calificar($seleccionador, $convocatoria, $postulacion, 'entrevista', ['nota' => 8], conCita: false)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('citacion');
        $this->assertSame(0, SeleccionCalificacion::count());
    }

    public function test_la_cita_de_otra_actividad_o_una_cancelada_no_habilitan_la_nota(): void
    {
        [$seleccionador, $convocatoria, $postulacion] = $this->escenario();

        // Cita de entrevista: no habilita la prueba técnica.
        $this->programar($seleccionador, $convocatoria, $postulacion, ['actividad' => 'entrevista'])->assertCreated();
        $this->calificar($seleccionador, $convocatoria, $postulacion, 'prueba_tecnica', ['nota' => 7], conCita: false)
            ->assertUnprocessable()->assertJsonValidationErrors('citacion');

        // Cita de prueba técnica cancelada: tampoco.
        $id = $this->programar($seleccionador, $convocatoria, $postulacion, ['actividad' => 'prueba_tecnica'])->json('data.id');
        $this->actingAs($seleccionador)->postJson($this->urlCita($convocatoria, $postulacion, "/{$id}/cancelar"), ['motivo' => 'El candidato pidió otra fecha.'])->assertOk();
        $this->calificar($seleccionador, $convocatoria, $postulacion, 'prueba_tecnica', ['nota' => 7], conCita: false)
            ->assertUnprocessable()->assertJsonValidationErrors('citacion');

        $this->assertSame(0, SeleccionCalificacion::count());
    }

    public function test_con_su_cita_la_nota_se_registra_y_la_cita_queda_realizada_sin_tocar_la_otra_actividad(): void
    {
        [$seleccionador, $convocatoria, $postulacion] = $this->escenario();
        $entrevista = $this->programar($seleccionador, $convocatoria, $postulacion, ['actividad' => 'entrevista'])->json('data.id');
        $prueba = $this->programar($seleccionador, $convocatoria, $postulacion, ['actividad' => 'prueba_tecnica'])->json('data.id');
        $avisosAntes = Notificacion::count();

        $this->calificar($seleccionador, $convocatoria, $postulacion, 'entrevista', ['nota' => 8], conCita: false)
            ->assertCreated()
            ->assertJsonPath('data.actividades.entrevista.requiere_cita', false)
            ->assertJsonPath('data.actividades.entrevista.cita_vigente', null)
            ->assertJsonPath('data.actividades.prueba_tecnica.cita_vigente.id', $prueba);

        $cita = SeleccionCitacion::find($entrevista);
        $this->assertSame(SeleccionCitacion::REALIZADA, $cita->estado);
        $this->assertNull($cita->vigente);
        $this->assertSame(['programada', 'realizada'], $cita->eventos()->pluck('tipo')->all());
        $this->assertSame(SeleccionCitacion::PROGRAMADA, SeleccionCitacion::find($prueba)->estado);
        // Cerrar la cita no envía avisos nuevos.
        $this->assertSame($avisosAntes, Notificacion::count());
    }

    public function test_si_falla_el_guardado_de_la_nota_la_cita_sigue_programada(): void
    {
        [$seleccionador, $convocatoria, $postulacion] = $this->escenario();
        $id = $this->programar($seleccionador, $convocatoria, $postulacion)->json('data.id');

        SeleccionCalificacion::creating(fn () => throw new \RuntimeException('Fallo simulado al guardar la nota.'));
        $this->calificar($seleccionador, $convocatoria, $postulacion, 'entrevista', ['nota' => 8], conCita: false)->assertServerError();

        $cita = SeleccionCitacion::find($id);
        $this->assertSame(SeleccionCitacion::PROGRAMADA, $cita->estado);
        $this->assertTrue($cita->vigente);
        $this->assertSame(['programada'], $cita->eventos()->pluck('tipo')->all());
        $this->assertSame(0, SeleccionCalificacion::count());
    }

    public function test_corregir_o_reenviar_una_nota_no_exige_cita_ni_repite_el_cierre(): void
    {
        [$seleccionador, $convocatoria, $postulacion] = $this->escenario();
        $id = $this->programar($seleccionador, $convocatoria, $postulacion)->json('data.id');
        $this->calificar($seleccionador, $convocatoria, $postulacion, 'entrevista', ['nota' => 8], conCita: false)->assertCreated();
        $avisos = Notificacion::count();

        // Reenvío idéntico (doble clic) y corrección con motivo: sin cita vigente, sin eventos nuevos ni avisos.
        $this->calificar($seleccionador, $convocatoria, $postulacion, 'entrevista', ['nota' => 8], conCita: false)->assertOk();
        $this->calificar($seleccionador, $convocatoria, $postulacion, 'entrevista', ['nota' => 9, 'motivo' => 'Error al transcribir la nota.'], conCita: false)->assertOk();

        $this->assertSame(['programada', 'realizada'], SeleccionCitacion::find($id)->eventos()->pluck('tipo')->all());
        $this->assertSame(1, SeleccionCitacion::count());
        $this->assertSame($avisos, Notificacion::count());
    }

    public function test_una_nota_historica_sin_cita_se_puede_corregir_y_no_se_inventa_una_cita(): void
    {
        [$seleccionador, $convocatoria, $postulacion] = $this->escenario();
        SeleccionCalificacion::create([
            'convocatoria_id' => $convocatoria->id, 'postulacion_id' => $postulacion->id, 'actividad' => 'entrevista',
            'nota' => '6.00', 'fecha_realizacion' => now('America/Bogota')->subDays(5)->toDateString(), 'registrado_por' => $seleccionador->id,
        ]);

        $this->calificar($seleccionador, $convocatoria, $postulacion, 'entrevista', ['nota' => 7, 'motivo' => 'Revisión del acta de la entrevista.'], conCita: false)
            ->assertOk()
            ->assertJsonPath('data.actividades.entrevista.requiere_cita', false);
        $this->assertSame(0, SeleccionCitacion::count());
    }

    public function test_una_actividad_calificada_no_admite_citas_nuevas_ni_cambios_en_la_realizada(): void
    {
        [$seleccionador, $convocatoria, $postulacion] = $this->escenario();
        $id = $this->programar($seleccionador, $convocatoria, $postulacion)->json('data.id');
        $this->calificar($seleccionador, $convocatoria, $postulacion, 'entrevista', ['nota' => 8], conCita: false)->assertCreated();

        $this->programar($seleccionador, $convocatoria, $postulacion)->assertUnprocessable()->assertJsonValidationErrors('actividad');
        $this->actingAs($seleccionador)->putJson($this->urlCita($convocatoria, $postulacion, "/{$id}"), $this->cuerpo())
            ->assertUnprocessable()->assertJsonValidationErrors('citacion');
        $this->actingAs($seleccionador)->postJson($this->urlCita($convocatoria, $postulacion, "/{$id}/cancelar"), ['motivo' => 'Ya no se necesita esta cita.'])
            ->assertUnprocessable()->assertJsonValidationErrors('citacion');

        // La consulta de citas marca la actividad calificada para no ofrecer «Programar».
        $this->actingAs($seleccionador)->getJson($this->urlCita($convocatoria, $postulacion))
            ->assertOk()
            ->assertJsonPath('data.actividades.0.calificada', true)
            ->assertJsonPath('data.actividades.1.calificada', false)
            ->assertJsonPath('data.citaciones.0.estado', 'realizada');
        $this->assertSame(SeleccionCitacion::REALIZADA, SeleccionCitacion::find($id)->estado);
    }

    public function test_el_aspirante_ve_la_cita_realizada_como_antecedente_y_no_como_pendiente(): void
    {
        [$seleccionador, $convocatoria, $postulacion] = $this->escenario();
        $this->programar($seleccionador, $convocatoria, $postulacion, ['actividad' => 'entrevista']);
        $prueba = $this->programar($seleccionador, $convocatoria, $postulacion, ['actividad' => 'prueba_tecnica'])->json('data.id');
        $this->calificar($seleccionador, $convocatoria, $postulacion, 'entrevista', ['nota' => 8], conCita: false)->assertCreated();

        $citas = $this->actingAs($postulacion->user)->getJson('/api/citaciones')->assertOk()->json('data');
        $this->assertSame([[$prueba, 'programada'], [$citas[1]['id'], 'realizada']], array_map(fn ($c) => [$c['id'], $c['estado']], $citas));
    }
}
