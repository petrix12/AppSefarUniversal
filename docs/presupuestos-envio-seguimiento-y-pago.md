# Presupuestos: plantillas, envío, seguimiento y pago

## Uso del módulo

En **CRM → Presupuestos** (`/admin/crm/quotes`) se prepara un presupuesto por servicio y destinatario. Se puede seleccionar un representado con cuenta o un lead con correo. Al escoger el servicio se carga su plantilla; los conceptos, precio, impuestos, moneda, vigencia y textos se pueden editar antes de guardar y enviar.

**Plantillas por servicio** (`/admin/crm/quotes/templates`) permite modificar los textos del documento, asunto, mensaje y precio sugerido. La plantilla inicial adapta las dos páginas del PowerPoint «Formato de presupuesto Estrategia Jurídico Administrativa España»: Fase I, beneficios, honorarios, autoridad profesional y exclusión de la Fase II. Su precio sugerido es 2.205 EUR, tomado del documento; no cambia el precio del catálogo. Se asocia a «Recurso de Alzada» si existe. Si el catálogo usa otro nombre, se puede asignar desde el editor. Los demás servicios reciben un borrador con su nombre, descripción pública y precio vigente que puede personalizarse y guardarse como plantilla propia.

Guardar la plantilla no altera propuestas existentes. Cada envío conserva la versión, textos, contacto, conceptos e importes que recibió el representado. Editar una propuesta enviada crea una revisión y requiere enviarla explícitamente; los enlaces antiguos muestran la propuesta original y no permiten pagar una revisión sustituida. Un pago iniciado fija las condiciones y bloquea la edición del presupuesto.

El detalle ofrece vista previa, PDF, envío, historial, aperturas detectadas, visitas al presupuesto, descargas y registro manual de respuestas. Un correo abierto puede ser una precarga o un filtro; ninguna señal se presenta como prueba de lectura o aceptación. SES puede aportar entrega, rebote y queja a través de los eventos ya configurados de Correo de la app.

## Importar listas y enviar múltiples presupuestos

En **Importar listas y enviar por Amazon SES** (`/admin/crm/quotes/batches`):

1. Elige un servicio, precio por presupuesto, moneda, impuestos y vigencia. Revisa o edita los textos y el correo del lote.
2. Sube CSV o Excel `.xlsx` (primera hoja), o pega un correo por línea. Se admiten columnas `email`/`correo` y, opcionalmente, `nombre` y `apellidos`; hay un CSV de ejemplo descargable. Límite: 2.000 filas, 5 MB de archivo y 25 MB de Excel descomprimido. No se calculan fórmulas del Excel.
3. Revisa la vista previa y destinatarios. Se señalan correos inválidos, duplicados dentro de la lista, direcciones suprimidas y cuentas internas o bloqueadas. Importar no envía correos ni crea cuentas.
4. **Enviar N presupuestos por Amazon SES** confirma el lote. El proceso planificado crea un presupuesto independiente para cada correo apto y envía sus documentos individualmente. Se puede cancelar lo pendiente y revisar el progreso y cualquier incidencia.

Los correos de representados existentes se vinculan a su cuenta. Los demás se guardan como leads al procesar el envío, sin añadir campos ni crear registros en `users`. El enlace de pago de un lead requiere acceder con una cuenta cuyo correo coincida y esté verificado. Aparecerá en «Mis presupuestos» una vez verificado ese correo. Las restricciones se comprueban nuevamente antes de cada envío.

El lote conserva los textos y el precio confirmados, aunque después cambie el catálogo o la plantilla. El doble clic al importar o confirmar y una ejecución repetida del proceso no duplican los presupuestos. Los presupuestos del lote, sus recordatorios y sus comprobantes enviados usan **Amazon SES de Correo de la app**, aunque el selector general esté en el proveedor habitual. No se redirige un fallo de SES a SMTP. Los presupuestos individuales siguen el proveedor seleccionado en Correo de la app.

## Seguimiento

