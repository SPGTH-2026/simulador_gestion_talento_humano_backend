<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RondasCorreccionAyudas;
use Tests\TestCase;

/**
 * Cada pantalla de evaluación abierta consulta la colaboración cada pocos segundos: el costo no puede crecer con la cantidad de
 * personas conectadas (sin consultas por persona).
 */
class EvaluacionColaboracionConsultasTest extends TestCase
{
    use RefreshDatabase;
    use RondasCorreccionAyudas;

    private function consultas(User $usuario): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($usuario)->postJson("/api/evaluaciones/{$this->postulacion->id}/colaboracion")->assertOk();
        $total = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $total;
    }

    public function test_el_costo_no_crece_con_las_personas_que_tienen_la_pantalla_abierta(): void
    {
        // Calienta (memos, sesión) y mide con una sola persona presente.
        $this->actingAs($this->evaluador)->postJson("/api/evaluaciones/{$this->postulacion->id}/colaboracion")->assertOk();
        $this->actingAs($this->instructor)->postJson("/api/evaluaciones/{$this->postulacion->id}/colaboracion")->assertOk();
        $conPocos = $this->consultas($this->evaluador);

        // Ocho personas más abren la pantalla.
        for ($i = 0; $i < 8; $i++) {
            $otro = User::factory()->create([
                'role' => Role::Aprendiz, 'subrole' => 'evaluador', 'active' => true,
                'email_verified_at' => now(), 'ficha_id' => $this->ficha->id,
            ]);
            $this->actingAs($otro)->postJson("/api/evaluaciones/{$this->postulacion->id}/colaboracion")->assertOk();
        }
        $conMuchos = $this->consultas($this->evaluador);

        $this->assertSame($conPocos, $conMuchos, 'La consulta de colaboración hace una consulta por persona conectada.');
        $this->assertLessThanOrEqual(12, $conMuchos);
    }
}
