# Pagos rápidos y pagos iniciales de presupuestos

## Reglas de presupuestos

- Menos de 2.000: pago completo; no se ofrece abono ni descuento.
- Desde 2.000 hasta 5.999,99: inicial mínima del 50 %.
- Desde 6.000: inicial mínima del 20 %.

Los topes se aplican en euros, según la moneda operativa indicada. No se introduce conversión de divisas ni se alteran registros históricos. Una vez realizados pagos, el mínimo nunca supera el saldo pendiente. Un presupuesto de 500 no admite una inicial de 100. Los cobros históricos no se modifican. Un intento sin cobrar que quede por debajo del nuevo mínimo debe cancelarse mediante «Cambiar importe» antes de preparar un nuevo pago. La confirmación de un cobro ya realizado se conserva para no perder dinero efectivamente recibido.

El flujo existente no tiene una opción automática de descuentos por pagar completo; no se añade ningún descuento.

## Pago público

Ruta: `/pago-rapido`. No necesita usuario, correo verificado, contraseña ni acceso al COS. La persona indica su nombre, correo e importe en EUR (de 1 a 100.000 EUR, hasta dos decimales). Los datos de tarjeta se introducen únicamente en Stripe Checkout; no llegan a la App ni se guardan en la tabla provisional.

`quick_payments` guarda la referencia, los datos indicados (cifrados), el importe, la moneda, el modo Stripe, la sesión, el identificador del pago y el estado. Un token aleatorio permite consultar solo ese intento y reanudar la misma sesión. Un regreso desde Stripe no demuestra un cobro: el servidor consulta Stripe o valida su webhook y compara referencia, importe, moneda y modo antes de marcarlo como pagado. Los reintentos reutilizan la misma sesión y clave de idempotencia.

## Confirmación y avisos

Se utiliza la cuenta principal ya configurada en `services.stripe.secret`. No se crean proveedores ni cuentas Stripe nuevas.

Después del despliegue:

1. Ejecutar las migraciones, incluida `2026_12_14_100000_create_quick_payments_table`.
2. Registrar en la misma cuenta Stripe el endpoint `https://app.sefaruniversal.com/api/stripe/quick-payments/webhook`, para `checkout.session.completed` y `checkout.session.async_payment_succeeded`.
3. Configurar el secreto de **ese endpoint** en `STRIPE_QUICK_PAYMENT_WEBHOOK_SECRET`. Los secretos son distintos para cada endpoint y para cada modo. No reutilizar un secreto de otra cuenta.
4. Mantener el scheduler Laravel y el correo de la App operativos. `payments:reconcile-quick` verifica lotes de sesiones pendientes cada cinco minutos y reintenta los avisos pendientes; rota las verificaciones para no bloquear pagos nuevos detrás de sesiones abandonadas.

Solo después de la confirmación se avisa a los destinatarios administrativos existentes definidos en `TeamleaderPhasePaymentRecipients::ADDRESSES`: Abel/Administración, Presidencia administrativa y Contabilidad. El aviso contiene nombre/correo indicados, importe/moneda, fecha, referencia y enlace al listado protegido. Un fallo del correo no revierte ni pierde el cobro; queda pendiente de reintento. Los pagos de prueba se identifican expresamente y no pueden vincularse con expedientes reales.

## Conciliación

**Sin catalogar → Pagos rápidos por conciliar** (`/admin/quick-payments`) requiere `admin.payments` y acceso interno. Como toda pantalla nueva, su botón comienza en Sin catalogar; el administrador puede moverlo a Finanzas con Organizar menú. Administración busca un representado, comprueba referencias y deja una nota obligatoria al vincular. Se guardan representado, actor, fecha y nota. No se reasigna silenciosamente un registro ya vinculado.

La vinculación identifica al representado; no crea usuarios, compras, facturas ni abonos automáticos en COS/HubSpot/Monday/Teamleader. El formulario libre no identifica servicio, negocio o fase. Su aplicación contable debe revisarse por los canales financieros existentes, con el importe original en EUR, sin convertir monedas.

Referencia del proveedor: [confirmación de Checkout mediante webhooks](https://docs.stripe.com/payments/existing-customers?platform=web&ui=stripe-hosted).
