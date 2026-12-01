# Presupuestos: plantillas, envío, seguimiento y pago

## Uso del módulo

En **CRM → Presupuestos** (`/admin/crm/quotes`) se prepara un presupuesto por servicio y destinatario. La creación tiene tres pasos: elegir una tarjeta de servicio, seleccionar el representado o lead y revisar los honorarios. El servicio carga su plantilla, precio y textos; ya no se escribe una descripción manual. Los nombres y textos largos quedan en **Personalizar propuesta**, una sección opcional. El resumen muestra honorarios, impuestos, total y vigencia. La interfaz usa los colores y la tipografía de `sefar.css`, sus variables de modo oscuro y una distribución adaptable a móvil.

**Plantillas por servicio** (`/admin/crm/quotes/templates`) permite modificar los textos del documento, asunto, mensaje y precio sugerido. La plantilla inicial adapta las dos páginas del PowerPoint «Formato de presupuesto Estrategia Jurídico Administrativa España»: Fase I, beneficios, honorarios, autoridad profesional y exclusión de la Fase II. Su precio sugerido es 2.205 EUR, tomado del documento; no cambia el precio del catálogo. Se asocia a «Recurso de Alzada» si existe. Si el catálogo usa otro nombre, se puede asignar desde el editor. Los demás servicios reciben un borrador con su nombre, descripción pública y precio vigente que puede personalizarse y guardarse como plantilla propia.

La actualización aprobada del 1 de diciembre incorpora los dos PowerPoint y los correos facilitados:

- **Estrategia Jurídico-Administrativa · España**: 2.205 EUR para la Fase I; el correo explica las dos fases y mantiene la Fase II como presupuesto independiente. El nombre comercial aparece en el selector y documento sin modificar los identificadores del catálogo ni sus integraciones.
- **Auditoría Integral de Expedientes · Portugal**: 599 EUR; fotografías y contenido del formato aprobado, asunto «Conoce tu expediente, tus derechos y tus posibilidades de avanzar.» y correo completo. Su vigencia sugerida es de siete días, calculada al preparar el envío. Una fecha límite introducida expresamente tiene prioridad; puede revisarse junto con las condiciones de la plantilla.

Los correos mantienen los párrafos, listas y personalización del nombre. La migración actualiza las plantillas reutilizables y su revisión; conserva las propuestas y entregas existentes. Los precios sugeridos de estas plantillas son editables y no cambian los precios del catálogo.

Guardar la plantilla no altera propuestas existentes. Cada envío conserva la versión, textos, contacto, conceptos e importes que recibió el representado. Editar una propuesta enviada crea una revisión y requiere enviarla explícitamente; los enlaces antiguos muestran la propuesta original y no permiten pagar una revisión sustituida. Un pago iniciado fija las condiciones y bloquea la edición del presupuesto.

El detalle ofrece vista previa, PDF, envío, historial, aperturas detectadas, visitas al presupuesto, descargas y registro manual de respuestas. Un correo abierto puede ser una precarga o un filtro; ninguna señal se presenta como prueba de lectura o aceptación. SES puede aportar entrega, rebote y queja a través de los eventos ya configurados de Correo de la app.

## Importar listas y enviar múltiples presupuestos

En **Importar listas y enviar por Amazon SES** (`/admin/crm/quotes/batches`):

1. Elige un servicio, precio por presupuesto, moneda, impuestos y vigencia. Revisa o edita los textos y el correo del lote.
2. Arrastra un CSV o Excel `.xlsx` al área de archivos, selecciónalo con el explorador o abre la opción de pegar correos. Se admiten columnas `email`/`correo` y, opcionalmente, `nombre` y `apellidos`; hay un CSV de ejemplo descargable. Límite: 2.000 filas, 5 MB de archivo y 25 MB de Excel descomprimido. No se calculan fórmulas del Excel.
3. Revisa la vista previa y destinatarios. Se señalan correos inválidos, duplicados dentro de la lista, direcciones suprimidas y cuentas internas o bloqueadas. Importar no envía correos ni crea cuentas.
4. Marca las casillas de quienes deben recibirlo. **Seleccionar todos los aptos** abarca toda la lista, también otras páginas; la casilla del encabezado selecciona únicamente la página visible. **Quitar selección** desmarca toda la lista. Los cambios individuales se guardan automáticamente; **Guardar selección** también permite hacerlo sin JavaScript.
5. **Enviar N presupuestos por Amazon SES** confirma únicamente los destinatarios seleccionados. El proceso planificado crea una propuesta independiente para cada uno y envía sus documentos individualmente. Los no seleccionados quedan identificados y no cuentan como fallos. Se puede cancelar lo pendiente y revisar el progreso y cualquier incidencia.

