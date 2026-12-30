# Pagos rápidos y pagos iniciales de presupuestos

## Reglas de presupuestos

La regla por servicio tiene prioridad sobre los tramos por importe:

- Auditoría: pago completo (100 %).
- Estrategia administrativa y Estrategia judicial: inicial mínima del 50 %.
- Nacionalidades: inicial mínima del 20 %.

Se conserva la condición especial de la oferta Carta de Naturaleza 2026: cuando corresponde, el primer abono debe cubrir también el 30 % de los honorarios. La política compartida aplica el requisito mayor y lo explica como condición de esa oferta, sin cambiar los pagos ya confirmados.

La misma política calcula el mínimo del correo HTML, el correo de texto y el checkout, y el servidor valida el importe. Se usa el nombre del catálogo, separado del texto comercial editable; los snapshots anteriores consultan su servicio por ID. Recurso de Alzada corresponde a Estrategia administrativa. Las familias no identificadas conservan la regla anterior: pago completo bajo 2.000 EUR, 50 % entre 2.000 y 5.999,99 EUR, 20 % desde 6.000 EUR.

Todos los importes operativos son EUR, sin conversión de divisas. El cálculo redondea hacia arriba al céntimo y el último pago nunca supera el saldo pendiente. No se modifican los cobros históricos. Un intento sin cobrar que quede por debajo del mínimo vigente debe cancelarse mediante «Cambiar importe» antes de preparar uno nuevo; la confirmación de un cobro ya realizado se conserva.

El flujo existente no tiene una opción automática de descuentos por pagar completo; no se añade ningún descuento.

## Banca Online 2026: pago público

Ruta principal: `/banca-online-2026`. `/pago-rapido` se conserva como alias temporal. No necesita usuario, correo verificado, contraseña ni acceso al COS. El formulario versión 2 distingue pagador y beneficiario: solicita nombre/correo del pagador, si paga para sí u otra persona, correo y documento del beneficiario, servicio, tipo de pago (completo/inicial/abono) e importe en EUR (de 1 a 100.000 EUR, hasta dos decimales). Se puede pagar para una persona o para un grupo de 2 a 10 beneficiarios. En un grupo se indican nombre, correo, documento e importe para cada persona; la suma debe coincidir exactamente con el total. Cada beneficiario tiene su propio comprobante por su importe, todos vinculados al mismo cobro Stripe. No se solicita un concepto adicional: se genera en el servidor a partir del servicio y el tipo de pago (conservando referencias de solicitudes antiguas), y se conserva para Stripe, COS, Monday y exportaciones. Los conceptos históricos y las solicitudes antiguas siguen siendo compatibles. La tarjeta se introduce en Stripe Payment Element dentro de esta misma página; su número completo y código de seguridad no llegan a la App. El correo del pagador se fija al crear la sesión; el titular indica su nombre en el formulario de facturación de Stripe.

`quick_payments` guarda la referencia, los datos indicados (cifrados), el importe, la moneda, el modo Stripe, la sesión, el identificador del pago y el estado. Un token aleatorio permite consultar solo ese intento y reanudar la misma sesión. Un regreso desde Stripe no demuestra un cobro: el servidor consulta Stripe o valida su webhook y compara referencia, importe, moneda y modo antes de marcarlo como pagado. Los reintentos reutilizan la misma sesión y clave de idempotencia.

### Errores de correo y asociación al COS

Las exclusiones de correo del registro no se aplican al pago: se admiten Gmail, Outlook, Sefar y otros dominios con sintaxis válida, sin exigir una cuenta ni un correo verificado en el COS. Se mantienen CAPTCHA, límites de solicitudes y honeypot. El formulario explica esta condición junto al correo del pagador.

El mensaje de Stripe `You cannot update the email` tenía una causa independiente: se enviaba el correo de nuevo al inicializar y confirmar una sesión que ya tenía `customer_email`. El correo ahora se establece una sola vez en el servidor. La corrección sirve tanto para sesiones nuevas como para reanudar un intento existente. Al publicar deben actualizarse el controlador, la vista y `public/js/quick-payment-elements.js`; la vista carga el archivo con una versión basada en su fecha de modificación para renovar la caché. Una página abierta antes del despliegue debe recargarse conservando su fragmento `#pago=…`, de modo que recupere el mismo intento.

