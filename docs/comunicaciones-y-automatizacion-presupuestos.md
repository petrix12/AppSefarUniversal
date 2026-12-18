# Comunicaciones y automatización de presupuestos

La ampliación del 18 de diciembre añade respuestas a correos generales con contexto, copias al vendedor, lectura independiente de atención, filtros, exportaciones y captación conectada a flujos. Consultar [la guía actualizada del CRM](crm-captacion-comunicaciones-2026-12-18.md).

## Bandeja del representado

El menú **Comunicaciones** (`/comunicaciones`) reúne los mensajes enviados y recibidos por correo y las conversaciones de Instagram, WhatsApp, Facebook y Telegram que ya sincroniza BrightBean. Las pestañas permiten cambiar de canal conservando el contacto. Un canal social se habilita al disponer de una conversación vinculada; esta implementación no crea conexiones con Meta, Telegram ni proveedores de WhatsApp.

Los vendedores solo consultan y escriben a sus representados y leads asignados. Administración puede revisar todos y vincular conversaciones sociales que no se hayan reconocido. El vínculo automático exige un correo único o un teléfono completo coincidente; una coincidencia ambigua queda pendiente de vinculación. La sincronización posterior no cambia una vinculación deliberada. No se añaden columnas a `users`.

Las bandejas separan todas las conversaciones, respuestas a presupuestos, mensajes sin atender, negativas, casos que necesitan revisión y enviados. Se conserva fecha, canal, presupuesto, texto, clasificación, remitente y resultado del proveedor. **Enviado** significa aceptación del proveedor; **Entregado** necesita el evento correspondiente. Una apertura de imágenes no acredita lectura. Los fallos de entrega no se confunden con una negativa del representado.

La lista de **Respuestas a presupuestos** previsualiza la última respuesta no eliminada del representado, con número de presupuesto, clasificación y estado de atención. Un aviso posterior del vendedor no reemplaza esa previsualización. El historial completo sigue mostrando ambos sentidos de la conversación. Se conserva el acceso por propietario y los rebotes sin respuesta no aparecen en esta carpeta.

## Contadores de presupuestos

Las cinco tarjetas filtran la tabla al pulsarlas: enviados, entregados, propuestas visitadas, pagados completos y correos no entregados. Los abonos se consultan por separado. **Pagados completos** exige estado `paid` y órdenes confirmadas que cubran el total, comparadas en centavos como el saldo del modelo; un abono confirmado no cuenta como presupuesto pagado. El foco anterior `with_payments` sigue disponible para consultas que incluyan cualquier pago confirmado.

Los estados no son excluyentes: una propuesta visitada también puede haber sido enviada y entregada. Los resultados conservan los filtros de búsqueda y período. Entregado acredita el evento del servidor receptor; visitado requiere actividad en la propuesta, y un resultado incierto del proveedor requiere revisión antes de declararlo no entregado.

## Varios números y cuentas del mismo canal

El selector **Número o cuenta** distingue cada combinación de workspace, conexión y canal con historial autorizado. Para un mismo representado se muestran sus conversaciones de todos los números de WhatsApp o cuentas sociales disponibles, en lugar de conservar solo una por canal. Un filtro de cuenta no permite abrir un hilo de otra cuenta sin retirarlo explícitamente.

Administración puede abrir **Números y redes sociales** (`/comunicaciones/numeros-y-redes`) y asignar alias como «WhatsApp Ventas» y «WhatsApp Atención». Los alias se guardan cifrados en configuración, no sustituyen las credenciales del canal. El selector del vendedor solo muestra cuentas que tengan conversaciones de sus contactos asignados; conocer el identificador de otra conexión no permite consultar su historial. Dos workspaces con el mismo connection ID se mantienen separados.

