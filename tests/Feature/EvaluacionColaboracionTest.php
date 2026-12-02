<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Evaluacion;
use App\Models\Ficha;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\RondasCorreccionAyudas;
use Tests\TestCase;

/**
 * Cada aspirante tiene UNA evaluación, compartida por todo el que califica (aprendices, instructor, super admin): lo que guarda
 * uno lo ve el otro, y si dos guardan a la vez no se pisan. El servicio de colaboración avisa quién más tiene abierta la pantalla
 * y en qué revisión va la evaluación.
 */
class EvaluacionColaboracionTest extends TestCase
{
    use RefreshDatabase;
    use RondasCorreccionAyudas;

    private function latido($usuario)
    {
        return $this->actingAs($usuario)->postJson("/api/evaluaciones/{$this->postulacion->id}/colaboracion");
    }

    private function guardar($usuario, array $perfil, ?int $revision = null, string $estado = 'en_proceso')
    {
        return $this->actingAs($usuario)->putJson("/api/evaluaciones/{$this->postulacion->id}", array_filter([
            'estado' => $estado,
            'criterios' => [['criterio' => 'Evaluación', 'puntaje' => 0, 'ponderacion' => 1]],
            'perfil' => $perfil,
            'revision' => $revision,
        ], fn ($v) => $v !== null));
    }

    private function ver($usuario)
    {
        return $this->actingAs($usuario)->getJson("/api/evaluaciones/{$this->postulacion->id}");
    }

    // ── Presencia ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_sin_nadie_mas_no_hay_presentes_y_sin_evaluacion_la_revision_es_nula(): void
    {
        $this->latido($this->evaluador)->assertOk()
            ->assertJsonPath('data.presentes', [])
            ->assertJsonPath('data.revision', null);
    }

    public function test_cada_uno_ve_que_el_otro_tiene_la_pantalla_abierta(): void
    {
        $this->latido($this->evaluador)->assertOk();

        $this->latido($this->instructor)->assertOk()
            ->assertJsonCount(1, 'data.presentes')
            ->assertJsonPath('data.presentes.0.id', $this->evaluador->id)
            ->assertJsonPath('data.presentes.0.rol', 'Aprendiz evaluador');

        $this->latido($this->evaluador)
            ->assertJsonPath('data.presentes.0.id', $this->instructor->id)
            ->assertJsonPath('data.presentes.0.rol', 'Instructor');
    }

    public function test_quien_consulta_nunca_aparece_como_presente_a_si_mismo(): void
    {
        $this->latido($this->evaluador);

        $this->latido($this->evaluador)->assertJsonPath('data.presentes', []);
    }

    public function test_quien_deja_de_avisar_deja_de_figurar_como_presente(): void
    {
        $this->latido($this->evaluador);
        $this->latido($this->instructor)->assertJsonCount(1, 'data.presentes');

        Cache::forget("evaluacion.presencia.{$this->postulacion->id}.{$this->evaluador->id}");

        $this->latido($this->instructor)->assertJsonPath('data.presentes', []);
    }

    public function test_fuera_de_la_ficha_se_responde_como_inexistente(): void
    {
        $otraFicha = Ficha::create(['codigo' => '4999001', 'nombre_programa' => 'Otra']);
        $ajeno = User::factory()->create([
            'role' => Role::Aprendiz, 'subrole' => 'evaluador', 'active' => true,
            'email_verified_at' => now(), 'ficha_id' => $otraFicha->id,
        ]);

        $this->latido($ajeno)->assertNotFound();
    }

    public function test_el_aspirante_no_puede_consultar_la_colaboracion(): void
    {
        $this->latido($this->aspirante)->assertForbidden();
    }

    // ── Una sola evaluación compartida ───────────────────────────────────────────────────────────────────────────

    public function test_dos_personas_guardan_sobre_la_misma_evaluacion(): void
    {
        $this->guardar($this->evaluador, ['doc-'.$this->hoja => true])->assertOk();
        $this->guardar($this->instructor, ['doc-'.$this->hoja => true, 'doc-'.$this->identidad => false])->assertOk();
        $this->guardar($this->otroEvaluador, ['doc-'.$this->hoja => false])->assertOk();

        $this->assertSame(1, Evaluacion::where('postulacion_id', $this->postulacion->id)->count());
        // Quien la creó sigue constando como su evaluador.
        $this->assertSame($this->evaluador->id, Evaluacion::where('postulacion_id', $this->postulacion->id)->value('evaluador_id'));
    }

