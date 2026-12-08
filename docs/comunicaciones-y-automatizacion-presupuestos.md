# Comunicaciones y automatización de presupuestos

## Bandeja del representado

El menú **Comunicaciones** (`/comunicaciones`) reúne los mensajes enviados y recibidos por correo y las conversaciones de Instagram, WhatsApp, Facebook y Telegram que ya sincroniza BrightBean. Las pestañas permiten cambiar de canal conservando el contacto. Un canal social se habilita al disponer de una conversación vinculada; esta implementación no crea conexiones con Meta, Telegram ni proveedores de WhatsApp.

Los vendedores solo consultan y escriben a sus representados y leads asignados. Administración puede revisar todos y vincular conversaciones sociales que no se hayan reconocido. El vínculo automático exige un correo único o un teléfono completo coincidente; una coincidencia ambigua queda pendiente de vinculación. La sincronización posterior no cambia una vinculación deliberada. No se añaden columnas a `users`.

Las bandejas separan todas las conversaciones, respuestas a presupuestos, mensajes sin atender, negativas, casos que necesitan revisión y enviados. Se conserva fecha, canal, presupuesto, texto, clasificación, remitente y resultado del proveedor. **Enviado** significa aceptación del proveedor; **Entregado** necesita el evento correspondiente. Una apertura de imágenes no acredita lectura. Los fallos de entrega no se confunden con una negativa del representado.

## Remitente del vendedor

Cada vendedor abre **Comunicaciones → Mi correo y conexiones**, completa su servidor SMTP y envía una prueba a su propia dirección. El remitente real queda fijado al correo de su usuario; no puede elegir la identidad de otra persona. Los mensajes conservan el diseño de Sefar Universal, con logotipo, colores, párrafos, pie de contacto y versión de texto plano.

Los mensajes manuales requieren una cuenta probada. Los presupuestos y sus respuestas con IA utilizan la cuenta probada del vendedor asignado cuando está disponible; de lo contrario conservan el proveedor de correo del presupuesto. Los avisos internos usan Correo de la app por SES. Esto actualiza la regla anterior de que todos los presupuestos masivos salían siempre desde SES. No se suplanta el remitente del vendedor con las credenciales SES restringidas a `novedades@sefaruniversal.com`.

Se admiten SMTP con STARTTLS o SSL/TLS y puertos 587, 465 y 2525. Un cambio de identidad, credenciales o servidor invalida la prueba. La contraseña se guarda cifrada y nunca se muestra de vuelta ni se incluye en los registros de error. Una dirección o asignación que cambie durante un envío manual pendiente se comprueba de nuevo antes de enviarlo.

