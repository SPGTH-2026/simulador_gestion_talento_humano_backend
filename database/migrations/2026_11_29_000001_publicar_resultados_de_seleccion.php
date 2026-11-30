<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Publicación explícita de los resultados de Selección.
 *
 * - convocatorias.resultados_publicados_at / _por: cuándo y quién publicó. NULL = los resultados siguen siendo internos.
 * - seleccion_resultados_publicos: lo que ve cada participante, separado de las decisiones internas (seleccion_decisiones):
 *   un no finalista tiene «no_seleccionado» público sin tener ninguna decisión interna.
 *
 * No copia ni publica nada: las decisiones anteriores a esta función quedan sin publicar hasta que el personal autorizado
 * publique la convocatoria. No genera avisos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('convocatorias', function (Blueprint $table) {
            $table->timestamp('resultados_publicados_at')->nullable();
            $table->foreignId('resultados_publicados_por')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('seleccion_resultados_publicos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('convocatoria_id')->constrained('convocatorias')->cascadeOnDelete();
            $table->foreignId('postulacion_id')->unique()->constrained('postulaciones')->cascadeOnDelete();
            $table->string('resultado', 20);
            // Momento en que el resultado actual quedó visible (cambia si se rectifica a otro resultado).
            $table->timestamp('publicado_at');
            $table->foreignId('publicado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('convocatoria_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seleccion_resultados_publicos');

        Schema::table('convocatorias', function (Blueprint $table) {
            $table->dropConstrainedForeignId('resultados_publicados_por');
            $table->dropColumn('resultados_publicados_at');
        });
    }
};
