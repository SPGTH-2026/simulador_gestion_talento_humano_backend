<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Convocatoria;
use App\Models\CorreccionPostulacion;
use App\Models\Notificacion;
use App\Models\Postulacion;
use App\Models\SeleccionDecision;
use App\Models\SeleccionDecisionEvento;
use App\Models\SeleccionResultadoPublico;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SeleccionDecisionAyudas;
use Tests\TestCase;

/** Publicación explícita de los resultados de Selección: quién publica, qué ve el aspirante y cuándo se avisa. */
class SeleccionPublicacionResultadosTest extends TestCase
{
    use RefreshDatabase;
    use SeleccionDecisionAyudas;

    private function resultados(Convocatoria $c): string
    {
        return "/api/seleccion/convocatorias/{$c->id}/resultados";
    }

    private function publicar($actor, Convocatoria $c)
    {
        return $this->actingAs($actor)->postJson($this->resultados($c).'/publicar');
    }

    private function propio(Postulacion $p)
    {
        return $this->actingAs($p->user)->getJson("/api/postulaciones/{$p->id}/resultado-seleccion");
    }

    private function avisos(?int $userId = null)
    {
        return Notificacion::where('tipo', 'resultado_seleccion')->when($userId, fn ($q) => $q->where('user_id', $userId));
    }

    /**
     * 3 candidatos habilitados: A y B finalistas (A seleccionado, B no) y C sin llegar a finalista. $decidir = false deja sin decidir.
     */
    private function listoParaPublicar(bool $decidir = true): array
    {
        $ficha = $this->ficha();
        $convocatoria = $this->convocatoria($ficha, 2);
        \App\Models\SeleccionConfiguracion::create(['convocatoria_id' => $convocatoria->id, 'entrevista_activa' => true, 'prueba_tecnica_activa' => true, 'peso_entrevista' => 50, 'peso_prueba_tecnica' => 50]);
        $seleccionador = $this->seleccionador($ficha);
        [$a, $b, $c] = [$this->candidato($convocatoria, '9'), $this->candidato($convocatoria, '8'), $this->candidato($convocatoria, '5')];
        $version = $this->confirmarLista($seleccionador, $convocatoria, [$a, $b]);
        if ($decidir) {
            $this->decidir($seleccionador, $convocatoria, $a, 'seleccionado', $version)->assertCreated();
            $this->decidir($seleccionador, $convocatoria, $b, 'no_seleccionado', $version)->assertCreated();
        }

        return [$seleccionador, $convocatoria->refresh(), $a, $b, $c, $version];
    }

    public function test_publica_solo_quien_decide_en_su_ficha(): void
    {
        [$seleccionador, $convocatoria, $a] = $this->listoParaPublicar();
        $general = $this->usuario(Role::Aprendiz, 'evaluador', ['ficha_id' => $convocatoria->ficha_id]);
        $otraFicha = $this->seleccionador($this->ficha('2631620'));

        $this->publicar($general, $convocatoria)->assertForbidden();
        $this->publicar($a->user, $convocatoria)->assertForbidden();
        $this->actingAs($general)->getJson($this->resultados($convocatoria))->assertForbidden();
        $this->publicar($otraFicha, $convocatoria)->assertNotFound();

        $this->assertNull($convocatoria->fresh()->resultados_publicados_at);
        $this->assertSame(0, SeleccionResultadoPublico::count());
    }

    public function test_decidir_no_publica_y_el_aspirante_no_ve_nada_interno(): void
    {
        [, , $a, $b, $c] = $this->listoParaPublicar();

        foreach ([$a, $b, $c] as $p) {
            $r = $this->propio($p)->assertOk();
            $r->assertJsonPath('data.publicado', false)->assertJsonPath('data.aplica', true);
            $this->assertArrayNotHasKey('resultado', $r->json('data'));
            $this->assertStringNotContainsString('seleccionado', json_encode($r->json()));
        }
        $this->assertSame(0, $this->avisos()->count());
        // Las decisiones históricas o recién registradas siguen internas: nada se copió al resultado público.
        $this->assertSame(2, SeleccionDecision::count());
        $this->assertSame(0, SeleccionResultadoPublico::count());
    }

