# Campaña de invitación a Autogestión — registro y operación

La invitación institucional no crea un usuario ni un token. La activación personal continúa a cargo del flujo existente. La campaña congela HTML, texto, hash del GIF y destinatarios. Se guarda una invitación por dirección normalizada, con vínculos a los clientes históricos y canónicos. Las direcciones inválidas se cuentan, pero no se transforman en destinatarios. Se puede excluir cualquier dirección antes del envío.

## Desarrollo (sin correo real)

Desde `~/proyectos/gei-web`, aplicar el parche sobre los cambios de solicitud pública, plantilla y firma ya instalados. No ejecutar en Producción hasta comprobar el funcionamiento de Desarrollo.

```bash
git diff --check
docker exec gei-app php -l /var/www/html/app/Console/Commands/PortalCampanaAutogestion.php
docker exec gei-app php -l /var/www/html/app/Services/Portal/PortalCampanaHistorial.php
docker exec gei-app php -l /var/www/html/app/Http/Controllers/ClienteMaestroController.php
docker exec gei-app php -l /var/www/html/database/migrations/2026_12_22_145900_create_portal_campanas_tables.php
docker exec gei-app php artisan migrate --path=database/migrations/2026_12_22_145900_create_portal_campanas_tables.php
docker exec gei-app php artisan portal:campana preparar --simular
python3 -m unittest discover -s ops/produccion/tests -v
```

Para guardar un universo exclusivamente de prueba en Desarrollo (archivo vacío de exclusiones sólo para esta simulación operativa, NO es una revisión de exclusiones de Producción):

```bash
docker exec gei-app sh -c 'umask 077; : > /tmp/gei-campana-exclusiones-demo.txt'
docker exec gei-app php artisan portal:campana preparar --codigo=autogestion-demo-2026 --exclusiones=/tmp/gei-campana-exclusiones-demo.txt
docker exec gei-app php artisan portal:campana estado --codigo=autogestion-demo-2026
```

En la ficha operativa de un cliente (pestaña Datos → Autogestión, con el permiso administrativo global existente) se verá el historial. También se puede consultar individualmente:

```bash
docker exec gei-app php artisan portal:campana cliente --cliente=ID_DEL_CLIENTE
```

No se agrega acceso público a estos datos. El padrón de prueba no se copia a Producción.

## Producción: precondiciones

- Desplegar únicamente los cambios aprobados de la solicitud pública, plantilla, firma, GIF liviano, MP4 corregido, y el registro de campaña. No llevar archivos de vista previa (HTML con IP de Desarrollo), otros cambios o basura de trabajo.
- Ejecutar sólo la migración específica con `--force` en Producción después de revisar el despliegue. La migración crea cuatro tablas nuevas; no altera tablas de clientes, portal, liquidaciones ni cuentas corrientes. No ejecutar rollback destructivo después de iniciar el envío.
- Habilitar `PORTAL_SOLICITUD_PUBLICA_ENABLED=true` en la configuración efectiva del portal, limpiar/reconstruir caché según el procedimiento de GeI. Probar desde una conexión externa al LAN/VPN: solicitar acceso, login, reproduccción del video, y emisión/recepción real de un token de activación con un cliente de prueba autorizado. El servicio PortalAccesoService usa el mailer Laravel actual, NO necesariamente el relay. Si el SMTP directo falla, detenerse: solucionar ese transporte antes de invitar a clientes.
- Verificar que el dominio público configurado es correcto, que el Reply-To global del relay funciona y que el GIF corresponde al aprobado.
- Confirmar con el proveedor de correo que permite esta campaña de invitación institucional a clientes y conocer sus límites. DonWeb recomienda un servicio específico para campañas de listas de contactos. Si el correo incluido no permite este uso, NO lanzar el motor de envío del relay: el registro se puede conservar e integrar con otro transporte autorizado.
- Revisar exclusiones (bajas, direcciones que pidieron no recibir la invitación, rebotes conocidos, restricciones de contacto) antes de congelar el universo. No incluir emails ajenos a la base.
- No usar `--enviar` hasta confirmar todo lo anterior.

### Preparación de Producción (no envía)

Crear un archivo revisado de exclusiones en el host, con un email por línea, permisos 0600; si no existe ninguna exclusión confirmada, puede quedar vacío. Transferirlo al contenedor mediante `docker cp` a una ruta privada y accesible para Artisan, no a public/. No publicar ni versionar ese archivo.

```bash
docker exec gei-app php artisan portal:campana preparar --simular
docker exec gei-app php artisan portal:campana preparar --codigo=autogestion-2026 --exclusiones=/tmp/gei-campana-exclusiones.txt
docker exec gei-app php artisan portal:campana estado --codigo=autogestion-2026
```

El código de campaña es único: volver a prepararlo no sobrescribe sus destinatarios. No crear otro código con el mismo propósito para reanudar. Se pueden agregar exclusiones pendientes posteriormente utilizando un nuevo archivo revisado:

```bash
docker exec gei-app php artisan portal:campana excluir-pendientes --codigo=autogestion-2026 --exclusiones=/tmp/gei-campana-exclusiones.txt
```

### Operación autorizada por el proveedor y verificación del portal

Desde el host `gei-produccion` y el repositorio instalado:

```bash
python3 ops/produccion/gei-campana-autogestion.py --codigo autogestion-2026
python3 ops/produccion/gei-campana-autogestion.py --codigo autogestion-2026 --conciliar
```

Por defecto sólo muestra estado; `--conciliar` incorpora resultados del log a PostgreSQL y nunca envía. Si la campaña está autorizada y el portal probado, el operador debe declarar ambas comprobaciones y seleccionar un lote explícito:

```bash
python3 ops/produccion/gei-campana-autogestion.py --codigo autogestion-2026 \
    --enviar --confirmar-proveedor --confirmar-portal --cantidad 1 --max-hora 30
```

Este comando sí envia **un mensaje** de la campaña al siguiente destinatario pendiente registrado (no es un envío de prueba a una casilla externa al padrón). Después de verificar el resultado, únicamente bajo autorización del proveedor, se puede ejecutar con una cantidad explícita mayor. El operador puede interrumpirlo; no se crea una tarea automática. Hay una pausa mínima de 120 segundos entre nuevos mensajes de la campaña, tope persistente por hora y control de la cola. Se para frente a un rechazo, demora, error de tamaño, destinatario cambiado o envío incierto. No se llama a flush ni se eliminan mensajes existentes.

El script utiliza únicamente `docker exec gei-mail-relay sendmail` con un destinatario por correo. Conserva la configuración de SMTP, Reply-To institucional, y los envíos de liquidaciones. La aceptación local de sendmail significa «en cola», no entrega a Gmail. Un `250 OK` de Ferozo se registra «aceptado_smtp», tampoco prueba lectura o entrega final.

### Reanudación y resolución

- `estado`: recuentos por estado.
- `--conciliar --desde 7d`: importa logs disponibles, correlaciona por Message-ID y queue ID, destinatario y fecha. No duplica los eventos.
- Si Postfix difiere un mensaje, conserva su cola y reintenta bajo sus propias reglas. No reenviar desde Artisan ni desde sendmail.
- Si el proceso se interrumpe después de reservar y antes de conocer el resultado, queda bloqueado en reservado/revisión. Conciliar e investigar; **no volver a dejar pendientes los mensajes inciertos por rutina**. No se automatiza el reenvío de rechazados ni inciertos.
- Monitorizar incidencias de entrega, bajas y resultados posteriores (rechazos asíncronos, etc.). Este registro no dispone de acceso a confirmaciones de lectura ni a webhooks de rebotes del proveedor.