Para cuentas Google Workspace puede ser necesaria una contraseña de aplicación, si la política de la organización la permite. Esta versión no añade OAuth de Gmail. Consultar la [ayuda de contraseñas de aplicación de Google](https://support.google.com/accounts/answer/185833?hl=es).

## Respuestas sincronizadas desde el correo

El **Reply-To** de los mensajes apunta al buzón confirmado `app@sefaruniversal.eu`. Un administrador configura su recepción IMAP en la misma pantalla y utiliza **Guardar y probar conexión al buzón**. La prueba conecta en modo de solo lectura: no importa respuestas ni envía contestaciones. El servidor PHP necesita la extensión `imap`. El host y las credenciales corresponden al proveedor del buzón, no a SES.

También se pueden definir estas variables como configuración inicial; los valores guardados desde la pantalla tienen prioridad:

```dotenv
COMMUNICATIONS_REPLY_TO=app@sefaruniversal.eu
COMMUNICATIONS_IMAP_HOST=imap.gmail.com
COMMUNICATIONS_IMAP_PORT=993
COMMUNICATIONS_IMAP_USERNAME=app@sefaruniversal.eu
COMMUNICATIONS_IMAP_PASSWORD=
COMMUNICATIONS_IMAP_FOLDER=INBOX
```

La sincronización identifica cada respuesta por su Message-ID y la relaciona con las referencias del correo enviado y el destinatario original. También reconoce el número del presupuesto en el asunto y mensajes de representados o leads conocidos. No importa remitentes desconocidos ni trata las respuestas a avisos internos como respuestas del representado. Los mensajes sin Message-ID reciben una identidad estable basada en el UID de IMAP.

Cada respuesta se guarda una sola vez. Al recibir una respuesta humana de un presupuesto se detienen sus recordatorios antes de consultar la IA. Las respuestas automáticas reconocibles no activan una contestación ni detienen el seguimiento. Se retira el texto citado del correo anterior para analizar la respuesta nueva. Los mensajes y sus metadatos se guardan cifrados.

La primera sincronización busca los últimos siete días; después continúa por UID, también si el proceso estuvo detenido más de siete días. Procesa hasta 50 mensajes del buzón por ejecución. No marca los correos como leídos ni descarga adjuntos. Un correo con adjuntos conserva el texto y señala que contiene archivos; una respuesta sin texto legible queda para revisión humana y detiene los recordatorios, sin inventar una respuesta con IA. Los archivos deben consultarse en el buzón original. El texto importado se limita a 20.000 caracteres y no se descargan partes de texto de más de 200 KB.

Los mensajes enviados directamente a otros buzones del vendedor necesitan ser reenviados o enrutados al buzón central para importarse. Las respuestas a mensajes de la app ya llevan el Reply-To central.

## Seguimiento y respuestas con IA

- Enviar un presupuesto inicial crea un aviso al vendedor asignado. El aviso informa de la aceptación del proveedor; no afirma que el representado lo haya leído.
- Abrir la propuesta o descargar su PDF puede activar un seguimiento inmediato si todavía no se ha enviado ningún recordatorio. Se genera un resumen breve del servicio y se incluye el enlace personal del presupuesto. El píxel de apertura, las peticiones HEAD, los robots reconocibles y las vistas del personal no disparan este envío.
- El seguimiento por actividad se envía una sola vez por presupuesto y cuenta dentro del máximo compartido de **tres recordatorios**, junto con los de cada 15 días. No se envía después de una respuesta, pago, rechazo, vencimiento, bloqueo o suspensión del seguimiento. Las ediciones no reinician el contador.
- Las respuestas positivas o que solicitan ayuda se clasifican y contestan con OpenRouter si la confianza alcanza el 85 %, el presupuesto sigue en su versión vigente y hay texto útil. El máximo es cinco respuestas automáticas por conversación en 24 horas. Un resultado ambiguo o un fallo de IA permanece en la bandeja para revisión humana.
- Una negativa o solicitud de baja detiene el seguimiento y genera un aviso interno a los seis destinatarios indicados abajo. No se envía una contestación comercial al representado.

Destinatarios de negativas: `atejeda@sefarvzla.com`, `admin.sefar@sefarvzla.com`, `admin.presidencia@sefarvzla.com`, `crisantoantonio@gmail.com`, `crisantoantonio@sefarvzla.com` y `presupuestossefar@sefarvzla.com`.

El aviso conserva la respuesta y pide revisar el contrato firmado en el COS y solicitarlo a Sistemas si no está disponible. El indicador de aceptación del contrato en la app y los documentos cuyo nombre coincide con contrato son pistas; no se presentan como prueba de firma. Las actuaciones posteriores corresponden al equipo. Una respuesta no modifica importes ni pagos confirmados.

Administración puede revisar y editar los dos prompts en **Mi correo y conexiones**: resumen del servicio y clasificación/respuesta. El proceso de modelos se configura como **Presupuestos: resúmenes y respuestas** en la pantalla de IA. Las reglas del sistema mantienen el lenguaje de representado, el contenido aprobado y los enlaces de la app, y derivan las decisiones jurídicas al equipo. Si falla el resumen de IA se usa un texto breve con el servicio y el enlace; si falla la clasificación no se improvisa una respuesta. Los mensajes sociales se sincronizan, pero esta automatización de respuestas de presupuestos corresponde al correo y al formulario del presupuesto.

## Publicación y operación

Después de actualizar el código:

```sh
php artisan migrate --force
php artisan config:clear
php artisan queue:restart
```

La migración nueva es `2026_12_04_140000_create_communications_and_quote_automations`. Crea cuentas, conversaciones, mensajes y tareas, y amplía `crm_quote_deliveries`. Incorpora la última respuesta que ya estaba registrada en cada perfil de presupuesto, sin enviar avisos ni responder a ese historial. No puede reconstruir respuestas antiguas que el modelo anterior haya sobrescrito.

El cron habitual de Laravel, `schedule:run` cada minuto, ejecuta `communications:process --sync-mailbox --limit=20`. Lee el buzón y completa tareas y comunicaciones pendientes. Los mensajes manuales y las tareas también se intentan después de responder a la petición web; el cron recupera los pendientes si ese proceso no llegó a ejecutarse. No hace falta una cola adicional. Los procesos de lotes y recordatorios existentes continúan funcionando.

Para ejecutar un ciclo manual **con importación, automatizaciones y envíos pendientes**:

```sh
php artisan communications:process --sync-mailbox --limit=20
```

Un envío de correo cuyo resultado sea incierto queda para revisión y no se repite automáticamente ni se cambia de proveedor. Debe contrastarse con Correo de la app y el proveedor. En BrightBean se conserva su outbox existente, con estados en cola, aceptado, entregado y leído según las confirmaciones reales.

Para copiar conversaciones que ya estaban sincronizadas en la réplica de BrightBean, sin enviar mensajes ni disparar IA:

```sh
php artisan communications:import-history
php artisan communications:import-history --write --limit=100
php artisan communications:import-history --write --after=ID --limit=100
```

La primera orden solo previsualiza. Las otras copian hasta el límite indicado y muestran el último ID para continuar; repetirlas no duplica mensajes. `ID` es el ID local mostrado por el comando, no el UUID de BrightBean. La sincronización normal incorpora las respuestas futuras directamente por la API de BrightBean existente, manteniendo su autenticación.

## Validación

Las pruebas de Comunicaciones cubren alcance por asignación, identidad real del vendedor, credenciales cifradas, deduplicación, respuestas automáticas, adjuntos, negativas, importación de historial sin envíos, confirmaciones de BrightBean, límite compartido de recordatorios, vistas de personal y formularios. Las pruebas utilizan SQLite en memoria y transportes falsos: no envían correos reales ni conectan el buzón. Las capturas de escritorio, móvil y modo oscuro se generan con datos ficticios en `outputs/communications-2026-12-04`.
