<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SeleccionListadoAyudas;
use Tests\TestCase;

class SeleccionListadoBuscadorTest extends TestCase
{
    use RefreshDatabase;
    use SeleccionListadoAyudas;

    public function test_busca_por_nombre_sin_distinguir_mayusculas_y_antes_de_paginar(): void
    {
        $ficha = $this->ficha();
        $actor = $this->seleccionador($ficha);
        $buscada = $this->convocatoria($ficha, 'publicada');
        $buscada->update(['nombre' => 'Analista de Nómina Senior']);
        // Las 21 más nuevas empujan la buscada fuera de la primera página: el filtro debe aplicarse antes de paginar.
        foreach (range(1, 21) as $_) {
            $this->convocatoria($ficha, 'publicada');
        }

        $this->listado($actor)->assertOk()->assertJsonPath('meta.total', 22);

        $respuesta = $this->listado($actor, '?q=nómina')->assertOk();
        $respuesta->assertJsonPath('meta.total', 1);
        $this->assertSame([$buscada->id], collect($respuesta->json('data'))->pluck('id')->all());
        $this->listado($actor, '?q=NÓMINA SENIOR')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_se_combina_con_el_estado_y_respeta_el_alcance_por_ficha(): void
    {
        $propia = $this->ficha('2896411');
        $ajena = $this->ficha('2896412');
        $actor = $this->seleccionador($propia);
        $enProceso = $this->convocatoria($propia, 'en_proceso');
        $enProceso->update(['nombre' => 'Coordinador de Bienestar']);
        $this->convocatoria($propia, 'publicada')->update(['nombre' => 'Coordinador de Archivo']);
        $this->convocatoria($ajena, 'en_proceso')->update(['nombre' => 'Coordinador de Bienestar ajeno']);

        $this->listado($actor, '?q=coordinador')->assertOk()->assertJsonPath('meta.total', 2);
        $ids = collect($this->listado($actor, '?q=coordinador&estado=en_proceso')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$enProceso->id], $ids);
    }

    public function test_los_comodines_se_tratan_como_texto_y_un_termino_vacio_no_filtra(): void
    {
        $ficha = $this->ficha();
        $actor = $this->seleccionador($ficha);
        $this->convocatoria($ficha, 'publicada')->update(['nombre' => 'Cupo 100% remoto']);
        $this->convocatoria($ficha, 'publicada')->update(['nombre' => 'Cupo presencial']);

        $this->listado($actor, '?q='.urlencode('100%'))->assertOk()->assertJsonPath('meta.total', 1);
        $this->listado($actor, '?q='.urlencode('%'))->assertOk()->assertJsonPath('meta.total', 1);
        $this->listado($actor, '?q=%20%20')->assertOk()->assertJsonPath('meta.total', 2);
    }

    public function test_un_termino_demasiado_largo_responde_422(): void
    {
        $actor = $this->seleccionador($this->ficha());

        $this->listado($actor, '?q='.str_repeat('a', 101))->assertUnprocessable()->assertJsonValidationErrors('q');
    }
}
