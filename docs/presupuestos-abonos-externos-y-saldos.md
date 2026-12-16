# Abonos externos y recordatorios de saldo

En la ficha de un presupuesto enviado, el equipo puede registrar un abono recibido fuera de la app mediante «Registrar abono recibido por otro medio». Se indican importe, moneda del presupuesto, medio, referencia y fecha, y se confirma que el pago fue verificado. El registro actualiza el saldo, conserva quién lo registró y genera un comprobante descargable; ese comprobante no se envía automáticamente por correo.

No se pueden registrar importes superiores al saldo ni mientras existe un intento de Stripe pendiente de resolver. El primer abono puede registrarse después de vencer el presupuesto si fue recibido dentro de su vigencia; un primer pago posterior requiere revisión. Una referencia externa repetida no se contabiliza dos veces; si ya figura en otro comprobante de la app, requiere conciliación. El registro del presupuesto no sincroniza por sí solo el pago con otros CRM o sistemas bancarios.

Los presupuestos parcialmente abonados reciben un correo cada 30 días desde el último pago o el último recordatorio, lo que haya ocurrido después. Al activar esta función, los saldos que ya llevan 30 días o más desde su último abono quedan listos para el próximo proceso automático. El correo indica el saldo y permite consultarlo y abonarlo; no crea cargos automáticos. El seguimiento se detiene al liquidar el presupuesto o mediante el botón de la ficha.

Las solicitudes previas de no recibir correos, las respuestas negativas, los correos bloqueados y los expedientes restringidos impiden el envío. Una respuesta sin clasificar o ambigua y sin atender aplaza el recordatorio hasta que se revise. Si el proveedor no confirma un envío, el seguimiento queda para revisión y no se reenvía automáticamente.

Para comprobar los seguimientos pendientes sin enviar correos puede ejecutarse `php artisan followups:quote-balances --dry-run`. El proceso real se ejecuta cada hora. Los importes se muestran sin `,00` cuando no hay céntimos, pero los cálculos y las cantidades con céntimos se conservan.