Los correos de representados existentes se vinculan a su cuenta. Los demás se guardan como leads al procesar el envío, sin añadir campos ni crear registros en `users`. El enlace de pago de un lead requiere acceder con una cuenta cuyo correo coincida y esté verificado. Aparecerá en «Mis presupuestos» una vez verificado ese correo. Las restricciones se comprueban nuevamente antes de cada envío.

El lote conserva los textos y el precio confirmados, aunque después cambie el catálogo o la plantilla. El doble clic al importar o confirmar y una ejecución repetida del proceso no duplican los presupuestos. Los presupuestos del lote, sus recordatorios y sus comprobantes enviados usan **Amazon SES de Correo de la app**, aunque el selector general esté en el proveedor habitual. No se redirige un fallo de SES a SMTP. Los presupuestos individuales siguen el proveedor seleccionado en Correo de la app.

## Seguimiento

Si se activa, el primer recordatorio vence 15 días después del envío inicial y los siguientes 15 días después del anterior. El límite es **tres recordatorios por presupuesto**, además del envío inicial, y no se reinicia al editarlo. Se detiene al confirmar el primer abono o pago total, aceptar, rechazar, vencer, registrar una respuesta o pedir que no se continúe. Una dirección bloqueada por rebote permanente o queja no recibe más envíos. Los recordatorios comerciales no se convierten en cobros ni recordatorios automáticos de cuotas.

El representado puede responder desde la página del presupuesto. Si responde por correo o teléfono, el equipo debe registrar esa respuesta en el detalle del presupuesto; no se inspecciona automáticamente el buzón. Las respuestas se registran por presupuesto. Esto no suspende recuperación de contraseña ni otros comprobantes.

Un resultado incierto del proveedor o una interrupción del proceso se marca para revisión y no se reenvía automáticamente. Hay que contrastarlo con el historial de Correo de la app y el proveedor antes de repetirlo.

## Pago y comprobante

Cada presupuesto enviado incluye **Pagar ahora** en el correo, PDF y página privada. El representado accede a su cuenta y paga en un modal de la app con la cuenta principal de la pasarela Stripe existente; no se utiliza `history_es` ni una pantalla externa de Stripe Checkout. Las monedas admitidas son EUR, USD y GBP. El importe procede del presupuesto guardado y se comprueba de nuevo al confirmar el pago; no se toma del navegador ni del precio actual del catálogo.

El representado elige **Pagar el total/saldo** o **Realizar un abono**. Cada abono debe ser al menos el **20 % del total original**, redondeado hacia arriba al céntimo; el último puede ser el saldo restante aunque resulte menor. Se admite un importe superior al mínimo hasta completar el saldo. Para evitar saldos que no puedan cobrarse, cada pago tiene un mínimo operativo de una unidad monetaria y un abono no puede dejar un saldo de entre 0,01 y 0,99. El servidor valida esos límites y calcula lo pagado únicamente a partir de pagos confirmados, usando céntimos enteros.

Ejemplo: un presupuesto de 2.205 EUR permite cinco pagos de 441 EUR, o un abono de 2.000 EUR y un último pago de 205 EUR. Mientras haya saldo, el estado es **Abonado parcialmente**; pasa a **Pagado** al completar el total. La cuenta y el detalle administrativo muestran cada abono, acumulado, saldo y sus comprobantes. Después del primer abono se conservan las condiciones para continuar pagando, aunque transcurra la vigencia inicial de la propuesta.

