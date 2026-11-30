<?php

namespace Database\Seeders;

use App\Models\Departamento;
use App\Models\Municipio;
use ColombiaKit\Divipola;
use Illuminate\Database\Seeder;

/**
 * Departamentos y municipios de Colombia desde el paquete colombia-kit/colombia-kit (códigos DIVIPOLA del DANE: 33
 * departamentos y 1.122 municipios, islas y áreas no municipalizadas). Idempotente: se puede correr en cada arranque
 * sin duplicar nada.
 */
class UbicacionSeeder extends Seeder
{
    /** El paquete nombra el tipo en texto legible; la tabla guarda un código corto. */
    private const TIPOS = [
        'Municipio' => 'municipio',
        'Isla' => 'isla',
        'Área no municipalizada' => 'area_no_municipalizada',
    ];

    public function run(): void
    {
        // El código es la clave: upsert actualiza el nombre si el DANE lo corrige y no duplica nunca.
        Departamento::upsert(
            array_map(fn (array $d) => ['codigo' => $d['codigo'], 'nombre' => $d['nombre']], Divipola::departamentos()),
            ['codigo'],
            ['nombre'],
        );

        $municipios = array_map(fn (array $m) => [
            'codigo' => $m['codigo'],
            'departamento_codigo' => $m['codigoDepartamento'],
            'nombre' => $m['nombre'],
            'tipo' => self::TIPOS[$m['tipo']] ?? 'municipio',
        ], Divipola::municipios());

        foreach (array_chunk($municipios, 300) as $lote) {
            Municipio::upsert($lote, ['codigo'], ['departamento_codigo', 'nombre', 'tipo']);
        }
    }
}
