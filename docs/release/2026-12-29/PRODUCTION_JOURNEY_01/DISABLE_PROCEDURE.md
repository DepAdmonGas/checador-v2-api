# Desactivación

Tras autorización del responsable operativo, primero deshabilitar y detener el timer productivo, luego cerrar los gates del environment file y de `journey-prod.json` y quitar `batch_write_authorized` de la política root. Confirmar con `VERIFY_READ_ONLY.sh` que el timer está disabled/inactive y el unit inactivo.

No borrar checkpoints durante una ejecución. Preservar el directorio con modo `0700` para recuperación e investigación. No tocar `checador-journey-preprod.service`, su timer ni sus archivos.

Las órdenes `systemctl disable --now` y cambios a configuración son exclusivamente para una intervención autorizada posterior; el paquete no las ejecuta.
