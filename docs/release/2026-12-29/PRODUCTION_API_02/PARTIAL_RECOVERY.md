# Recuperación sin pérdida de datos

MariaDB confirma DDL implícitamente. Una transacción no revierte una etapa completa.

1. Al primer error detener el instalador y mantener desactivados escritores, cron de V2 y gates. Registrar hora, etapa, última línea «Completa», siguiente «Inicio», error y digest del manifiesto. No incluir credenciales ni contenido de registros.
2. Verificar la identidad del servidor de forma independiente. Obtener `POSTFLIGHT_READ_ONLY.sql` en modo batch y comparar con `BASE.tsv` o `FINAL.tsv`. Si no hay objetos y el preflight inicial queda limpio, resolver la causa externa antes de reiniciar una fase autorizada.
3. Si BASE coincide íntegramente, verificar la sonda M06 y la entrega Portal3. Sólo entonces es admisible el preflight REMOTE. Si FINAL coincide, tratar la instalación como ya realizada. No repetir DDL.
4. Si falta un objeto, hay una firma inesperada o sólo se aplicó parte de un archivo, bloquear la continuación. Inspeccionar SHOW CREATE, dependencias y definiciones de los objetos afectados. Una interrupción en la migración 42 puede dejar RAW ya alterado aunque falten algunas de sus cinco tablas. Una interrupción en 43 puede dejar parcial la política o los enlaces de completitud J1/J2. Una interrupción en 41 puede dejar sólo parte de las tres tablas PIN/sesión.
5. Preparar una reparación aditiva revisada específicamente para ese estado, probarla sobre una reproducción aislada y obtener autorización antes de aplicarla. No editar los TSV para aceptar diferencias. No usar scripts de rollback histórico, reemplazar tablas, eliminar filas, desactivar controles ni alterar el ERP. Ante riesgo para datos existentes, escalar al responsable del plan de recuperación.

El instalador falla ante cualquier objeto API preexistente en BASE o ante cualquier divergencia de BASE en REMOTE. El runner comprueba una tabla RAW incompatible con fila centinela, una alteración de columna y la repetición tras completar ambas etapas.
