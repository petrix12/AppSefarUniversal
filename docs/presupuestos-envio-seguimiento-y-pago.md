# Presupuestos: plantillas, envío, seguimiento y pago

## Uso del módulo

En **CRM → Presupuestos** (`/admin/crm/quotes`) se prepara un presupuesto por servicio y destinatario. La creación tiene tres pasos: elegir una tarjeta de servicio, seleccionar el representado o lead y revisar los honorarios. El servicio carga su plantilla, precio y textos; ya no se escribe una descripción manual. Los nombres y textos largos quedan en **Personalizar propuesta**, una sección opcional. El resumen muestra honorarios, impuestos, total y vigencia. La interfaz usa los colores y la tipografía de `sefar.css`, sus variables de modo oscuro y una distribución adaptable a móvil.

**Plantillas por servicio** (`/admin/crm/quotes/templates`) permite modificar los textos del documento, asunto, mensaje y precio sugerido. La plantilla inicial adapta las dos páginas del PowerPoint «Formato de presupuesto Estrategia Jurídico Administrativa España»: Fase I, beneficios, honorarios, autoridad profesional y exclusión de la Fase II. Su precio sugerido es 2.205 EUR, tomado del documento; no cambia el precio del catálogo. Se asocia a «Recurso de Alzada» si existe. Si el catálogo usa otro nombre, se puede asignar desde el editor. Los demás servicios reciben un borrador con su nombre, descripción pública y precio vigente que puede personalizarse y guardarse como plantilla propia.

La actualización aprobada del 1 de diciembre incorpora los dos PowerPoint y los correos facilitados:

- **Estrategia Jurídico-Administrativa · España**: 2.205 EUR para la Fase I; el correo explica las dos fases y mantiene la Fase II como presupuesto independiente. El nombre comercial aparece en el selector y documento sin modificar los identificadores del catálogo ni sus integraciones.
- **Auditoría Integral de Expedientes · Portugal**: 599 EUR; fotografías y contenido del formato aprobado, asunto «Conoce tu expediente, tus derechos y tus posibilidades de avanzar.» y correo completo. Su vigencia sugerida es de siete días, calculada al preparar el envío. Una fecha límite introducida expresamente tiene prioridad; puede revisarse junto con las condiciones de la plantilla.

Los correos mantienen los párrafos, listas y personalización del nombre. La migración actualiza las plantillas reutilizables y su revisión; conserva las propuestas y entregas existentes. Los precios sugeridos de estas plantillas son editables y no cambian los precios del catálogo.

La plantilla **Carta de Naturaleza por Origen Sefardí · oferta 2026** se asocia a «Nacionalidad Española por origen Sefardí» y adapta las imágenes y condiciones del formato facilitado. Conserva el correo aprobado, con el nombre del destinatario, y los costes adicionales del formato. Sus honorarios profesionales sugeridos son 8.311 EUR; no modifica el precio del servicio en el catálogo. Si ya existe una plantilla asociada, esta se conserva sin asignación y se utiliza la nueva para los presupuestos posteriores. Los presupuestos ya creados mantienen sus propias condiciones.

Para esta oferta, el primer abono debe cubrir al menos el 30 % de los honorarios antes de impuestos: 2.493,30 EUR cuando son 8.311 EUR. También se puede pagar el total; una vez confirmado el primer abono, los pagos restantes siguen las reglas habituales y las condiciones pactadas se conservan. La vigencia se limita a siete días desde el envío, a la fecha anterior que haya establecido el equipo y, en todo caso, al 31 de diciembre de 2026. No se enviará la oferta si los honorarios son distintos de 8.311 EUR o después de esa fecha. El texto indica el precio anunciado de 11.311 EUR para 2027, pero la aplicación no crea ni activa automáticamente una nueva oferta a ese precio. Antes de emitir presupuestos nuevos en 2027, seleccione el diseño **Carta de Naturaleza sefardí · sin oferta** y actualice sus textos y honorarios.