Los abonos son pagos voluntarios iniciados por el representado; no se programan cargos automáticos, mensualidades ni suscripciones. **Cambiar importe** cancela un intento que todavía no se ha pagado; si el pago está en proceso, debe comprobarse su resultado antes de crear otro. Esta acción no reembolsa pagos confirmados.

El retorno, webhook y conciliación comprueban referencia, metadatos, usuario, importe, moneda y modo antes de registrar cada pago. Solo puede existir un intento activo por presupuesto. Los reintentos y solicitudes de distintas pestañas se vinculan al mismo intento; un intento antiguo sin referencia confirmada requiere revisión. Cada pago confirmado genera una sola compra `source=crm_quote` y un comprobante propio. No altera el pago de registro ni reinicia la agenda inicial. El comprobante conserva el importe del abono, el acumulado y el saldo después de ese pago. El correo utiliza el saldo actual para no pedir un pago ya completado. Los documentos están disponibles en la app y por correo.

## Publicación y procesos

Aplicar las migraciones nuevas, limpiar cachés y reiniciar los workers tras actualizar el código:

```sh
php artisan optimize:clear
php artisan migrate --force
php artisan config:cache
php artisan queue:restart
```

No se añaden columnas a `users`. Las tablas nuevas son plantillas, perfiles de presupuesto, entregas, órdenes de pago, lotes y destinatarios. Si se usa caché de configuración, reconstruirla después de definir las variables.

Para instalaciones que ya publicaron el módulo hay tres migraciones adicionales:

- `2026_12_01_140000_allow_installments_for_crm_quotes`: permite varios pagos, mantiene un solo intento activo, conserva los registros anteriores y añade la asociación de solicitudes a su intento. No permite una reversión que elimine el historial de varios abonos.
- `2026_12_01_150000_add_selection_to_crm_quote_batch_recipients`: conserva la selección de destinatarios.
- `2026_12_01_160000_update_approved_crm_quote_templates`: carga los formatos y correos aprobados de España y Portugal sin modificar presupuestos existentes.

El webhook de presupuestos ya configurado y su evento `payment_intent.succeeded` sirven también para los abonos; no hay que crear otro destino ni cambiar el secreto.

El scheduler habitual de Laravel (`schedule:run` cada minuto) ejecuta:

- `quotes:send-batches` cada minuto: hasta 20 destinatarios por ejecución, controlado por `crm_quotes.batch_per_run`; permite `--limit=N` para procesar una cantidad concreta.
- `followups:crm-quotes` a las 09:30 de Caracas: solo recordatorios vencidos. `--dry-run` revisa sin modificar ni enviar.
- `quotes:reconcile-payments` cada diez minutos: comprueba intentos ya creados durante los últimos siete días y recupera comprobantes pendientes. Nunca crea un cobro nuevo. Los comprobantes requieren el worker habitual si la cola no usa `sync`.

Los lotes usan las credenciales y remitente `APP_MAIL_SES_*` de Correo de la app, con el respaldo ya existente de `MARKETING_SES_*`. Preparar listas funciona sin credenciales; confirmar o enviar por SES requiere configuración válida. Se mantienen la firma SNS, lista de temas permitidos y supresiones existentes.

Para confirmar pagos inmediatamente sin depender del retorno del navegador, suscribir `payment_intent.succeeded` en la cuenta principal de la pasarela a `https://app.sefaruniversal.com/api/stripe/quotes/webhook` y definir su secreto en `STRIPE_QUOTE_WEBHOOK_SECRET`. La firma y el modo son obligatorios; no se aceptan eventos de cuentas conectadas. También funcionan el retorno autenticado y la conciliación del scheduler. No deben enviarse importes ni estados de pago desde formularios administrativos como confirmación de un cobro.

Los enlaces de documento usan tokens aleatorios de 256 bits con búsqueda por hash y copia cifrada para construir el correo. Las páginas privadas no se almacenan en caché ni envían el token en el referente; la auditoría de peticiones omite esas URL. El pago y comprobante exigen, además, autenticación y coincidencia del destinatario.