Un correo distinto al registrado, o un pasaporte nuevo, permite realizar el pago. Tras verificar Stripe, si la identidad del beneficiario no coincide de forma única con el COS, el cobro conserva su estado `paid` y queda en `needs_review`. Administración puede asociarlo en **Banca Online 2026 · Pagos por conciliar**, revisando el documento y dejando una nota. Repetir la asociación o la confirmación no genera un segundo comprobante. Este proceso conserva el correo y documento indicados en el pago y no cambia el correo principal, el pasaporte ni la verificación de la cuenta del COS.

## Confirmación y avisos

Se utiliza la cuenta principal ya configurada en `services.stripe.secret`. No se crean proveedores ni cuentas Stripe nuevas.

Después del despliegue:

1. Ejecutar las migraciones, incluidas `2026_12_14_100000_create_quick_payments_table`, `2026_12_14_110000_add_invoice_details_to_quick_payments` y `2026_12_24_090000_add_beneficiary_details_to_quick_payments`. El formulario permanece deshabilitado hasta instalar los detalles del beneficiario.
2. Registrar en la misma cuenta Stripe el endpoint `https://app.sefaruniversal.com/api/stripe/quick-payments/webhook`, para `checkout.session.completed` y `checkout.session.async_payment_succeeded`.
3. Configurar el secreto de **ese endpoint** en `STRIPE_QUICK_PAYMENT_WEBHOOK_SECRET`. Los secretos son distintos para cada endpoint y para cada modo. No reutilizar un secreto de otra cuenta.
4. Mantener el scheduler Laravel y el correo de la App operativos. `payments:reconcile-quick` verifica lotes de sesiones pendientes cada cinco minutos y reintenta los avisos pendientes; rota las verificaciones para no bloquear pagos nuevos detrás de sesiones abandonadas.

Solo después de la confirmación se avisa a los destinatarios administrativos existentes definidos en `TeamleaderPhasePaymentRecipients::ADDRESSES`: Abel/Administración, Presidencia administrativa y Contabilidad. El aviso contiene nombre/correo y concepto indicados, importe/moneda, fecha, referencia y enlace al listado protegido. Un fallo del correo no revierte ni pierde el cobro; queda pendiente de reintento. Los pagos de prueba se identifican expresamente y no pueden vincularse con expedientes reales.

## Diagnóstico de creación del enlace

