# Propuesta arquitectónica — acceso temporal de doble origen V1.1

**DRAFT — pendiente de conciliación y aprobación API, Portal3, Lector y propietario.** Architecture Freeze V1.0 permanece intacto.

Se propone una entidad `BiometricSupportAlert` sin identidad ni datos biométricos; una alerta no es marcación ni autorización. Tras tres capturas válidas no reconocidas, Lector solicita en línea un desafío stateless firmado por API, de 30 segundos, vinculado a dispositivo, estación y alert UUID. Device Auth sigue siendo obligatorio. La unicidad persistida de la alerta impide duplicados; el desafío acredita frescura, no la ocurrencia de capturas.

El encargado verifica presencialmente y la API autoriza; Portal3 conserva lecturas persistidas dentro del alcance. La emisión directa sin alerta también utiliza el mismo escritor API. El limitador PIN por dispositivo es común a V1.0/V1.1 y adicional al contador V1.0 por autorización. La referencia canónica regresada por API permite conservar PunchEvent. Binding PENDING/LINKED, cola biométrica offline, entrega diferida autorizada, M11 y J1/J2 siguen vigentes.

La propuesta requiere una ampliación arquitectónica compartida antes de implementación; no modifica el Freeze ni autoriza DDL, permisos, gates o despliegue. El contrato candidato especifica transacciones, retención y rollback.

**Revisión puntual de identidad:** la alerta administrativa se identifica por `(device_id, alert_uuid)` en lectura y acciones; el dispositivo indicado por Portal3 no concede autorización. El API verifica estación, actor y relación persistida bajo lock. La identidad y rutas Device Auth del Lector permanecen sin cambios.
