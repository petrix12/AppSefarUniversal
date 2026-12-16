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

Ruta principal: `/banca-online-2026`. `/pago-rapido` se conserva como alias temporal. No necesita usuario, correo verificado, contraseña ni acceso al COS. La persona indica su nombre, correo, concepto del pago e importe en EUR (de 1 a 100.000 EUR, hasta dos decimales). Los datos de tarjeta se introducen únicamente en Stripe Checkout; no llegan a la App ni se guardan en la tabla provisional.

`quick_payments` guarda la referencia, los datos indicados (cifrados), el importe, la moneda, el modo Stripe, la sesión, el identificador del pago y el estado. Un token aleatorio permite consultar solo ese intento y reanudar la misma sesión. Un regreso desde Stripe no demuestra un cobro: el servidor consulta Stripe o valida su webhook y compara referencia, importe, moneda y modo antes de marcarlo como pagado. Los reintentos reutilizan la misma sesión y clave de idempotencia.

## Confirmación y avisos

Se utiliza la cuenta principal ya configurada en `services.stripe.secret`. No se crean proveedores ni cuentas Stripe nuevas.

Después del despliegue:

1. Ejecutar las migraciones, incluidas `2026_12_14_100000_create_quick_payments_table` y `2026_12_14_110000_add_invoice_details_to_quick_payments`.
2. Registrar en la misma cuenta Stripe el endpoint `https://app.sefaruniversal.com/api/stripe/quick-payments/webhook`, para `checkout.session.completed` y `checkout.session.async_payment_succeeded`.
3. Configurar el secreto de **ese endpoint** en `STRIPE_QUICK_PAYMENT_WEBHOOK_SECRET`. Los secretos son distintos para cada endpoint y para cada modo. No reutilizar un secreto de otra cuenta.
4. Mantener el scheduler Laravel y el correo de la App operativos. `payments:reconcile-quick` verifica lotes de sesiones pendientes cada cinco minutos y reintenta los avisos pendientes; rota las verificaciones para no bloquear pagos nuevos detrás de sesiones abandonadas.

Solo después de la confirmación se avisa a los destinatarios administrativos existentes definidos en `TeamleaderPhasePaymentRecipients::ADDRESSES`: Abel/Administración, Presidencia administrativa y Contabilidad. El aviso contiene nombre/correo y concepto indicados, importe/moneda, fecha, referencia y enlace al listado protegido. Un fallo del correo no revierte ni pierde el cobro; queda pendiente de reintento. Los pagos de prueba se identifican expresamente y no pueden vincularse con expedientes reales.

## Diagnóstico de creación del enlace

Checkout usa `allowed_payment_method_types: ['card']`, compatible con la API Endive que utiliza producción. `payment_method_types` fue retirado como parámetro de creación: [cambio de Stripe del 30 de septiembre de 2026](https://docs.stripe.com/changelog/endive/2026-09-30/remove-payment-method-types-checkout-sessions). No se cambia la clave de idempotencia al reintentar ni se recrean sesiones ya guardadas. Los rechazos de validación de Stripe no guardan un resultado idempotente, por lo que el intento que falló por este parámetro puede reintentarse tras desplegar la corrección.

Si Stripe rechaza crear la sesión, el formulario muestra una referencia de soporte. Buscar esa referencia en el registro Laravel bajo `Quick payment Stripe checkout failed`: contiene `stripe_request_id`, `stripe_code`, `stripe_param`, estado HTTP y modo, sin mensajes crudos, claves, datos personales ni enlaces privados. La solicitud también puede localizarse por `stripe_request_id` en los registros de Stripe Workbench. Los fallos de conexión, límites y errores 5xx permiten reintentar el mismo formulario y conservan la clave de idempotencia; los demás rechazos requieren revisar el motivo antes de insistir. Un rechazo al crear la sesión no confirma un pago.

## Conciliación

**Banca Online 2026 · Pagos por conciliar** (`/admin/quick-payments`) requiere `admin.payments` y acceso interno. Su botón nuevo comienza en Sin catalogar; el administrador puede moverlo a Finanzas con Organizar menú. La entrada existente de Banca Online 2026 también dirige a este listado. Administración busca un representado, comprueba referencias y deja una nota obligatoria al vincular. Se guardan representado, actor, fecha, nota y la referencia de la factura. Administración confirma el concepto antes de emitirla; para pagos antiguos sin concepto debe indicarlo. No se reasigna silenciosamente un registro ya vinculado.

Al conciliar se crea una factura de la app para ese representado y una línea pagada con el importe real en EUR y el concepto confirmado. Ambas quedan visibles en su COS. Un reintento reutiliza la misma factura, sin duplicar ingresos ni reasignar el pago.

El origen `quick_payment` identifica este registro y lo excluye del cálculo de sobrepagos. No se crea un servicio ficticio, no se descuenta de una fase o negocio inferido y no se sincroniza automáticamente con HubSpot/Monday/Teamleader. El importe conserva su moneda EUR, sin conversiones.

Referencia del proveedor: [confirmación de Checkout mediante webhooks](https://docs.stripe.com/payments/existing-customers?platform=web&ui=stripe-hosted).

## Archivo temporal del flujo anterior

El catálogo y configurador antiguos se conservan en `/banca-online-2026-anterior`, con su administración en `/admin/banca-online-2026-anterior`. Sus nombres internos de rutas `banca-online.*` y `admin.banca-online.*` se mantienen, de modo que sus enlaces generan la URL archivada. Todos los enlaces con una ruta posterior a `/banca-online-2026/` redirigen a `/banca-online-2026` (303), sin conservar parámetros ni procesar cobros del flujo anterior. El archivo conserva sus propias rutas de pago.

`/banca-online-2026` abre ahora el pago rápido en EUR. El acceso administrativo anterior `/admin/banca-online-2026` lleva a los pagos rápidos por conciliar, conservando su autorización financiera. El estado y los retornos Stripe mantienen `/pago-rapido/{token}` para no cambiar las solicitudes idempotentes existentes y permitir consultar un pago confirmado. No se eliminan datos ni se modifican pagos históricos.
