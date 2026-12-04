# Avisos por cambios del COS

Los webhooks existentes de HubSpot y Monday actualizan sus datos locales y calculan el COS del representado afectado. Un cambio de proceso, fase, paso o subfase crea un aviso de correo en cola. Recibir otra vez el mismo estatus, cambiar importes o editar su descripción no crea otro aviso. Las reglas de cálculo de `CosService` se conservan.

## Flujo y persistencia

1. Antes de modificar los datos locales, se captura el COS anterior como referencia.
2. El trabajador del proveedor actualiza los datos. Monday y la sincronización general de HubSpot encolan `RecalculateCosAfterWebhook`; la sincronización acotada de campos HubSpot calcula dentro de su trabajador existente.
3. `ClientCosSnapshotService` guarda el cálculo en `users.arraycos`, su vencimiento y `cosready`. Bajo el mismo bloqueo de fila, `CosStatusChangeTracker` compara los identificadores de las definiciones en `cos`, `cos_fases`, `cos_pasos` y `cos_subfases`.
4. `cos_status_states` conserva la última referencia observada por webhooks. Un recálculo de página o de migración actualiza `users.arraycos` sin consumir una transición pendiente del webhook.
5. Por cada proceso que cambie, `cos_status_notifications` registra el antes, el después y una revisión única. El envío se despacha después de confirmar la transacción.
6. `SendCosStatusNotification` comprueba que esa revisión siga vigente. Si otro cambio la reemplazó antes de enviar, omite el mensaje anterior.

El primer cálculo sin estatus previo establece una referencia y **no envía correos históricos**. Los cálculos manuales y el backfill también permanecen silenciosos. Se conserva la configuración de habilitación y de procesamiento de los webhooks existentes: esta función no activa importaciones, proveedores ni sincronizaciones que estén deshabilitadas.

Los trabajos de recálculo y envío usan la conexión `cos` y la cola `cos-refresh`, atendida por el scheduler existente. No vuelven a consultar las APIs de CRM ni llaman a la IA para cada aviso. Los correos salen mediante el proveedor seleccionado en **Correo de la app**, con la plantilla de marca compartida. No se crean campañas.

## Administración y plantillas

En AdminLTE, dentro de **Servicios y difusión → Email marketing**:

- **Correos por estatus del COS** (`/admin/cos-notifications/templates`): editor por bloques, imágenes, variables, vista de escritorio/móvil y borradores de OpenRouter. Generar no guarda ni envía. Requiere la configuración OpenRouter ya usada por la App. Las imágenes opcionales son archivos cargados por el equipo mediante la biblioteca existente, no una nueva integración de generación de imágenes.
- **Historial de avisos del COS** (`/admin/cos-notifications/history`): filtra por representado y estado; muestra origen, estatus anterior/nuevo y referencia del correo. Respeta la visibilidad de expedientes bloqueados.

Ambas pantallas requieren una cuenta interna con permiso `administrador`; una cuenta con rol `Cliente` no puede acceder aunque tenga ese permiso asignado por error. El HTML guardado se sanea y los valores del representado se escapan al renderizar.

Se elige la plantilla activa más específica: **subfase → paso → fase → proceso → predeterminada**. Si no hay ninguna, se usa el correo predeterminado de Sefar. Desactivar una plantilla permite usar la siguiente alternativa. Cambiar el alcance durante la edición mueve esa plantilla y exige que el destino esté libre.

Variables: `{{first_name}}`, `{{last_name}}`, `{{full_name}}`, `{{process_name}}`, `{{phase_name}}`, `{{status_name}}`, `{{previous_status}}`, `{{description}}` y `{{cos_url}}`. Solo `{{cos_url}}` está disponible como variable de enlace. El contexto automático de OpenRouter se obtiene de las definiciones del COS; no incluye información del representado.

## Entregas y recuperación

El historial distingue avisos en cola, enviando, aceptados por el proveedor, omitidos, reemplazados y entregas por revisar. Las direcciones suspendidas por rebotes/quejas, los representados bloqueados y las cuentas internas no reciben estos avisos. La aceptación del proveedor no garantiza recepción ni lectura; los eventos SES siguen disponibles en el historial de correo existente.

Si el transporte falla después de comenzar un envío, el resultado puede ser incierto. Se conserva el enlace a `AppMailLog` y **no se reenvía automáticamente**, para evitar duplicados. Una confirmación posterior del proveedor concilia el aviso sin mandar otro correo. Los casos sin confirmación permanecen para revisión.

`cos:dispatch-status-notifications --limit=50` recupera avisos pendientes y concilia envíos interrumpidos; el scheduler lo ejecuta cada minuto. No relanza entregas inciertas sin evidencia de aceptación. `COS_STATUS_NOTIFICATIONS_ENABLED=false` permite suspender los envíos conservando los cálculos; por defecto están habilitados y no hace falta añadir variables.

## Publicación

Tras desplegar el código, aplica **solo estas dos migraciones aditivas**:

```bash
php artisan migrate --force --path=database/migrations/2026_12_02_150000_create_cos_status_notification_tables.php
php artisan migrate --force --path=database/migrations/2026_12_02_150100_create_cos_status_email_templates_table.php
php artisan route:clear
php artisan config:clear
php artisan queue:restart
```

Crean tres tablas nuevas. No eliminan registros ni añaden columnas a `users`. Mantén activos el scheduler y los trabajadores existentes de CRM, Monday y COS. No hace falta `config:cache`.

## Validación local

Las pruebas nuevas usan SQLite en memoria y correo en memoria, con HTTP bloqueado o simulado. Cubren un webhook Monday seguido de cálculo real del COS, repeticiones, cambios de subfase, recálculos silenciosos intercalados, reversión A→B→A, transacciones revertidas, entregas inciertas/confirmaciones tardías, permisos y plantillas con imágenes. No envían correos reales.