Checkout usa `allowed_payment_method_types: ['card']`, compatible con la API Endive que utiliza producción. `payment_method_types` fue retirado como parámetro de creación: [cambio de Stripe del 30 de septiembre de 2026](https://docs.stripe.com/changelog/endive/2026-09-30/remove-payment-method-types-checkout-sessions). No se cambia la clave de idempotencia al reintentar ni se recrean sesiones ya guardadas. Los rechazos de validación de Stripe no guardan un resultado idempotente, por lo que el intento que falló por este parámetro puede reintentarse tras desplegar la corrección.

Si Stripe rechaza crear la sesión, el formulario muestra una referencia de soporte. Buscar esa referencia en el registro Laravel bajo `Quick payment Stripe checkout failed`: contiene `stripe_request_id`, `stripe_code`, `stripe_param`, estado HTTP y modo, sin mensajes crudos, claves, datos personales ni enlaces privados. La solicitud también puede localizarse por `stripe_request_id` en los registros de Stripe Workbench. Los fallos de conexión, límites y errores 5xx permiten reintentar el mismo formulario y conservan la clave de idempotencia; los demás rechazos requieren revisar el motivo antes de insistir. Un rechazo al crear la sesión no confirma un pago.

## Conciliación

**Banca Online 2026 · Pagos por conciliar** (`/admin/quick-payments`) requiere `admin.payments` y acceso interno. Su botón nuevo comienza en Sin catalogar; el administrador puede moverlo a Finanzas con Organizar menú. La entrada existente de Banca Online 2026 también dirige a este listado. Administración busca un representado, comprueba referencias y deja una nota obligatoria al vincular. Se guardan representado, actor, fecha, nota y la referencia de la factura. El webhook y el retorno verificado intentan crear el comprobante automáticamente cuando el correo y documento del beneficiario identifican una única cuenta con rol Cliente exclusivamente y sin bloqueo. Se comparan sin distinguir mayúsculas y con espacios exteriores eliminados; no se usa coincidencia aproximada ni solo el correo del pagador. Identidades incompletas, duplicadas, bloqueadas o internas quedan en `needs_review`. Para esos casos Administración confirma el representado y concepto; para pagos antiguos sin concepto debe indicarlo. No se reasigna silenciosamente un registro ya vinculado.

Al conciliar se crea una factura de la app para ese representado y una línea pagada con el importe real en EUR y el concepto confirmado. Ambas quedan visibles en su COS. Un reintento reutiliza la misma factura, sin duplicar ingresos ni reasignar el pago.

El origen `quick_payment` identifica este registro y lo excluye del cálculo de sobrepagos. No se crea un servicio ficticio, no se descuenta de una fase o negocio inferido y no se sincroniza automáticamente con HubSpot/Monday/Teamleader. El importe conserva su moneda EUR, sin conversiones.

Referencia del proveedor: [confirmación de Checkout mediante webhooks](https://docs.stripe.com/payments/existing-customers?platform=web&ui=stripe-hosted).

## Archivo temporal del flujo anterior

El catálogo y configurador antiguos se conservan en `/banca-online-2026-anterior`, con su administración en `/admin/banca-online-2026-anterior`. Sus nombres internos de rutas `banca-online.*` y `admin.banca-online.*` se mantienen, de modo que sus enlaces generan la URL archivada. Todos los enlaces con una ruta posterior a `/banca-online-2026/` redirigen a `/banca-online-2026` (303), sin conservar parámetros ni procesar cobros del flujo anterior. El archivo conserva sus propias rutas de pago.

`/banca-online-2026` abre ahora el pago rápido en EUR. El acceso administrativo anterior `/admin/banca-online-2026` lleva a los pagos rápidos por conciliar, conservando su autorización financiera. El estado y los retornos Stripe mantienen `/pago-rapido/{token}` para no cambiar las solicitudes idempotentes existentes y permitir consultar un pago confirmado. No se eliminan datos ni se modifican pagos históricos.


## Dónde se guarda y cómo consultar (24 de diciembre de 2026)

- El listado Stripe consulta cargos externos `ch_` directamente; no crea por sí mismo comprobantes locales.
- `quick_payments.payment_concept` guarda el concepto original cifrado. `payment_details` guarda cifrados los datos de beneficiario, servicio, tipo y referencia. Pagador y beneficiario son independientes.
- `quick_payments.payment_intent_id` enlaza la operación Stripe `pi_`; `matched_client_id` y `factura_id` enlazan representado y comprobante. `reconciliation_status` distingue `completed`, `needs_review` y `failed`.
- `facturas` guarda el comprobante y `compras` su línea pagada con `source=quick_payment`, concepto, referencia y `paid_at`. Se muestra en las finanzas y comprobantes del COS. Se conserva el concepto original de comprobantes ya emitidos.
- El concepto, beneficiario (nombre/correo, sin documento), servicio, tipo y referencia se incluyen en `metadata` tanto de Checkout Session como de PaymentIntent para las automatizaciones Stripe existentes. El pasaporte no se envía a Stripe. No se deduce ni se crea un negocio/fase/cotización por un texto libre.

Administración dispone de CSV en **Finanzas > Conciliar pagos rápidos > Exportar datos de pagos**. Es una descarga privada y neutraliza fórmulas de hoja de cálculo.

Para n8n/Monday se añadió `GET /api/v1/payments/quick-payments`, con un Bearer token de usuario interno con ability `payments:read` y permiso `admin.payments`. No acepta cuentas Cliente, aunque también tengan roles internos. Parámetros: `updated_since` (fecha/hora ISO), `per_page` (1–100) y `page`. Devuelve referencia estable, `stripe_payment_intent`, pagador/beneficiario, servicio, concepto, tipo, referencia de cotización, importe en céntimos, moneda, fechas, cliente, comprobante y estado de aviso/conciliación. Omite documento, token del enlace privado, URL de Checkout y notas internas. Los actores sin autorización de revisión de expedientes reciben solamente pagos asociados a representados visibles; un administrador revisor puede consultar también los pendientes de asociación. Consumir todas las páginas y deduplicar por referencia; usar `updated_at` para recoger cambios posteriores. La conexión de un workflow n8n se configura en ese sistema; este cambio no crea credenciales ni activa proveedores.

### Recuperar pagos anteriores

`php artisan payments:reconcile-quick` consulta sesiones pendientes con la pasarela existente, reintenta registro COS y avisos de pagos confirmados. El scheduler ya lo ejecuta cada cinco minutos; verificar que se ejecute en el servidor. No crea nuevos cobros ni duplica comprobantes. Los pagos anteriores sin datos explícitos del beneficiario no se asignan al correo del pagador: quedan para revisión en el listado, con el concepto original recuperable en la vista, CSV y API autorizados. Al vincularlos manualmente se emite su comprobante una sola vez. Nunca reconstruir un beneficiario, servicio o concepto únicamente a partir del importe o del nombre de una landing. Si un cargo de Stripe no tiene registro `quick_payments` y sesión asociada, requiere investigación por referencia exacta antes de crear datos.

Los avisos existentes ahora incluyen beneficiario, servicio, tipo, referencia y resultado del registro COS. Un fallo de correo mantiene el cobro confirmado y se reintenta; `notification_sent_at` registra envío al transporte, no garantiza entrega final al buzón.


### Conciliación directa en Monday, igual que `/pay`

Cada comprobante `quick_payment` confirmado encola `compras.metadata.crm_payment_sync.providers.monday` usando el mismo consumidor `cos:sync-monday-sales` que los pagos de `/pay`. No depende de que n8n consulte la API. Se reutilizan `services.monday.sales_board_id`, `sales_group_id`, el token y `cos_sales_enabled` existentes; no se activan servicios ni se crean credenciales nuevas. El scheduler existente procesa la cola cada minuto. El registro conserva beneficiario, pagador si es tercero, importe EUR, servicio/concepto, referencia de cotización, PaymentIntent y comprobante original.

Monday valida la correspondencia única entre pago live, cliente, comprobante y recibo. Busca primero por la referencia exacta de pasarela, conserva la intención antes de crear y recupera un identificador existente cuando la respuesta fue incierta. No repite el POST a ciegas ni genera otro cobro o comprobante. Revalida bloqueo y roles del beneficiario inmediatamente antes de consultar o crear en Monday. Un fallo externo queda en reintento/revisión sin revertir el comprobante del COS.

El administrador ve el estado de Monday junto al aviso por correo en Banca Online; el estado también se muestra en los pagos del COS mediante el parcial existente. La API/CSV devuelven `monday_status` y `monday_item_id`; el filtro incremental considera cambios del recibo y `updated_at` devuelve la fecha efectiva más reciente entre pago y recibo. Las fechas ISO de consulta se normalizan a la zona de almacenamiento de la App.

Para recuperar un comprobante concreto con la herramienta existente: `php artisan cos:sync-monday-sales --invoice=ID` revisa sin escribir; `--write` permite procesarlo tras validar sus datos. No se ejecutaron operaciones de producción durante este cambio. El procesamiento periódico usa `cos:sync-monday-sales --pending --write --limit=10`; revisar el scheduler y el destino existentes al desplegar.


## Stripe integrado en la página y pagos por varias personas

El formulario principal usa Checkout Sessions `ui_mode=elements` y carga Stripe.js directamente de `https://js.stripe.com/endive/stripe.js`. Las peticiones Elements fijan la API `2026-09-30.endive` sin modificar la versión de otros pagos de la App. El endpoint existente conserva CSRF, protección pública y CAPTCHA del servidor; devuelve el secreto de la sesión únicamente a su intento privado con `Cache-Control: private, no-store`. No se guarda el `client_secret` en la base de datos, HTML ni almacenamiento del navegador. La llave publicable `STRIPE_KEY` debe corresponder al mismo modo live/test que `STRIPE_SECRET`. Adaptive Pricing se deshabilita para conservar el cobro exacto en EUR.

Instalar además las migraciones `2026_12_24_130000_add_checkout_ui_to_quick_payments` y `2026_12_24_140000_create_quick_payment_allocations`. La primera conserva las sesiones hospedadas antiguas como `hosted_page`. El formulario nuevo permanece deshabilitado si falta la configuración Elements; los cobros y enlaces antiguos siguen disponibles sin cambiar su UI.

El navegador prepara la sesión, muestra importe/descripción y monta los formularios de tarjeta y facturación de Stripe sin salir de Banca Online. El servidor fija `customer_email` al crear la sesión; el navegador no lo vuelve a enviar en `defaultValues`, `updateEmail` ni `confirm`, para evitar el conflicto de correo ya fijado. Stripe puede requerir una verificación adicional del banco. El resultado del SDK no registra un pago: la página consulta al servidor, que vuelve a verificar Stripe o espera el webhook firmado. `actions.confirm({redirect:'if_required'})` mantiene el pago con tarjeta dentro de la página salvo autenticaciones que el banco requiera. No se puede prometer que una verificación bancaria nunca abra una vista externa.

La capacidad aleatoria se conserva como fragmento `#pago=TOKEN`, sin secreto ni datos de tarjeta. Recargar la misma página recupera la sesión; los endpoints `sesion`, `estado` y `cancelar` validan el token, aplican límites y no registran esa capacidad en auditoría. «Cambiar datos» expira la sesión de Stripe antes de generar otra referencia; si Stripe detecta el pago confirmado, se muestra el estado sin iniciar otro cobro. No guardar tarjetas ni pedir PAN/CVC en campos propios. El filtro temprano de la entrada rechaza esos datos antes de que una validación o CAPTCHA pueda enviarlos a sesión.

### Reparto de un solo cobro

`quick_payment_allocations` conserva cada importe en céntimos y la identidad cifrada. El padre guarda el total y mantiene `matched_client_id`/`factura_id` nulos; cada asignación tiene su propio cliente y comprobante. Antes de emitir se comprueba el plan inmutable, identidades e importes únicos, suma exacta, moneda y pago live, además de todos los comprobantes hermanos. Las asignaciones con datos insuficientes quedan para revisión mientras las verificadas pueden registrarse. No se emite una factura por el total y luego otras por sus partes.

Cada factura conserva el PaymentIntent real como referencia de pasarela; el hash local y la asignación distinguen los comprobantes. Monday registra una fila por importe asignado con referencia `PaymentIntent | Asignación: ID`, manteniendo el PI original y el número del comprobante. El total de esas filas coincide con el cobro. La conciliación administrativa de grupos opera sobre una asignación; los botones de conciliar el padre como pago individual la rechazan. La API y CSV incluyen `beneficiaries` con importes, comprobantes y estados de Monday, sin documentos. El cursor `updated_since` considera cambios de asignaciones y recibos, además del padre.

Las notificaciones incluyen el reparto y los comprobantes de cada beneficiario; un correo enviado no garantiza entrega final al buzón. La creación/eliminación de webhooks de Stripe y los pagos históricos de otras pasarelas requieren revisión independiente de referencias y configuración; esta integración no elimina endpoints remotos ni reconstruye datos ausentes.

## Declaración de transferencias bancarias

El mismo formulario permite elegir **PAGO CON TARJETA DE DEBITO/CREDITO** o **Transferencia bancaria**. Apple Pay y Google Pay se ofrecen dentro del pago seguro cuando Stripe los admite, sin añadirlos al selector. Las transferencias se declaran solamente en EUR y no muestran cuentas de destino, IBAN ni instrucciones para transferir.

Se reutilizan los campos existentes para evitar pedir la misma información de nuevo:

| Campo del formulario anterior | Campo compartido actual |
| --- | --- |
| Pasaporte del depositante | Documento de quien realiza el pago (`payer_document`) |
| Nombre y apellidos del depositante | Nombre de quien realiza el pago (`payer_name`) |
| Correo | Correo de quien realiza el pago (`payer_email`) |
| Servicio por el que paga | Servicio (`service_label`) |
| Monto total y divisa | Importe existente en EUR (`amount`); la divisa se fija en el servidor |
| Personas por las que se paga | Beneficiario individual o grupo existente, con nombre, correo, documento e importe por persona |

Solo se añaden fecha de transferencia, nombre del banco, número de recibo o referencia bancaria, archivo del recibo y observaciones opcionales. Se reutiliza el tipo de pago existente. El formulario público no solicita fase del proceso ni número de cotización, tampoco en los grupos; la asociación con cotizaciones se resuelve mediante la conciliación interna existente. Se conservan los datos históricos y la compatibilidad con solicitudes antiguas que sí enviaban esos campos. La fecha no admite días futuros; los importes se conservan en céntimos y un grupo debe sumar exactamente el total, con importes positivos por persona.

El archivo es obligatorio: PDF, JPG/JPEG, PNG, GIF o DOC, de hasta 5 MB, con extensión y MIME compatibles. Se guarda cifrado en el disco local privado, fuera de `public`, con ruta y metadatos cifrados en `payment_details`. La descarga exige los permisos financieros existentes y acceso de revisor; se entrega como adjunto con `no-store`, `nosniff` y CSP sandbox. Ni el enlace público de estado ni el JSON exponen la ruta del archivo. El mismo token y los mismos datos/recibo reutilizan la declaración sin duplicar archivos; cambiar los datos o el contenido del recibo exige una solicitud nueva. Si falla el guardado en BD, se elimina el archivo nuevo.

La fila compartida de `quick_payments` se identifica con `payment_method=bank_transfer`, `status=declared` y `stripe_mode=none`. `paid_at`, sesión Stripe, PaymentIntent y factura quedan vacíos. Una declaración no acredita recepción del dinero: no cobra, no crea comprobantes ni ventas en COS/Monday y no entra en la API/CSV de ingresos confirmados. Los revisores la consultan en Banca Online filtrando **Transferencias declaradas**, con los datos declarados y el recibo protegido. Esta versión recoge declaraciones; no añade un botón para confirmar automáticamente su recepción.

Se envía un aviso con logo, datos del depositante y beneficiarios, referencia bancaria, fecha, importe y enlace privado al recibo a los destinatarios administrativos existentes y `contabilidad@sefarvzla.com`. Su asunto y contenido indican que está pendiente de verificar. El reconciliador existente reintenta estos avisos aun cuando Stripe no esté configurado; declarar una transferencia no depende de Stripe.

### Cambio de método, Apple Pay y Google Pay

Al pasar de una tarjeta ya preparada a transferencia, el navegador espera a que el servidor confirme la cancelación o expiración del intento. Si Stripe informa que ya se pagó, muestra esa confirmación; ante un fallo de red conserva el intento anterior para comprobarlo. Tras cerrar el intento destruye Payment Element, Billing Address Element y Express Checkout Element, retira sus handlers y vacía sus contenedores. Al volver a tarjeta crea componentes nuevos. El selector se bloquea durante preparación, declaración y consultas de estado; los callbacks de un montaje anterior no pueden afectar al siguiente. Se mantiene la corrección del correo: se establece solo al crear la sesión en el servidor.

Apple Pay y Google Pay se integran mediante Express Checkout Element dentro de la sesión Stripe existente, con `applePay=always` y `googlePay=always`, sin nuevos proveedores. Esta opción permite ofrecer la configuración de la cartera en navegadores compatibles; no fuerza métodos no admitidos. Se atienden tanto `ready.availablePaymentMethods` como `availablepaymentmethodschange.paymentMethods` para mostrar cualquiera de las dos carteras. Si Stripe no ofrece ninguna, se explica su indisponibilidad; los fallos de creación, montaje o `loaderror` muestran un aviso distinto y permiten seguir con tarjeta. El evento nativo se confirma mediante las acciones de Checkout y el estado final se verifica en el servidor, igual que cualquier tarjeta. Para que aparezcan en producción, la página debe usar HTTPS, el dominio de pago debe estar registrado en Stripe en el modo correspondiente y la cuenta/dispositivo/región deben admitirlos. No se cambió configuración remota de Stripe ni se realizaron cobros reales. Referencias: [Express Checkout Element](https://docs.stripe.com/elements/express-checkout-element), [integración con Checkout Sessions](https://docs.stripe.com/payments/checkout/express-checkout-element), [registro de dominios](https://docs.stripe.com/payments/payment-methods/pmd-registration) y [API de Checkout Elements](https://github.com/stripe/stripe-js/blob/master/types/stripe-js/checkout.d.ts).

### Despliegue de esta ampliación

Aplicar `2026_12_29_120000_add_payment_method_to_quick_payments` después de las migraciones existentes de detalles, interfaz y asignaciones. La migración conserva las filas anteriores como `stripe`; sin ella el formulario mantiene las tarjetas y no ofrece transferencias. Publicar también las vistas, el JavaScript y los nuevos servicios. El disco local de `storage/app/private/bank-transfer-receipts` necesita escritura y copias de seguridad privadas junto con la clave de cifrado existente. No se configura almacenamiento público ni se activan servicios de pago adicionales.

### Correo completo para Contabilidad

El aviso de cada pago confirmado se dirige también a `contabilidad@sefarvzla.com`, conservando los destinatarios administrativos existentes y la plantilla compartida con el logo de Sefar. Incluye:

- Pagador: nombre, documento de identidad, correo y forma de pago.
- Servicio y concepto, tipo de pago y referencia de cotización.
- Cada beneficiario: nombre, correo, pasaporte o documento, importe asignado y fase declarada, o `N/A` cuando no corresponde.
- Total y moneda, fecha en Caracas, referencia local, PaymentIntent e ID de cliente Stripe.
- Nombre y apellidos completos del titular, correo registrado en Stripe y últimos cuatro dígitos de la tarjeta.
- Dirección de facturación: ambas líneas, ciudad, estado o provincia, código postal y país.

El formulario solicita el documento del pagador y ya no pide fase ni cotización. Los documentos y las fases conservadas de solicitudes anteriores quedan cifrados en `payment_details` y no se añaden a los metadatos de Stripe ni a las respuestas públicas. Los formularios anteriores que no enviaban documento siguen siendo compatibles; los registros antiguos muestran expresamente los datos que no tienen registrados. No se deduce un beneficiario a partir del pagador ni se interpreta una fase histórica declarada como una asignación a un negocio del COS.

Las nuevas sesiones solicitan dirección completa y un cliente Stripe mediante `billing_address_collection=required` y `customer_creation=always`. Elements monta el Billing Address Element de Stripe para recoger titular y dirección; el Payment Element no repite esos campos. Referencias: [recogida de dirección en Checkout Elements](https://docs.stripe.com/payments/accept-a-payment?api-integration=checkout&payment-ui=elements#collect-a-billing-address) y [parámetros de Checkout](https://docs.stripe.com/api/checkout/sessions/create).

El Payment Element oculta solo `name`, `address` y `email`, que ya se recogen mediante Billing Address Element y el correo fijado en la sesión. `phone` conserva el valor predeterminado `auto`; la aplicación no exige teléfono ni activa `phone_number_collection`. Ocultar los cuatro campos equivale a la recogida totalmente manual y Stripe bloquea el montaje si no se configura y proporciona también el teléfono. La prueba de JavaScript reproduce esta validación para evitar que un cambio vuelva a ocultar todos los datos de facturación. Referencia: [campos del Payment Element de Checkout](https://docs.stripe.com/js/custom_checkout/create_payment_element).

Después de confirmar el cobro y antes del aviso, se consulta el PaymentIntent con `latest_charge` expandido. Se comprueban referencia, modo, moneda, importe y asociación del cargo; solo se guardan los campos contables permitidos. No se persisten PAN, CVC, huella de tarjeta, secreto del pago ni enlace privado del recibo. El nombre del titular se conserva completo tal como lo devuelve Stripe, sin dividir de forma ambigua nombres y apellidos. Referencias: [expansión de objetos](https://docs.stripe.com/expand) y [campos del cargo](https://docs.stripe.com/api/charges/object).

Un fallo de consulta o de envío deja el aviso pendiente para el reconciliador existente, sin revertir el pago ni emitir otro cobro. Un reintento de correo reutiliza los datos contables ya recuperados y el control de envío evita repetir un aviso completado. No se reenvían automáticamente los avisos ya enviados. Los esquemas antiguos sin `payment_details` mantienen la confirmación y el aviso de sus sesiones alojadas con la información disponible.