    public function test_no_publica_con_decisiones_incompletas_y_dice_cuales(): void
    {
        [$seleccionador, $convocatoria, $a, $b, , $version] = $this->listoParaPublicar(false);
        $this->decidir($seleccionador, $convocatoria, $a, 'seleccionado', $version)->assertCreated();

        $this->publicar($seleccionador, $convocatoria)->assertStatus(409)
            ->assertJsonPath('codigo', 'publicacion_bloqueada')
            ->assertJsonPath('bloqueos.0.codigo', 'decisiones_pendientes')
            ->assertJsonPath('bloqueos.0.cantidad', 1)
            ->assertJsonPath('bloqueos.0.afectados.0.id', $b->id);

        $this->assertSame(0, SeleccionResultadoPublico::count());
        $this->assertSame(0, $this->avisos()->count());
        $this->assertNull($convocatoria->fresh()->resultados_publicados_at);
    }

    public function test_no_publica_sin_lista_confirmada_ni_con_la_lista_por_revisar(): void
    {
        $ficha = $this->ficha('2000001');
        $convocatoria = $this->convocatoria($ficha, 1);
        $seleccionador = $this->seleccionador($ficha);
        $this->postulacion($convocatoria);

        $codigos = fn () => collect($this->actingAs($seleccionador)->getJson($this->resultados($convocatoria))->assertOk()->json('data.bloqueos'))->pluck('codigo')->all();
        $this->assertContains('lista_no_confirmada', $codigos());

        [$sel2, $conv2, $a] = $this->listoParaPublicar();
        \App\Models\Evaluacion::where('postulacion_id', $a->id)->update(['estado' => 'en_proceso', 'pasa_seleccion' => null]);
        $r = $this->actingAs($sel2)->getJson($this->resultados($conv2))->assertOk();
        $this->assertContains('lista_requiere_revision', collect($r->json('data.bloqueos'))->pluck('codigo')->all());
        $this->assertFalse($r->json('data.puede_publicar'));
    }

    public function test_no_publica_con_evaluacion_documental_pendiente_o_correccion_vigente(): void
    {
        [$seleccionador, $convocatoria, $a] = $this->listoParaPublicar();
        $sinEvaluar = $this->postulacion($convocatoria);

        $r = $this->publicar($seleccionador, $convocatoria)->assertStatus(409);
        $bloqueo = collect($r->json('bloqueos'))->firstWhere('codigo', 'evaluacion_pendiente');
        $this->assertSame(1, $bloqueo['cantidad']);
        $this->assertSame($sinEvaluar->id, $bloqueo['afectados'][0]['id']);
        // Distingue el motivo (aquí, evaluación sin finalizar) con el mismo código del Ranking.
        $this->assertSame('habilitacion_pendiente', $bloqueo['afectados'][0]['motivo']);

        $sinEvaluar->delete();
        CorreccionPostulacion::create([
            'postulacion_id' => $a->id, 'tipo' => 'ordinaria', 'numero' => 1, 'solicitada_por' => $seleccionador->id,
            'documentos_marcados' => [1], 'observaciones' => 'Falta firma', 'solicitada_at' => now(), 'fecha_limite' => now()->addDay(), 'abierta' => 1,
        ]);
        $r = $this->publicar($seleccionador, $convocatoria)->assertStatus(409);
        $this->assertSame('correccion_vigente', collect($r->json('bloqueos'))->firstWhere('codigo', 'correccion_vigente')['codigo']);
        $this->assertSame(0, SeleccionResultadoPublico::count());
    }

    public function test_publica_seleccionados_no_seleccionados_y_no_finalistas_sin_tocar_las_decisiones_internas(): void
    {
        [$seleccionador, $convocatoria, $a, $b, $c] = $this->listoParaPublicar();
        $this->actingAs($seleccionador)->getJson($this->resultados($convocatoria))->assertOk()
            ->assertJsonPath('data.resumen', ['participantes' => 3, 'seleccionados' => 1, 'finalistas_no_seleccionados' => 1, 'no_finalistas' => 1, 'cupos' => ['vacantes_totales' => 2, 'cupos_ocupados' => 1, 'cupos_disponibles' => 1], 'por_cupos' => 0])
            ->assertJsonPath('data.puede_publicar', true);

        $this->publicar($seleccionador, $convocatoria)->assertCreated()->assertJsonPath('data.publicados', 3);

        $this->propio($a)->assertJsonPath('data.resultado', 'seleccionado')->assertJsonPath('data.publicado', true);
        $this->propio($b)->assertJsonPath('data.resultado', 'no_seleccionado');
        $this->propio($c)->assertJsonPath('data.resultado', 'no_seleccionado');
        // La no finalista no recibió ninguna decisión interna y la interna no cambió.
        $this->assertSame(2, SeleccionDecision::count());
        $this->assertNull(SeleccionDecision::where('postulacion_id', $c->id)->first());
        $convocatoria->refresh();
        $this->assertNotNull($convocatoria->resultados_publicados_at);
        $this->assertSame($seleccionador->id, (int) $convocatoria->resultados_publicados_por);
        // Cada participante recibe un aviso con enlace a su propio resultado, sin decir el resultado.
        foreach ([$a, $b, $c] as $p) {
            $aviso = $this->avisos($p->user_id)->sole();
            $this->assertSame("/postulaciones/{$p->id}/documentos#resultado-seleccion", $aviso->url);
            $this->assertStringNotContainsString('seleccionado', mb_strtolower($aviso->mensaje));
        }
    }

