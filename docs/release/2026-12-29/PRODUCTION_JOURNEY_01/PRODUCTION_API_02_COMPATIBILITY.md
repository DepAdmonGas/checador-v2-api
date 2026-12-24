# Compatibilidad con PRODUCTION_API_02

El runner depende del esquema que instala PRODUCTION_API_02: BASE (59 tablas) y REMOTE (7 tablas), 66 obligatorias en total. No se agregan ni editan migraciones SQL en este paquete. La función M06, las migraciones M06 corregidas, políticas M11, RAW append-only, tablas de Level 2, auditoría y las siete tablas remotas siguen bajo el manifiesto/hash de PRODUCTION_API_02.

Antes de instalar el servicio, verificar `BASE.tsv`/`FINAL.tsv` y 66 tablas con los preflights del paquete SQL congelado. No promover una migración de PREPROD de manera directa. Una incompatibilidad de esquema mantiene gates cerrados y bloquea la activación.

Journey lee RAW y evidencia de dispositivos/Level 2; agrega tablas derivadas J1/J2 y resultados de evaluación. El modo source-aware también agrega la evaluación de completitud. El processor no escribe tokens, PIN, sesiones, generaciones/telemetría de dispositivos, políticas de fuente ni tablas propietarias de identidad/autorización Portal3.

**Deployment dependency:** el pin a `admongas_portal` está en runtime PHP. El servicio activable depende de desplegar el commit API que incluye ese pin. Esta intervención no despliega ni publica ese commit.
