# Citaciones y calificaciones de Selección

Estado: implementado (27-nov-2026). Sin migraciones: `seleccion_citaciones.estado` y `seleccion_citacion_eventos.tipo` son texto.

## Orden del flujo

Configurar actividades → programar la cita de cada actividad → registrar su nota → ranking y decisiones.

## Reglas

| Regla | Dónde se aplica |
|---|---|
| Una nota **nueva** de entrevista o prueba técnica exige la cita vigente (`programada`, `vigente = true`) de **esa misma** actividad y postulación. Una cita de la otra actividad o cancelada no sirve. Si falta, responde 422 con el campo `citacion`. | `CitasDeCalificacion::exigirVigente`, dentro de la transacción de `CalificacionSeleccionController::update` |
| No se exige que la fecha de la cita haya pasado. | — |
| Al registrar esa nota, la cita pasa a `realizada` (`vigente = NULL`) y se añade el evento `realizada` con `calificacion_id`. Se hace en la misma transacción: si la nota falla, la cita sigue programada. | `CitasDeCalificacion::marcarRealizada` |
| Corregir o reenviar una nota existente no exige cita ni vuelve a cerrar nada (sin eventos ni avisos repetidos). Las notas anteriores a esta regla (sin cita) se pueden corregir. | `CalificacionSeleccionController::update` (rama de nota existente) |
| Una actividad con nota no admite citas nuevas. Una cita `realizada` no se reprograma ni se cancela. | `ProgramadorCitaciones` |
| Cerrar la cita no envía notificación nueva al aspirante. | — |

## API

- `GET …/candidatos/{p}/calificaciones`: cada actividad trae `cita_vigente` (o `null`) y `requiere_cita` (`true` si no hay nota ni cita vigente).
- `GET …/candidatos/{p}/citaciones`: cada actividad trae `calificada`. Las citas pueden tener `estado: realizada` y el historial puede incluir el evento `realizada`.
- `GET /api/citaciones` (aspirante): las realizadas aparecen después de las programadas. En «Mis postulaciones» se muestran en «Anteriores»; el enlace `?cita=ID` de un aviso antiguo enseña el estado actual.

## Casos históricos (solo informe; no se modificaron datos)

Se decidió no conciliar automáticamente. En la base aislada `spgth_integracion` (27-nov) había notas con citas que siguen «programadas»:

- postulación 7: notas de entrevista y prueba técnica; citas 3 (entrevista) y 4 (prueba técnica) programadas.
- postulación 9: notas de entrevista y prueba técnica; cita 6 (entrevista) programada.

Estas citas siguen mostrándose como próximas para el aspirante hasta que se decida qué hacer con ellas. Antes de publicar, conviene revisar en producción la misma consulta: notas cuya actividad tiene una cita `programada` y `vigente`.

## Publicación

No hay migraciones nuevas. Se publica backend y frontend juntos: con el backend nuevo y el frontend anterior, el formulario de nota seguiría visible sin cita y el servidor respondería con el mensaje de la regla.

## Documentos académicos (RF/CU)

Revisados el 29-nov-2026: `SPGTH - Casos de uso modulo seleccion.docx` llega hasta CU-SEL-017 y ni ese documento ni el SRS ni el catálogo RF/RNF mencionan citaciones. No se editó ningún Word ni se asignó un identificador. Para decidir con el equipo:

- **Casos de uso por añadir** (identificadores por asignar, sin chocar con CU-SEL-018 a 023 pendientes): programar, reprogramar y cancelar una cita; registrar la nota con cita previa (la cita queda «realizada»); consultar las citas propias como aspirante.
- **Reglas para el SRS:** primero citar y después calificar, por candidato y actividad; una nota nueva exige la cita vigente de esa actividad; corregir una nota no exige cita; una actividad calificada no admite citas nuevas; la hora se escribe y se muestra en Colombia y se guarda en UTC; cerrar la cita no genera aviso.
- **Pendiente de decisión (no implementado):** qué hacer con las notas históricas que conservan una cita «programada» (ver arriba).