    public function test_el_resultado_propio_no_expone_datos_internos_ni_de_otros_y_una_ajena_es_404(): void
    {
        [$seleccionador, $convocatoria, $a, $b] = $this->listoParaPublicar();
        $this->publicar($seleccionador, $convocatoria)->assertCreated();

        $r = $this->propio($a)->assertOk();
        $this->assertEqualsCanonicalizing(['aplica', 'publicado', 'resultado', 'publicado_at'], array_keys($r->json('data')));
        $this->assertStringNotContainsString(self::MOTIVO, json_encode($r->json()));

        $this->actingAs($a->user)->getJson("/api/postulaciones/{$b->id}/resultado-seleccion")->assertNotFound();
        $this->actingAs($seleccionador)->getJson("/api/postulaciones/{$a->id}/resultado-seleccion")->assertForbidden();
        // «Mis postulaciones» trae solo el propio resultado.
        $lista = $this->actingAs($a->user)->getJson('/api/postulaciones')->assertOk();
        $this->assertSame(['seleccionado'], collect($lista->json('data'))->pluck('resultado_seleccion.resultado')->all());
    }

    public function test_excluye_borradores_retiradas_descartadas_y_usuarios_inactivos(): void
    {
        [$seleccionador, $convocatoria] = $this->listoParaPublicar();
        $crear = function (string $estado, array $extra = [], array $usuario = []) use ($convocatoria) {
            $p = Postulacion::create([
                'convocatoria_id' => $convocatoria->id,
                'user_id' => $this->usuario(Role::Aspirante, null, $usuario + ['ficha_id' => $convocatoria->ficha_id])->id,
                'estado_id' => $this->parametroId('estado_postulacion', $estado),
                'fecha_postulacion' => now(),
            ]);

            $p->forceFill($extra)->save();

            return $p;
        };
        $excluidas = [
            $crear('borrador'),
            $crear('retirada'),
            $crear('retirada', ['descartada_at' => now()]),
            $crear('postulada', ['descartada_at' => now()]),
            $crear('postulada', [], ['active' => false]),
        ];

        $this->publicar($seleccionador, $convocatoria)->assertCreated()->assertJsonPath('data.publicados', 3);

        foreach ($excluidas as $p) {
            $this->assertNull(SeleccionResultadoPublico::where('postulacion_id', $p->id)->first());
            $this->assertSame(0, $this->avisos($p->user_id)->count());
        }
        $this->actingAs($excluidas[0]->user)->getJson("/api/postulaciones/{$excluidas[0]->id}/resultado-seleccion")
            ->assertOk()->assertJsonPath('data.aplica', false)->assertJsonPath('data.publicado', false);
    }

    public function test_publicar_dos_veces_o_en_concurrencia_no_duplica_resultados_ni_avisos(): void
    {
        [$seleccionador, $convocatoria] = $this->listoParaPublicar();

        $this->publicar($seleccionador, $convocatoria)->assertCreated();
        $momento = $convocatoria->fresh()->resultados_publicados_at;
        $this->publicar($seleccionador, $convocatoria)->assertOk()->assertJsonPath('data.ya_publicada', true);

        $this->assertSame(3, SeleccionResultadoPublico::count());
        $this->assertSame(3, $this->avisos()->count());
        $this->assertTrue($momento->equalTo($convocatoria->fresh()->resultados_publicados_at));
    }