El precedente de 2015 se puede consultar en el [Real Decreto 893/2015](https://www.boe.es/buscar/doc.php?id=BOE-A-2015-11613) y en la [intervención del ministro de Justicia](https://www.lamoncloa.gob.es/consejodeministros/Paginas/enlacetranscripciones/021015-enlaceconsejo3.aspx?mode=Light). La propuesta de una nueva ley figura en el [programa electoral del Partido Popular de 2026](https://www.pp.es/storage/2026/11/PROGRAMA-ELECTORAL-PP-2026-RECONSTRUCCION-NACIONAL.pdf).

Guardar la plantilla no altera propuestas existentes. Cada envío conserva la versión, textos, contacto, conceptos e importes que recibió el representado. Editar una propuesta enviada crea una revisión y requiere enviarla explícitamente; los enlaces antiguos muestran la propuesta original y no permiten pagar una revisión sustituida. Un pago iniciado fija las condiciones y bloquea la edición del presupuesto.

El detalle ofrece vista previa, PDF, envío, historial, aperturas detectadas, visitas al presupuesto, descargas y registro manual de respuestas. Un correo abierto puede ser una precarga o un filtro; ninguna señal se presenta como prueba de lectura o aceptación. SES puede aportar entrega, rebote y queja a través de los eventos ya configurados de Correo de la app.

## Importar listas y enviar múltiples presupuestos

En **Importar listas y enviar por Amazon SES** (`/admin/crm/quotes/batches`):

1. Elige un servicio, precio por presupuesto, moneda, impuestos y vigencia. Revisa o edita los textos y el correo del lote.
2. Arrastra un CSV o Excel `.xlsx` al área de archivos, selecciónalo con el explorador o abre la opción de pegar correos. Se admiten columnas `email`/`correo` y, opcionalmente, `nombre` y `apellidos`; hay un CSV de ejemplo descargable. Límite: 2.000 filas, 5 MB de archivo y 25 MB de Excel descomprimido. No se calculan fórmulas del Excel.
3. Revisa la vista previa y destinatarios. Se señalan correos inválidos, duplicados dentro de la lista, direcciones suprimidas y cuentas internas o bloqueadas. Importar no envía correos ni crea cuentas.
4. Marca las casillas de quienes deben recibirlo. **Seleccionar todos los aptos** abarca toda la lista, también otras páginas; la casilla del encabezado selecciona únicamente la página visible. **Quitar selección** desmarca toda la lista. Los cambios individuales se guardan automáticamente; **Guardar selección** también permite hacerlo sin JavaScript.
5. **Enviar N presupuestos por Amazon SES** confirma únicamente los destinatarios seleccionados. El proceso planificado crea una propuesta independiente para cada uno y envía sus documentos individualmente. Los no seleccionados quedan identificados y no cuentan como fallos. Se puede cancelar lo pendiente y revisar el progreso y cualquier incidencia.

Los correos de representados existentes se vinculan a su cuenta. Los demás se guardan como leads al procesar el envío, sin añadir campos ni crear registros en `users`. El enlace personal permite pagar sin cuenta. Si después la persona accede a una cuenta con ese mismo correo verificado, también verá la propuesta en «Mis presupuestos». Las restricciones se comprueban nuevamente antes de cada envío.

El lote conserva los textos y el precio confirmados, aunque después cambie el catálogo o la plantilla. El doble clic al importar o confirmar y una ejecución repetida del proceso no duplican los presupuestos. El proveedor de los lotes sigue siendo **Amazon SES de Correo de la app**, aunque el selector general esté en el proveedor habitual. Con Comunicaciones, los presupuestos y recordatorios utilizan preferentemente la cuenta SMTP verificada del vendedor asignado, cuando existe. Los comprobantes conservan su proveedor habitual. No se cambia de proveedor para repetir un envío fallido o incierto. Los presupuestos individuales sin cuenta de vendedor siguen el proveedor seleccionado en Correo de la app.

## Seguimiento

Si se activa, el primer recordatorio vence 15 días después del envío inicial y los siguientes 15 días después del anterior. El límite es **tres recordatorios por presupuesto**, además del envío inicial, y no se reinicia al editarlo. Se detiene al confirmar el primer abono o pago total, aceptar, rechazar, vencer, registrar una respuesta o pedir que no se continúe. Una dirección bloqueada por rebote permanente o queja no recibe más envíos. Los recordatorios comerciales no se convierten en cobros ni recordatorios automáticos de cuotas.

El representado puede responder desde la página del presupuesto. Con el buzón IMAP configurado en Comunicaciones, sus respuestas a `app@sefaruniversal.eu` se sincronizan automáticamente con el historial y detienen los recordatorios antes de consultar la IA. El equipo puede seguir registrando respuestas recibidas por teléfono. La clasificación, los avisos al vendedor, el seguimiento inmediato al abrir la propuesta o descargar el PDF, y las contestaciones con IA se describen en [Comunicaciones y automatización](comunicaciones-y-automatizacion-presupuestos.md). El seguimiento por actividad también cuenta dentro del máximo de tres recordatorios. Esto no suspende recuperación de contraseña ni otros comprobantes.

Un resultado incierto del proveedor o una interrupción del proceso se marca para revisión y no se reenvía automáticamente. Hay que contrastarlo con el historial de Correo de la app y el proveedor antes de repetirlo.

## Permisos, configuración e identidades de Amazon SES

Los presupuestos usan SES v2 `SendEmail` con contenido MIME `Raw` para conservar las imágenes y el PDF adjunto. La política IAM debe permitir **`ses:SendEmail` y `ses:SendRawEmail`**, manteniendo las restricciones de remitente, región y conjunto de configuración. La [política de Sefar](aws/sefar-marketing-send-email-policy.json) conserva las condiciones del usuario y agrega únicamente la acción necesaria. Véase la [correspondencia oficial entre operaciones y permisos de SES](https://docs.aws.amazon.com/service-authorization/latest/reference/list_sesv2.html).

La configuración efectiva facilitada desde producción coincide con la política: remitente `novedades@sefaruniversal.com`, región `us-east-1` y conjunto `sefar-marketing`. El dominio `sefaruniversal.com` y la dirección `app@sefaruniversal.eu` se observaron verificados en la consola de esa región. El remitente queda cubierto por la identidad de su dominio; `app@sefaruniversal.eu` se usa para las respuestas. No se verificó la asociación efectiva del tema SNS con el conjunto: que el ARN coincida en cuenta y región no demuestra que estén conectados.

Las variables `APP_MAIL_SES_*` tienen prioridad; a falta de ellas se heredan `MARKETING_SES_*`, también el nombre visible y la dirección de respuesta. Si solo se declara una de las dos credenciales específicas, la configuración queda incompleta: no se mezclan claves de dos identidades IAM distintas. Las variables de la cola de campañas `MARKETING_QUEUE_*` no controlan los lotes de presupuestos; estos los procesa `quotes:send-batches` mediante el scheduler.

Un rechazo explícito `AccessDenied` o `AccessDeniedException`, registrado por SES sin referencia ni señal de aceptación o entrega, se muestra como **Envío rechazado**, con su código en el historial. Un timeout u otro resultado ambiguo sigue como **Revisar envío**. La aceptación de SES no garantiza la entrega ni la ubicación en Principal: se conserva la referencia para contrastar los eventos posteriores.

## Recuperar un lote rechazado por permisos de SES

Después de publicar el código y comprobar un envío de prueba desde **Integraciones → Correo de la app**, se puede recuperar un lote confirmado, incluso si se canceló para detener los intentos restantes:

```sh
php artisan quotes:recover-rejected
php artisan quotes:recover-rejected --batch=ID
php artisan quotes:recover-rejected --batch=ID --write
```

El primer comando lista los últimos lotes confirmados; el segundo muestra los destinatarios recuperables. Ambos son de solo lectura. Sustituir `ID` por el número de lote mostrado. Solo `--write` vuelve a programarlos, y exige una prueba SES aceptada en las últimas 24 horas con la misma configuración. Los envíos se realizan después mediante el scheduler habitual.

Se recuperan únicamente destinatarios seleccionados que nunca se intentaron enviar y presupuestos cuyos intentos de la versión actual fueron rechazados expresamente por permisos. Se reutiliza el presupuesto existente y se conserva el historial del rechazo, incluidos los registros antiguos que aparecían como `uncertain`. No se repiten versiones ya enviadas ni se recuperan intentos sin resultado confirmado, propuestas archivadas, modificadas de revisión o servicio, con pagos iniciados, respuestas recibidas o seguimiento detenido por otro motivo. Se vuelven a comprobar las supresiones antes de enviar. Un lote con un envío en curso requiere esperar a que termine.

Tras una recuperación exitosa, el dashboard deja de contar el intento anterior como incidencia pendiente de ese mensaje. El error y su código siguen disponibles en el historial; una incidencia de otro recordatorio permanece pendiente.

La recuperación no necesita migraciones ni añade columnas a `users`. No reactiva lotes ni envía mensajes automáticamente al publicar los cambios.

## Pago y comprobante

Cada presupuesto enviado incluye **Pagar ahora** en el correo, PDF y página personal. El enlace permite pagar directamente en un modal de la app **sin iniciar sesión ni registrarse**, también para contactos importados que aún no tienen cuenta. Se utiliza la cuenta principal de la pasarela Stripe existente; no se utiliza `history_es` ni una pantalla externa de Stripe Checkout. Las monedas admitidas son EUR, USD y GBP. El importe y el destinatario proceden del presupuesto guardado y se comprueban de nuevo al confirmar el pago; no se toman del navegador ni del precio actual del catálogo.

El correo incluye el logotipo y la fotografía del formato del servicio como imágenes inline dentro del mensaje, con estilos inline derivados de `sefar.css`, fases destacadas, beneficios en lista y un bloque de pago. Conserva el texto aprobado y una alternativa de texto plano. **Vista previa del correo** permite revisar el resultado desde el detalle administrativo sin enviar mensajes ni registrar aperturas. En el texto editable se admite `**negrita**`, `*cursiva*`, títulos con `##` y listas con `- `; las fases, preguntas y la presentación profesional también reciben formato automáticamente.

El enlace aleatorio de 256 bits autoriza únicamente su presupuesto, pagos, confirmación y comprobantes. Las peticiones conservan CSRF, límites por enlace/IP y respuestas sin caché ni referentes. No se exponen operaciones por un ID de presupuesto público. Las versiones anteriores no pueden iniciar cobros de una nueva versión. El pago puede completarse aunque el navegador tenga abierta otra cuenta; el destinatario financiero sigue siendo el del presupuesto. El acceso habitual desde «Mis presupuestos» conserva su autenticación y comprobación de titularidad.

Si el presupuesto corresponde a una cuenta existente, el pago conserva ese usuario. Para contactos sin cuenta no se crean usuarios: la orden, compra y comprobante permiten un identificador de usuario nulo, y conservan la identidad en la propuesta enviada y su vínculo al presupuesto. El comprobante se envía al correo guardado en esa propuesta y puede descargarse desde el mismo enlace personal.

El representado elige **Pagar el total/saldo** o **Realizar un abono**. Cada abono debe ser al menos el **20 % del total original**, redondeado hacia arriba al céntimo; el último puede ser el saldo restante aunque resulte menor. Se admite un importe superior al mínimo hasta completar el saldo. Para evitar saldos que no puedan cobrarse, cada pago tiene un mínimo operativo de una unidad monetaria y un abono no puede dejar un saldo de entre 0,01 y 0,99. El servidor valida esos límites y calcula lo pagado únicamente a partir de pagos confirmados, usando céntimos enteros.

Ejemplo: un presupuesto de 2.205 EUR permite cinco pagos de 441 EUR, o un abono de 2.000 EUR y un último pago de 205 EUR. Mientras haya saldo, el estado es **Abonado parcialmente**; pasa a **Pagado** al completar el total. La cuenta y el detalle administrativo muestran cada abono, acumulado, saldo y sus comprobantes. Después del primer abono se conservan las condiciones para continuar pagando, aunque transcurra la vigencia inicial de la propuesta.

Los abonos son pagos voluntarios iniciados por el representado; no se programan cargos automáticos, mensualidades ni suscripciones. **Cambiar importe** cancela un intento que todavía no se ha pagado; si el pago está en proceso, debe comprobarse su resultado antes de crear otro. Esta acción no reembolsa pagos confirmados.

El retorno, webhook y conciliación comprueban referencia, metadatos, usuario, importe, moneda y modo antes de registrar cada pago. Solo puede existir un intento activo por presupuesto. Los reintentos y solicitudes de distintas pestañas se vinculan al mismo intento; un intento antiguo sin referencia confirmada requiere revisión. Cada pago confirmado genera una sola compra `source=crm_quote` y un comprobante propio. No altera el pago de registro ni reinicia la agenda inicial. El comprobante conserva el importe del abono, el acumulado y el saldo después de ese pago. El correo utiliza el saldo actual para no pedir un pago ya completado. Los documentos están disponibles en la app y por correo.

## Publicación y procesos

Aplicar las migraciones nuevas, limpiar cachés y reiniciar los workers tras actualizar el código:

```sh
php artisan optimize:clear
php artisan migrate --force
php artisan config:clear
php artisan queue:restart
```

No se añaden columnas a `users`. Las tablas nuevas son plantillas, perfiles de presupuesto, entregas, órdenes de pago, lotes y destinatarios. Mantener producción sin caché de configuración conforme a la incidencia documentada del 16 de noviembre; aplicar los cambios de variables con `config:clear`.

Para instalaciones que ya publicaron el módulo hay tres migraciones adicionales:

- `2026_12_01_140000_allow_installments_for_crm_quotes`: permite varios pagos, mantiene un solo intento activo, conserva los registros anteriores y añade la asociación de solicitudes a su intento. No permite una reversión que elimine el historial de varios abonos.
- `2026_12_01_150000_add_selection_to_crm_quote_batch_recipients`: conserva la selección de destinatarios.
- `2026_12_01_160000_update_approved_crm_quote_templates`: carga los formatos y correos aprobados de España y Portugal sin modificar presupuestos existentes.

El webhook de presupuestos ya configurado y su evento `payment_intent.succeeded` sirven también para los abonos; no hay que crear otro destino ni cambiar el secreto.

La migración `2026_12_01_180000_allow_guest_crm_quote_payments` permite identificadores de usuario nulos en órdenes de presupuesto, compras y facturas, conservando el tipo original de cada columna y los registros anteriores. No añade campos a `users` y rechaza la reversión mientras existan pagos o comprobantes sin cuenta.

El scheduler habitual de Laravel (`schedule:run` cada minuto) ejecuta:

- `quotes:send-batches` cada minuto: hasta 20 destinatarios por ejecución, controlado por `crm_quotes.batch_per_run`; permite `--limit=N` para procesar una cantidad concreta.
- `followups:crm-quotes` a las 09:30 de Caracas: solo recordatorios vencidos. `--dry-run` revisa sin modificar ni enviar.
- `quotes:reconcile-payments` cada diez minutos: comprueba intentos ya creados durante los últimos siete días y recupera comprobantes pendientes. Nunca crea un cobro nuevo. Los comprobantes requieren el worker habitual si la cola no usa `sync`.

Los lotes usan las credenciales y remitente `APP_MAIL_SES_*` de Correo de la app, con el respaldo ya existente de `MARKETING_SES_*`. Preparar listas funciona sin credenciales; confirmar o enviar por SES requiere configuración válida. Se mantienen la firma SNS, lista de temas permitidos y supresiones existentes.

Para confirmar pagos inmediatamente sin depender del retorno del navegador, suscribir `payment_intent.succeeded` en la cuenta principal de la pasarela a `https://app.sefaruniversal.com/api/stripe/quotes/webhook` y definir su secreto en `STRIPE_QUOTE_WEBHOOK_SECRET`. La firma y el modo son obligatorios; no se aceptan eventos de cuentas conectadas. También funcionan el retorno desde el enlace personal y la conciliación del scheduler. No deben enviarse importes ni estados de pago desde formularios administrativos como confirmación de un cobro.

Los enlaces de documento usan tokens aleatorios de 256 bits con búsqueda por hash y copia cifrada para construir el correo. Las páginas personales no se almacenan en caché ni envían el token en el referente; la auditoría de peticiones omite esas URL. Pago y comprobante se limitan al presupuesto autorizado por el enlace, sin pedir sesión.

## Dashboard de seguimiento

En **Seguimiento de presupuestos**, `/admin/crm/quotes/dashboard`, el administrador puede filtrar por fechas de creación, servicio, moneda y contacto. El panel muestra propuestas, actividad de la versión actual, respuestas, pagos confirmados, importes separados por moneda, saldos de propuestas vigentes y próximos recordatorios en horario de Caracas.

Las vistas de atención permiten localizar recordatorios vencidos, propuestas visitadas sin respuesta, abonos pendientes, incidencias de correo y pagos por comprobar. Una propuesta se cuenta una vez aunque tenga varios recordatorios; una apertura de imágenes no confirma lectura. Los cobros suman únicamente pagos confirmados y el filtro de fechas se refiere a la creación del presupuesto, con cobro acumulado de esas propuestas. El dashboard es de solo lectura: no envía mensajes ni inicia pagos.
