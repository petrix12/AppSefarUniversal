# Pagos del COS en Ventas de Monday

## Comprobación en producción del 4 de diciembre de 2026

La captura contenía tres comprobantes del 3 de diciembre. Se consultaron las facturas y sus compras mediante el MCP de App Sefar y se buscó cada referencia exacta de Stripe en el tablero de Monday. Estas comprobaciones fueron de solo lectura.

El tablero **Ventas 2026**, ID `18393840903`, y el grupo **Pagos sin conciliar 2026**, ID `group_mkzadajd`, están disponibles y coinciden con el destino del código.

| Comprobante | Representado | Importe confirmado en la app | Resultado en Monday |
| --- | --- | --- | --- |
| 2062 | Adina Arévalo | 2.411 EUR | No se encontró un registro activo con la referencia del pago. |
| 2063 | Carlos Iván Medina Alanis | 599 EUR | Elemento `13712801527`, dentro de Pagos sin conciliar 2026. |
| 2064 | Alfonso Ignacio Otero Koves | 49 EUR | Elemento `13712893579`, dentro de Pagos sin conciliar 2026. |

El comprobante 2062 corresponde al abono 8024, `teamleader_phase_installment`, fase 98. Su metadata conserva el pago confirmado, pero HubSpot y Teamleader figuran en revisión por falta de un enlace único de expediente. Ese problema de asociación se conserva: no se modifica ni se adivina un negocio para registrar la venta. Los otros dos pagos aparecen sincronizados en ambos CRM y en Monday; no se verificó un corte general a partir del día 3.

En Monday, la venta de Carlos está titulada «Registro», aunque la compra de la app corresponde a Auditoría de Expedientes. No se cambió ese elemento durante el diagnóstico. La ausencia de Adina se corresponde con una omisión del código de pagos por fases: guardaba el comprobante y encolaba HubSpot/Teamleader, pero no registraba la venta en Monday. Los pagos del carrito tienen otro flujo que sí lo hace. La revisión no permite atribuir el problema a un cambio publicado el 3 de diciembre.

## Corrección de los pagos nuevos

Stripe y PayPal encolan el comprobante completo de las fases, antes de generar PDF o enviar correo. Un fallo de correo no impide que el scheduler complete el registro. Monday se procesa de forma independiente de HubSpot y Teamleader; no necesita una asociación CRM para consignar un pago ya confirmado para conciliación.

El scheduler de Laravel ejecuta cada minuto:

```sh
php artisan cos:sync-monday-sales --pending --write --limit=10
```

Solo se procesan comprobantes que hayan sido encolados explícitamente. No se importan de oficio todos los pagos antiguos. No se realiza ningún cargo, devolución ni conciliación bancaria: se añade la constancia del pago a Pagos sin conciliar.

Cada comprobante genera un solo elemento, aunque incluya varios abonos. El importe procede de las compras pagadas del comprobante, excluyendo los espejos históricos y los registros de saldo. Se validan titularidad, moneda EUR y referencia de transacción. Los metadatos de seguimiento se guardan en la primera compra real de ese comprobante, en `crm_payment_sync.providers.monday`; no se añaden columnas a `users` ni se requieren migraciones. La ficha administrativa muestra también el estado de Monday cuando existe.

Antes de crear un elemento se busca la referencia exacta de la transacción en todos los grupos activos del tablero. Si ya existe un único elemento con importe, método y moneda compatibles, se conserva: no se duplica, edita ni mueve. Si hay varias coincidencias o diferencias de importe, se requiere revisión. Las búsquedas paginadas incompletas no se interpretan como ausencia.

La intención de creación queda persistida antes de llamar a Monday, con un arrendamiento para impedir dos trabajadores simultáneos. Se usa una clave de idempotencia estable. Si se pierde una respuesta, el siguiente intento busca el resultado; si no puede encontrarlo, no repite la creación. El estado pasa a revisión tras ocho intentos. Los rechazos definitivos permiten reintentar después de corregir el permiso o los datos. Las [claves de idempotencia de Monday](https://developer.monday.com/api-reference/docs/idempotency) tienen límites de conservación; por eso el control local no depende únicamente de esa cabecera.

## Publicación y recuperación de Adina

Después de publicar el código, aplicar `php artisan config:clear`. No necesita migraciones ni otro worker. Mantener el `schedule:run` habitual.

Revisar el plan local y buscar el registro en Monday sin escribir:

```sh
php artisan cos:sync-monday-sales --invoice=2062 --check-remote
```

Registrar o recuperar exclusivamente ese comprobante:

```sh
php artisan cos:sync-monday-sales --invoice=2062 --write
```

Repetir el comando conserva el identificador remoto confirmado. No se deben repetir los cobros ni crear otra factura. Los comprobantes 2063 y 2064 ya existen; la recuperación no debe generarlos otra vez. El comprobante 2062 todavía no se registró en Monday como parte de esta revisión: falta publicar y ejecutar el comando en producción.

Configuración opcional: `MONDAY_COS_SALES_ENABLED` permite detener este proceso sin borrar los pendientes. `MONDAY_SALES_BOARD_ID` y `MONDAY_SALES_GROUP_ID` permiten cambiar el destino; los valores predeterminados son los de Ventas 2026 comprobados. Antes de usar otro tablero deben revisarse también sus identificadores de columnas. El cambio de año no selecciona automáticamente otro destino.

El registro operativo se conserva en `storage/logs/cos-monday-sales.log`, con identificador de comprobante, estado y clase del error; no se vuelcan credenciales ni cuerpos de respuestas. La falta de asociación de Adina con su negocio en HubSpot/Teamleader requiere una revisión independiente y no bloquea este registro en Monday.