    public function test_lo_que_guarda_uno_lo_ve_el_otro_en_el_detalle_y_en_el_listado(): void
    {
        $this->guardar($this->evaluador, ['doc-'.$this->hoja => true, 'doc-'.$this->identidad => false])->assertOk();

        foreach ([$this->otroEvaluador, $this->instructor] as $otro) {
            $this->ver($otro)->assertOk()
                ->assertJsonPath('data.evaluacion.perfil.doc-'.$this->hoja, true)
                ->assertJsonPath('data.evaluacion.perfil.doc-'.$this->identidad, false);

            $this->actingAs($otro)->getJson('/api/evaluaciones')->assertOk()
                ->assertJsonPath('data.0.evaluacion.estado', 'en_proceso');
        }
    }

    public function test_el_latido_informa_la_revision_y_sube_con_cada_cambio(): void
    {
        $this->guardar($this->evaluador, ['doc-'.$this->hoja => true])->assertOk()->assertJsonPath('data.evaluacion.revision', 1);
        $this->latido($this->instructor)->assertJsonPath('data.revision', 1)->assertJsonPath('data.estado', 'en_proceso');

        $this->guardar($this->instructor, ['doc-'.$this->hoja => false])->assertOk()->assertJsonPath('data.evaluacion.revision', 2);
        $this->latido($this->evaluador)->assertJsonPath('data.revision', 2);
    }

    // ── Control de versión: nadie pisa lo que otro guardó ────────────────────────────────────────────────────────

    public function test_guardar_con_la_revision_vigente_funciona(): void
    {
        $this->guardar($this->evaluador, ['doc-'.$this->hoja => true], 0)->assertOk()->assertJsonPath('data.evaluacion.revision', 1);
        $this->guardar($this->instructor, ['doc-'.$this->hoja => false], 1)->assertOk()->assertJsonPath('data.evaluacion.revision', 2);
    }

    public function test_guardar_con_una_revision_vieja_se_rechaza_y_no_pisa_lo_del_otro(): void
    {
        $this->guardar($this->evaluador, ['doc-'.$this->hoja => true], 0)->assertOk();
        // El instructor también tenía la pantalla en la revisión 1 y guarda primero.
        $this->guardar($this->instructor, ['doc-'.$this->hoja => true, 'doc-'.$this->identidad => true], 1)->assertOk();

        // El evaluador todavía creía estar en la revisión 1: su guardado NO debe borrar lo que acaba de guardar el instructor.
        $this->guardar($this->evaluador, ['doc-'.$this->hoja => false], 1)
            ->assertStatus(409)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'Otra persona acaba de guardar'));

        $this->ver($this->evaluador)->assertJsonPath('data.evaluacion.perfil.doc-'.$this->identidad, true)
            ->assertJsonPath('data.evaluacion.perfil.doc-'.$this->hoja, true);
    }

    public function test_quien_creyo_ser_el_primero_pero_otro_ya_creo_la_evaluacion_recibe_el_aviso(): void
    {
        $this->guardar($this->evaluador, ['doc-'.$this->hoja => true], 0)->assertOk();

        // El instructor abrió la pantalla cuando aún no había evaluación (revisión 0).
        $this->guardar($this->instructor, ['doc-'.$this->hoja => false], 0)->assertStatus(409);
        $this->assertSame(1, Evaluacion::where('postulacion_id', $this->postulacion->id)->count());
    }

    public function test_sin_mandar_revision_el_guardado_sigue_funcionando(): void
    {
        $this->guardar($this->evaluador, ['doc-'.$this->hoja => true])->assertOk();
        $this->guardar($this->instructor, ['doc-'.$this->hoja => false])->assertOk();
    }

    public function test_un_reenvio_identico_no_sube_la_revision(): void
    {
        $this->guardar($this->evaluador, ['doc-'.$this->hoja => true], 0)->assertOk();
        $this->guardar($this->instructor, ['doc-'.$this->hoja => true], 1)->assertOk()->assertJsonPath('data.evaluacion.revision', 1);
    }
}
