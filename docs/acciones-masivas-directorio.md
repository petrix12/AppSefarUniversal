# Selección y acciones masivas del directorio

En **Contactos y representados** hay casillas en la tabla y en las tarjetas de móvil, un contador y **Seleccionar esta página**. La selección se limita a los registros visibles, con un máximo de 100. Cambiar de página, búsqueda, tamaño de página o filtro elimina la selección y cualquier confirmación pendiente.

Los administradores internos pueden reasignar asesor, añadir a una lista, exportar CSV, bloquear, desbloquear y eliminar. La gestión de cuentas internas continúa reservada a superadministradores y permite exportar o eliminar. La propia cuenta y las cuentas con la marca `is_superadmin` quedan protegidas aunque tengan un rol de representado por error. Las autorizaciones se comprueban de nuevo al ejecutar y no dependen de ocultar botones.

Cada acción abre una revisión de los nombres y correos incluidos. La reasignación ofrece asesores internos vinculados a un Owner de HubSpot activo, actualiza el responsable y las marcas de conservación de asignación existentes. Añadir a una lista conserva notas y estados de contacto previos. El CSV incluye exclusivamente los registros seleccionados, omite credenciales y escapa fórmulas de hoja de cálculo.

Bloquear y desbloquear usan las restricciones existentes y dejan sus marcas externas pendientes de sincronización. El desbloqueo requiere una explicación y comprueba los retiros de HubSpot antes de modificar el lote. Si un bloqueo cambia durante la comprobación, hay que preparar de nuevo la operación. Eliminar exige marcar la revisión y escribir `ELIMINAR N` con el número exacto de cuentas; es una eliminación permanente mediante el mecanismo existente de la app.

Los cambios se ejecutan en una transacción. Si falla una cuenta o cambia su autorización, no se aplica el lote parcialmente. La tabla `user_bulk_operations` conserva una auditoría con el actor, la selección y el resultado; los datos personales de revisión están cifrados. Una confirmación repetida de la misma operación devuelve el resultado ya guardado. La auditoría permanece aunque se eliminen los contactos.

Despliegue: subir el código y ejecutar `php artisan migrate --force`. La selección y el CSV funcionan sin esta migración, pero las acciones que cambian datos requieren la nueva tabla. Se necesitan las migraciones existentes de listas, responsables y restricciones para las respectivas funciones. No se añaden columnas a `users`.
