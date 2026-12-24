# Recuperación

- Si systemd no puede leer el unit, mantener el timer deshabilitado y revisar `systemd-analyze verify` y permisos sin editar PREPROD.
- Si el runner falla identidad/configuración, no reintentar con base/host/usuario alternativos. Mantener gates cerrados; comparar datos READ ONLY con la policy y corregir sólo después de aprobarlos.
- Si ocurre una interrupción del proceso, el lock SQL se libera al cerrar la conexión y el checkpoint conserva cursor/ciclo. El siguiente ciclo revisita el alcance; los writers J1/J2 usan revisiones/fingerprints y el lock por jornada. Confirmar la respuesta del batch y la idempotencia antes de reanudar.
- Si hay resultado parcial de una jornada, dejar que la reconciliación retome desde su estado durable; no editar RAW ni borrar J1/J2/checkpoint para forzar una repetición.
- Si se requiere restaurar archivos de systemd, sólo usar copias verificadas del mismo commit, con timer parado y gates cerrados. El instalador no reemplaza archivos existentes y este paquete no incluye respaldo operativo.

Una incidencia en producción no autoriza cambiar reglas M06/M11, fuentes, esquema ni scope para obtener un resultado distinto.
