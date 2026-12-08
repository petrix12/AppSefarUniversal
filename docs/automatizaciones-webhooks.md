# Automatizaciones y fuentes webhook

Esta ampliación reutiliza `AutomationEngine`. Código y pruebas locales no equivalen a despliegue o migración de procesos reales. No se han activado fuentes ni reglas en producción.

## Configuración desde la App

En **Trabajo interno → Tareas → Automatizaciones** se crean reglas por evento, fecha de campo o programación cron. Las reglas nuevas empiezan pausadas y sin acciones implícitas. El constructor guiado permite añadir tareas y avisos; **Usar estas acciones** prepara su configuración y **Guardar automatización** la persiste. Los campos personalizados y movimientos de workflow siguen disponibles en las acciones avanzadas. Editar una regla compleja no sobrescribe sus acciones al abrir el constructor.

En **Fuentes webhook** se registra un origen con nombre, representado, eventos y campos permitidos. Crear la fuente no la activa. El secreto se muestra una vez; permanece cifrado en la base de datos y en el flash de sesión. No se puede recuperar desde los listados. Al crearla, el administrador debe copiarlo al emisor autorizado. La operación no crea permisos, usuarios ni suscripciones en plataformas externas.

Desde cada fuente se puede abrir una regla con su evento precargado y ejecutar una simulación. La simulación usa las mismas condiciones y el mismo filtrado de datos que el motor; incluye borradores e indica si las reglas y acciones están activas. No crea ejecuciones ni envía avisos. En el formulario los valores de prueba son texto; para valores tipados se puede usar el endpoint administrativo JSON. Las coincidencias no significan que la fuente esté activa ni que una entrega real haya ocurrido.

Los administradores internos pueden gestionar fuentes. Las cuentas Cliente, incluidas las que también tienen permisos administrativos, están excluidas. El receptor público no usa la sesión ni Sanctum como sustituto de su firma; las otras rutas de API conservan su autenticación.

## Contrato del receptor

`POST /api/webhooks/automations/{sourceKey}` admite como máximo 16 KiB. El cuerpo es JSON normalizado:

```json
{"event":"contact.updated","data":{"stage":"qualified","score":8}}
```

El emisor envía:

- `X-Automation-Timestamp`: timestamp Unix, con tolerancia de cinco minutos.
- `X-Automation-Event-Id`: identificador estable y opaco de 1–100 caracteres alfanuméricos, punto, guion, guion bajo o dos puntos.
- `X-Automation-Signature`: hexadecimal HMAC-SHA256, opcionalmente precedido de `sha256=`.

La firma usa el secreto de la fuente y el texto exacto `timestamp + "\n" + event_id + "\n" + cuerpo_original`. Se verifica antes de interpretar el JSON. El mismo ID y cuerpo no crean efectos duplicados; reutilizar el ID con un cuerpo diferente da HTTP 409. Un reintento debe mantener cuerpo e ID y volver a firmar con una fecha válida. Se aplica también límite de solicitudes por IP.

El evento debe estar permitido en la fuente. Solo se conservan los campos operativos autorizados de `data`; son claves planas y valores escalares o nulos. Los demás se descartan. La identidad del representado no procede del cuerpo: **esta primera versión fija un representado por fuente**. No incluye resolución dinámica por `hs_id`, autorización de nuevas entidades ni receptores de formato nativo de proveedores.

El evento interno es `webhook.{sourceKey}.{event}` y los campos se consultan como `webhook.data.stage`. No se admite una URL de salida arbitraria. El contrato no es el formato de firma nativo de HubSpot ni de Monday: se necesita un adaptador compatible, por ejemplo un flujo existente que normalice y firme los datos. Los receptores CRM nativos de la App se conservan.

## Cola, duplicados y auditoría

El receptor registra la entrega y despacha después del commit a la conexión de base de datos `automations`, cola `automation-webhooks`. La conexión es asíncrona incluso cuando el driver predeterminado es `sync`. El scheduler inicia un worker acotado cada minuto cuando hay trabajo. El job dispone de tres intentos, timeout de 30 segundos y espera progresiva; el `retry_after` de la conexión es 120 segundos.

Un índice único por fuente/evento identifica reintentos. Se conserva una huella de la configuración y el representado autorizado al recibir el evento. El job bloquea la entrega y rechaza cambios de configuración, fuente desactivada o representado no válido. Las acciones del motor conservan su deduplicación por acción/evento. Antes de una acción ya programada se vuelve a comprobar la fuente, por lo que desactivarla también impide esas acciones pendientes.

El payload se cifra en las entregas y se limpia después de procesar, rechazar o agotar reintentos. El contexto de webhook se cifra dentro del JSON de `AutomationRun` y se descifra solo en memoria al ejecutar las acciones; no se asigna el texto claro al modelo. Los mensajes de fallo de esas acciones guardan la clase de error, sin copiar el cuerpo recibido. Las pantallas de fuentes están excluidas del contexto de Treena.

**Entregas recientes** muestra fecha, fuente, evento, estado y código de fallo, sin payload ni secreto. El historial de reglas conserva ejecuciones y resultados. Esto no es garantía de efecto externo exactamente una vez ante cualquier fallo; no se deben añadir cobros u otros efectos irreversibles sin una clave y control propios del efecto.

Los valores técnicos iniciales de retención son siete días para payloads de entregas abandonadas y treinta días para contextos de ejecuciones terminadas. Se conserva metadata de auditoría e idempotencia. Los contextos de ejecuciones en curso no se purgan automáticamente y requieren revisión operativa si quedan detenidos. El comando solo previsualiza por defecto:

```sh
php artisan automations:expire-webhook-payloads
```

El scheduler aplica `--write` diariamente a las 03:30 de Caracas. No se ha ejecutado contra una base de producción en esta preparación.

## Verificación antes de habilitar

Aplicar las migraciones y revisar que las tablas `jobs`, reglas, acciones y ejecuciones existan. Confirmar scheduler, conexión de cola y configuración de cifrado del entorno. Crear una fuente de prueba desactivada, preparar una regla pausada y simular con datos sintéticos. La activación operativa debe hacerse después de revisar representado, eventos, campos y acciones.

Las pruebas focalizadas usan SQLite en memoria y secretos ficticios; cubren firma, timestamp, duplicados, cuerpo alterado, ingreso HTTP anónimo firmado, permisos administrativos, cifrado, cambios de fuente, finalización de fallos, preview sin efectos, constructor y retención. No sustituyen una prueba de cola concurrente MySQL ni una integración real con proveedores.

## Alcance pendiente para migrar workflows completos

El motor general opera con representados o reglas globales. No ofrece todavía equivalencia completa para ramas if/else, reparto aleatorio, reinscripción, cancelación de cadenas por respuesta, encadenamiento entre workflows, edición arbitraria de campos nativos, integraciones externas o aprobaciones de Recursos Humanos. Una demora por acción no demuestra por sí sola la misma semántica de una cadena de esperas.

El inventario de origen debe conservar reglas inactivas y distinguir webhooks técnicos de reglas de negocio. Para cada migración hacen falta filtros y parámetros de acciones, mapeo de destinatarios y campos, condiciones de parada y datos de prueba. Crear primero la regla pausada, comparar resultados y resolver conflictos antes de desactivar la original. No se ha importado ni activado una regla externa automáticamente.