Este catálogo se basa en historial sincronizado: no certifica que una conexión esté activa ni crea números. Cloud API y las redes conservan el puente BrightBean existente; el canal QR utiliza el adaptador descrito a continuación. No se instala Respondly, no se crea una suscripción y no se activan campañas, plantillas de pago ni modelos nuevos. Cloud API puede tener cargos de Meta y no se declara una operación gratuita sin comprobar sus condiciones. Referencia: [canal WhatsApp de la versión fijada de BrightBean](https://github.com/brightbeanxyz/brightbean-chat/blob/7bf959b30cc7f345f84d2be59e68a0a05c327e4f/docs/channels/whatsapp.md).

### Vinculación por QR

**Números y redes sociales → Vincular teléfonos por QR** abre `/comunicaciones/whatsapp-qr`. Solo un administrador interno puede preparar una cuenta, iniciar su sesión, consultar el QR, pausarla o cerrarla; los roles mixtos con Cliente quedan excluidos. Preparar la cuenta no abre una sesión. El titular del teléfono completa el emparejamiento desde Dispositivos vinculados. El código no escanea ni vincula teléfonos automáticamente.

El adaptador propio en [deploy/whatsapp-qr](../deploy/whatsapp-qr/README.md) usa Baileys 7.2.0, con licencia MIT. Es una integración de WhatsApp Web no oficial y no sustituye Cloud API. El MVP importa texto y marcadores de contenido multimedia de conversaciones individuales nuevas. No descarga adjuntos ni importa el historial completo. Tampoco realiza llamadas ni envía campañas. El servicio Node requiere despliegue y validación con un teléfono antes de considerar el canal operativo.

La App mantiene el canal apagado por defecto. Su configuración usa `WHATSAPP_QR_ENABLED`, `WHATSAPP_QR_GATEWAY_URL` y `WHATSAPP_QR_SHARED_SECRET`. Este último debe coincidir con `SEFAR_QR_SHARED_SECRET` del servicio Node; no se coloca en formularios, JavaScript, el repositorio ni documentación de entrega. El servicio exige también `SEFAR_QR_STORAGE_KEY` y un directorio privado `SEFAR_QR_DATA_DIR`; su README especifica el formato y la operación. Las sesiones se cifran y persisten fuera de Git. El proceso escucha solo en loopback y las solicitudes App → servicio llevan firma HMAC y nonce con protección contra repetición. Para separar servidores se necesita un transporte TLS restringido y configurado por Sistemas; no se ha publicado ningún endpoint nuevo en producción.

Cada número tiene sesión, cursor e historial independientes. Los contactos nuevos permanecen sin asignación hasta que Administración los vincule; no se deduce identidad por nombre o teléfono. Los vendedores acceden únicamente a los hilos de sus contactos asignados. El destinatario de una respuesta se obtiene del mensaje entrante y la cuenta fijada en su conversación, no de un campo libre del navegador. Una cuenta pausada deja de importar y enviar desde la App incluso si el servicio no confirma la pausa remota.

Una cuenta QR conserva el número verificado de su primera vinculación, incluso tras cerrar sesión. Si se escanea otro teléfono para esa misma cuenta, el servicio pausa la sesión y la App bloquea los envíos para evitar mezclar historiales. Otro número requiere preparar una cuenta nueva. El cursor confirmado en la base de la App permite limpiar únicamente eventos pendientes del servicio; el contador sigue siendo monotónico y no se elimina el historial conservado en la App ni en WhatsApp.

El QR se consulta como respuesta privada sin caché y no se guarda en la tabla de cuentas. La pantalla se excluye del contexto de Treena. Los estados `sent` y `uncertain` describen aceptación o falta de confirmación, no lectura. Una confirmación tardía se concilia por el UUID estable del envío; no se reenvía automáticamente un resultado incierto. El servicio no se reconecta solo al arrancar: Administración reanuda explícitamente los números preparados.

`whatsapp-qr:sync` sin opciones muestra preparación local sin consultar el servicio. `whatsapp-qr:sync --write --limit=50` importa eventos de cuentas habilitadas, sin responder ni activar IA. El scheduler solo registra esta importación cuando `WHATSAPP_QR_ENABLED` está activo. No se ejecutó ninguno de estos recorridos contra teléfonos reales durante esta preparación.

## Remitente del vendedor

Cada vendedor abre **Comunicaciones → Mi correo y conexiones**, completa su servidor SMTP y envía una prueba a su propia dirección. El remitente real queda fijado al correo de su usuario; no puede elegir la identidad de otra persona. Los mensajes conservan el diseño de Sefar Universal, con logotipo, colores, párrafos, pie de contacto y versión de texto plano.

Los mensajes manuales requieren una cuenta probada. Los presupuestos y sus respuestas con IA utilizan la cuenta probada del vendedor asignado cuando está disponible; de lo contrario conservan el proveedor de correo del presupuesto. Los avisos internos usan Correo de la app por SES. Esto actualiza la regla anterior de que todos los presupuestos masivos salían siempre desde SES. No se suplanta el remitente del vendedor con las credenciales SES restringidas a `novedades@sefaruniversal.com`.

Se admiten SMTP con STARTTLS o SSL/TLS y puertos 587, 465 y 2525. Un cambio de identidad, credenciales o servidor invalida la prueba. La contraseña se guarda cifrada y nunca se muestra de vuelta ni se incluye en los registros de error. Una dirección o asignación que cambie durante un envío manual pendiente se comprueba de nuevo antes de enviarlo.

Para Google Workspace, la opción principal es **Conectar con Google** (ver configuración OAuth al final). SMTP con contraseña de aplicación sigue disponible como alternativa, si la política de la organización la permite.

## Respuestas sincronizadas desde el correo

El **Reply-To** de los mensajes apunta al buzón confirmado `app@sefaruniversal.eu`. Un administrador configura su recepción IMAP en la misma pantalla y utiliza **Guardar y probar conexión al buzón**. La prueba conecta en modo de solo lectura: no importa respuestas ni envía contestaciones. El servidor PHP necesita la extensión `imap`. El host y las credenciales corresponden al proveedor del buzón, no a SES.

Para `imap.gmail.com`, la conexión utiliza ImapEngine con SNI y validación del certificado y del nombre del servidor. Esto evita el fallo de algunas compilaciones de `ext-imap` que no envían SNI y reciben de Google un certificado de prueba. Si la dependencia todavía no está instalada, se conserva la conexión anterior y se mantiene el error, sin desactivar la verificación TLS. Tras desplegar `composer.json` y `composer.lock`, el administrador del servidor debe ejecutar `composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction`: el despliegue habitual no instala dependencias. Al quedar la conexión operativa, el scheduler puede importar respuestas recientes y activar las automatizaciones de presupuestos ya configuradas.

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

## Historial de una plataforma externa

La entrada normalizada `POST /api/v1/communications/external` permite preparar un adaptador de n8n, Make o del proveedor sin acoplar la App a su API. Requiere un Bearer token interno con capacidad `communications:ingest`, además de acceso del usuario al cliente o lead asignado. Añadir la capacidad al catálogo no concede permisos ni crea tokens.

Cada registro identifica el origen, evento, conversación y mensaje externos, el canal, la dirección, el contenido y la fecha. El contacto se indica mediante un ID local autorizado; no se vincula por similitud de nombre ni por correo. Un `quote_id` opcional debe pertenecer a ese mismo contacto. No se aceptan instrucciones de IA, cabeceras libres, estados de pago ni cambios de permisos.

El mismo evento se registra una sola vez y un reintento con contenido diferente devuelve conflicto. El contenido y los identificadores externos se conservan en los campos cifrados de los mensajes. La respuesta de la API devuelve identificadores y resultado, sin reenviar cuerpos de mensajes.

Este receptor registra historial: no envía mensajes, no llama a modelos ni activa automatizaciones de seguimiento sobre conversaciones importadas. La bandeja identifica el origen y deja esos hilos en consulta; la respuesta se realiza en la plataforma externa hasta implementar y validar su adaptador de salida. El proveedor mencionado en el audio se identificó posteriormente como Respondly. El usuario descartó contratarlo y pidió manejar varias cuentas en la App; esta entrada permanece genérica y no constituye una conexión con Respondly.

## Respuesta manual con IA

En una conversación de correo, pulsa **Responder** en la respuesta del representado y después **Redactar con IA**. Si entras filtrando por un presupuesto, el botón selecciona la respuesta más reciente visible de ese presupuesto cuando todavía no has elegido otra. Puedes indicar opcionalmente qué quieres comunicar. El borrador aparece para revisión: **Usar y editar borrador** lo copia al campo del mensaje y el correo solo se envía al pulsar **Enviar mensaje**.

La IA recibe mediante OpenRouter la versión del presupuesto que se envió, sus importes y condiciones, y hasta doce mensajes recientes de la conversación relacionados con ese presupuesto o sin presupuesto asociado. No recibe avisos internos ni mensajes pendientes de envío. Las respuestas correspondientes a otros presupuestos se excluyen. Si la versión fue sustituida, el editor lo advierte y no presenta el saldo actual como si correspondiera a la versión antigua. Si en la conversación consta una solicitud de no recibir correos, el editor muestra el aviso para que el equipo revise la preferencia antes de enviar.

La generación requiere permiso para acceder a la conversación y a su contacto. Si no se encuentra la versión enviada, el mensaje no tiene texto disponible o la IA falla, se informa del motivo y se conserva cualquier texto escrito. Pulsar el botón no envía ningún correo ni activa una contestación automática.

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
## Conexión de correo Google

El personal puede conectar su propia cuenta Google desde **Comunicaciones → Configuración → Conectar con Google**. La app usa Google Gmail API para enviar desde esa cuenta y guarda cifrado únicamente el refresh token, asociado a la cuenta de usuario. La cuenta se debe autorizar con el mismo correo que figura en el perfil. La contraseña de aplicación SMTP sigue disponible como alternativa.

Antes de habilitar la opción, el administrador técnico debe activar Gmail API en el proyecto de Google Cloud OAuth existente y registrar una URI de redirección adicional:

```text
https://<dominio-de-la-app>/comunicaciones/configuracion/google/callback
```

Configurar `GOOGLE_MAIL_REDIRECT_URI` con esa URI exacta (por defecto se deriva de `APP_URL`) y desplegar la migración `2026_12_11_100000_add_google_oauth_to_communication_mail_accounts`. El consentimiento solicita los scopes `openid`, `email` y `https://www.googleapis.com/auth/gmail.send`; no solicita lectura de la bandeja. Google puede exigir publicar/verificar el cliente OAuth antes de permitir conexiones fuera de su lista de prueba.

La recepción sigue usando el buzón compartido IMAP de Comunicaciones. La app no lee la bandeja personal Google de cada vendedor. Para respuestas entrantes, mantener configurado ese buzón central como hasta ahora.