    public function test_publica_con_la_convocatoria_cerrada_pero_no_en_borrador_y_ya_no_se_puede_rectificar(): void
    {
        [$seleccionador, $convocatoria, $a] = $this->listoParaPublicar();
        Convocatoria::whereKey($convocatoria->id)->update(['estado_id' => $this->parametroId('estado_convocatoria', 'cerrada')]);

        $vista = $this->actingAs($seleccionador)->getJson($this->resultados($convocatoria))->assertOk()
            ->assertJsonPath('data.estado_convocatoria', 'cerrada')
            ->assertJsonPath('data.puede_publicar', true);
        $this->assertStringContainsString('ya no se podrán rectificar', $vista->json('data.limitaciones.0'));
        $this->publicar($seleccionador, $convocatoria)->assertCreated();
        $this->decidir($seleccionador, $convocatoria, $a, 'no_seleccionado', null, 'Intento de rectificar con la convocatoria cerrada')->assertStatus(422);
        $this->propio($a)->assertJsonPath('data.resultado', 'seleccionado');

        Convocatoria::whereKey($convocatoria->id)->update(['estado_id' => $this->parametroId('estado_convocatoria', 'publicada')]);
        $this->actingAs($seleccionador)->getJson($this->resultados($convocatoria))->assertOk()
            ->assertJsonPath('data.bloqueos.0.codigo', 'estado_convocatoria');
    }

    public function test_rectificar_despues_de_publicar_cambia_el_resultado_y_avisa_una_sola_vez(): void
    {
        [$seleccionador, $convocatoria, $a, $b, $c, $version] = $this->listoParaPublicar();
        $this->publicar($seleccionador, $convocatoria)->assertCreated();
        $antes = $this->avisos()->count();

        // A pasa de seleccionado a no seleccionado: se actualiza su resultado y se le avisa una vez; B y C no cambian.
        $this->decidir($seleccionador, $convocatoria, $a, 'no_seleccionado', $version, 'El comité rectifica por documentos nuevos')->assertOk();
        $this->propio($a)->assertJsonPath('data.resultado', 'no_seleccionado');
        $this->assertSame($antes + 1, $this->avisos()->count());
        $aviso = $this->avisos($a->user_id)->latest('id')->first();
        $this->assertSame('Resultado de selección actualizado', $aviso->titulo);
        $this->assertStringNotContainsString('comité', $aviso->mensaje);
        $this->assertSame(1, $this->avisos($b->user_id)->count());
        $this->assertSame(1, $this->avisos($c->user_id)->count());

        // Mismo resultado con otro motivo, o el mismo envío repetido: nuevo evento interno pero ningún aviso nuevo.
        $this->decidir($seleccionador, $convocatoria, $a, 'no_seleccionado', $version, 'Otra explicación interna distinta')->assertOk();
        $this->decidir($seleccionador, $convocatoria, $a, 'no_seleccionado', $version, 'Otra explicación interna distinta')->assertOk();
        $this->assertSame($antes + 1, $this->avisos()->count());

        // Cupos e historial consistentes: el cupo se liberó y el historial interno conserva los cambios.
        $this->decisiones($seleccionador, $convocatoria)->assertJsonPath('meta.cupos.cupos_ocupados', 0);
        $this->assertSame(3, SeleccionDecisionEvento::where('decision_id', SeleccionDecision::where('postulacion_id', $a->id)->value('id'))->count());
        $this->assertSame('seleccionado', SeleccionDecisionEvento::first()->resultado_nuevo);
        $this->propio($b)->assertJsonPath('data.resultado', 'no_seleccionado');
    }

    public function test_rectificar_antes_de_publicar_no_avisa_ni_publica(): void
    {
        [$seleccionador, $convocatoria, $a, , , $version] = $this->listoParaPublicar();
        $this->decidir($seleccionador, $convocatoria, $a, 'no_seleccionado', $version, 'Rectificación todavía interna')->assertOk();

        $this->assertSame(0, $this->avisos()->count());
        $this->assertSame(0, SeleccionResultadoPublico::count());
        $this->propio($a)->assertJsonPath('data.publicado', false);
    }

    public function test_una_decision_historica_sigue_sin_publicar_hasta_que_se_publique_la_convocatoria(): void
    {
        [$seleccionador, $convocatoria, $a] = $this->listoParaPublicar();

        // Antes de publicar: nada visible aunque la decisión exista desde antes. La acción sigue disponible para el personal.
        $this->propio($a)->assertJsonPath('data.publicado', false);
        $this->actingAs($seleccionador)->getJson($this->resultados($convocatoria))->assertOk()->assertJsonPath('data.ya_publicada', false)->assertJsonPath('data.puede_publicar', true);
        $this->assertNull(Convocatoria::find($convocatoria->id)->resultados_publicados_at);
    }
}