Si se activa, el primer recordatorio vence 15 días después del envío inicial y los siguientes 15 días después del anterior. El límite es **tres recordatorios por presupuesto**, además del envío inicial, y no se reinicia al editarlo. Se detiene al pagar, aceptar, rechazar, vencer, registrar una respuesta o pedir que no se continúe. Una dirección bloqueada por rebote permanente o queja no recibe más envíos.

El representado puede responder desde la página del presupuesto. Si responde por correo o teléfono, el equipo debe registrar esa respuesta en el detalle del presupuesto; no se inspecciona automáticamente el buzón. Las respuestas se registran por presupuesto. Esto no suspende recuperación de contraseña ni otros comprobantes.

Un resultado incierto del proveedor o una interrupción del proceso se marca para revisión y no se reenvía automáticamente. Hay que contrastarlo con el historial de Correo de la app y el proveedor antes de repetirlo.

## Pago y comprobante

Cada presupuesto enviado incluye **Pagar ahora** en el correo, PDF y página privada. El representado accede a su cuenta y paga en un modal de la app con la cuenta principal de la pasarela Stripe existente; no se utiliza `history_es` ni una pantalla externa de Stripe Checkout. Las monedas admitidas son EUR, USD y GBP. El importe procede del presupuesto guardado y se comprueba de nuevo al confirmar el pago; no se toma del navegador ni del precio actual del catálogo.

El retorno, webhook y conciliación comprueban referencia, metadatos, usuario, importe, moneda y modo antes de registrar el pago. Los reintentos reutilizan el mismo intento con una clave de idempotencia; un intento antiguo sin referencia confirmada requiere revisión. Un pago confirmado genera una sola compra `source=crm_quote` y un comprobante de la app, marca el presupuesto como pagado y detiene sus recordatorios. No altera el pago de registro ni reinicia la agenda inicial. El comprobante conserva los datos del presupuesto pagado y está disponible en la app y por correo.

## Publicación y procesos

Aplicar las migraciones nuevas, limpiar cachés y reiniciar los workers tras actualizar el código:

```sh
php artisan migrate --force
php artisan optimize:clear
php artisan queue:restart
```

No se añaden columnas a `users`. Las tablas nuevas son plantillas, perfiles de presupuesto, entregas, órdenes de pago, lotes y destinatarios. Si se usa caché de configuración, reconstruirla después de definir las variables.

El scheduler habitual de Laravel (`schedule:run` cada minuto) ejecuta:

- `quotes:send-batches` cada minuto: hasta 20 destinatarios por ejecución, controlado por `crm_quotes.batch_per_run`; permite `--limit=N` para procesar una cantidad concreta.
- `followups:crm-quotes` a las 09:30 de Caracas: solo recordatorios vencidos. `--dry-run` revisa sin modificar ni enviar.
- `quotes:reconcile-payments` cada diez minutos: comprueba intentos ya creados durante los últimos siete días y recupera comprobantes pendientes. Nunca crea un cobro nuevo. Los comprobantes requieren el worker habitual si la cola no usa `sync`.

Los lotes usan las credenciales y remitente `APP_MAIL_SES_*` de Correo de la app, con el respaldo ya existente de `MARKETING_SES_*`. Preparar listas funciona sin credenciales; confirmar o enviar por SES requiere configuración válida. Se mantienen la firma SNS, lista de temas permitidos y supresiones existentes.

Para confirmar pagos inmediatamente sin depender del retorno del navegador, suscribir `payment_intent.succeeded` en la cuenta principal de la pasarela a `https://app.sefaruniversal.com/api/stripe/quotes/webhook` y definir su secreto en `STRIPE_QUOTE_WEBHOOK_SECRET`. La firma y el modo son obligatorios; no se aceptan eventos de cuentas conectadas. También funcionan el retorno autenticado y la conciliación del scheduler. No deben enviarse importes ni estados de pago desde formularios administrativos como confirmación de un cobro.

Los enlaces de documento usan tokens aleatorios de 256 bits con búsqueda por hash y copia cifrada para construir el correo. Las páginas privadas no se almacenan en caché ni envían el token en el referente; la auditoría de peticiones omite esas URL. El pago y comprobante exigen, además, autenticación y coincidencia del destinatario.
