# Revisión de cambios recuperados del stash

Se revisó la recuperación del trabajo local sobre `63f4443e`, incluida la compatibilidad con las novedades de presupuestos, bajas de correo, conciliación de pagos y organización del menú que llegaron desde `b97ffc43`.

## Conflictos resueltos

- `app/Mail/CrmQuoteMail.php`: conserva el enlace de baja de los correos de presupuestos y la personalización de formularios/CTAs para su destinatario. Los seguimientos reciben ambas funciones.
- `app/Services/CrmQuoteAutomationService.php`: conserva el bloqueo por solicitudes de baja, el interruptor de IA, el estado de atención y la prevención de respuestas duplicadas cuando el equipo ya respondió o tiene un envío pendiente.

Se marcaron únicamente estos dos conflictos como resueltos en el índice. No se descartó el resto del trabajo recuperado y no se creó un commit.

## Compatibilidad revisada

Se compararon los doce archivos modificados a la vez por la actualización y por el trabajo local: los controladores y modelos de comunicaciones, los servicios de correo e IA, el menú, las plantillas de presupuestos, las rutas públicas e internas y la cobertura de autenticación. Se conservaron las políticas de abonos por servicio, la conciliación de pagos rápidos, los controles de visibilidad del menú y las rutas de baja de presupuestos.

La revisión detectó dos problemas adicionales:

- El seguimiento de mensajes podía descartar los campos nuevos de lectura, atención y respuesta si Eloquent había cargado antes las columnas anteriores a la migración. Se corrigieron las escrituras internas del seguimiento y se añadió una prueba que reproduce ese estado.
- El contexto y el trabajador general de IA no consultaban las bajas persistentes incorporadas por la actualización. Ahora respetan esas preferencias y dejan la comunicación para atención humana, manteniendo la copia al vendedor.

## Avisos de formularios al vendedor

El trabajo pendiente de esta conversación también queda conservado: cada formulario recibido de un representado con vendedor asignado prepara una notificación dentro de la app y un correo con el diseño de Sefar. Los dos avisos llevan a la respuesta exacta dentro de su ficha. Los reintentos no duplican avisos y un fallo de correo no elimina la respuesta ni la notificación interna. Antes de la primera entrega se comprueba la asignación actual.

Para activar este último añadido al desplegar, se debe aplicar `2026_12_18_140000_create_crm_capture_owner_notifications.php` con `php artisan migrate --force` y mantener el cron habitual de Laravel. No se añaden campos a `users`.

## Validación final

Pasaron 347 pruebas PHP (4.839 verificaciones) de presupuestos, abonos, pagos rápidos, comunicaciones, notificaciones, formularios, exportaciones, menú y autenticación, además de las 13 pruebas JavaScript disponibles. Se revisó la sintaxis de 91 archivos PHP y ocho archivos JavaScript modificados. No quedan rutas del índice en conflicto ni marcadores de conflicto en los archivos revisados.

El correo de aviso al vendedor se verificó en escritorio y teléfono con datos ficticios y un transporte de correo en memoria. Se comprobó el enlace directo, la notificación interna, las restricciones de acceso, los reintentos, los cambios de vendedor y la conservación de la respuesta cuando falla el correo. Las pruebas utilizaron SQLite en memoria y no enviaron comunicaciones reales ni modificaron producción.
