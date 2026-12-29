# Validación completa de la suite · 29/12/2026

La suite general termina correctamente después de corregir los problemas de entorno, fixtures y comportamiento encontrados. La ejecución final usa opciones que hacen fallar también las advertencias y pruebas riesgosas.

## Resultado final

| Comprobación | Resultado |
| --- | --- |
| PHPUnit, suite completa | 2021 pruebas, 17946 aserciones |
| Errores / fallos / advertencias / pruebas riesgosas | 0 / 0 / 0 / 0 |
| Pruebas omitidas | 3, por función desactivada |
| JavaScript, ambas carpetas de pruebas | 46 aprobadas, 0 fallos |
| Sintaxis PHP de archivos modificados y `git diff --check` | Correctos |

Las tres omisiones pertenecen al panel de gestión de tokens API de Jetstream, desactivado por la configuración existente. Se mantiene esa configuración; las pruebas de APIs propias y Sanctum sí forman parte de la suite ejecutada.

- `Tests\Feature\ApiTokenPermissionsTest::test_api_token_permissions_can_be_updated`
- `Tests\Feature\CreateApiTokenTest::test_api_tokens_can_be_created`
- `Tests\Feature\DeleteApiTokenTest::test_api_tokens_can_be_deleted`

## Correcciones

- **Aislamiento de bases de datos:** las conexiones principal y Onidex usan SQLite en memoria antes de ejecutar migraciones. La suite exige entorno `testing`. La migración de índices Onidex reconoce su dialecto MySQL y sus pruebas verifican esa rama con mocks. Las solicitudes HTTP no simuladas se rechazan en los tests.
- **Dependencias:** se instalaron las siete dependencias ausentes que ya estaban fijadas en `composer.lock`, sin actualizar versiones ni ejecutar scripts de instalación. Los manifiestos y el lockfile no cambiaron.
- **COS:** un campo de certificado vacío no marca aprobación; un informe reciente permanece en su hito hasta que exista certificado descargado.
- **Catálogo de banca:** los componentes seleccionados determinan las prestaciones y el importe, mientras un paquete recién sembrado con lista vacía conserva su precio fijo y prestaciones. La regresión nueva comprueba su disponibilidad.
- **Finanzas:** los importes del informe de sobrepagos conservan los dos decimales, incluso para cantidades enteras.
- **Correo:** el transporte seguro de Gmail puede funcionar sin la extensión IMAP de PHP. Los encabezados se analizan con la dependencia MIME instalada y conservan todas las referencias. La regresión verifica que una referencia local posterior a otra externa siga asociando la respuesta con el presupuesto, sin descargar adjuntos ni responder automáticamente.
- **CRM:** se corrigió una captura faltante del estado anterior dentro de la transacción de contactos. Los fixtures incluyen las tablas requeridas y los mocks HTTP interceptan el cliente utilizado actualmente. Las pruebas mantienen la separación entre leads y clientes y la protección de datos de acceso/pago.
- **Eliminación de cuentas:** una actualización sobre un objeto de usuario almacenado en caché después de su eliminación ya no intenta insertar una auditoría huérfana. Se verifica el cierre de sesión y la ausencia del usuario y sus auditorías.
- **Sesiones:** la prueba que antes no hacía aserciones ahora utiliza sesiones reales en SQLite y comprueba que solo se eliminan las otras sesiones del mismo usuario. Una contraseña incorrecta no puede hacerlo.
- **Pruebas desactualizadas:** se ajustaron fixtures de roles y esquemas, versiones temporales de datos remotos y fecha de agenda. Las expectativas reflejan el acceso actual al COS, el registro heredado desactivado y la revisión manual de coincidencias ambiguas de leads; no se reactivan funciones ni se relajan sus controles.

Las correcciones de registro, Google, confirmación de correo y reintentos de pagos de la validación anterior también forman parte de esta ejecución completa.

## Reproducción

```sh
composer install --no-scripts --no-interaction
vendor/bin/phpunit --fail-on-risky --fail-on-warning
node --test tests/JavaScript/*.test.cjs tests/js/*.test.js
git diff --check
```

Registros locales de la ejecución final:

- PHPUnit: `/private/tmp/appsefar-general-fixed.log`
- JUnit: `/private/tmp/appsefar-general-fixed.xml`
- JavaScript: `/private/tmp/appsefar-js-fixed.log`

## Alcance

Validación automatizada local con integraciones simuladas. No se realizaron cobros reales ni envíos SMTP reales; no se desplegaron los cambios. Los tests SQLite no sustituyen una comprobación de integración contra MySQL y servicios reales en un entorno de pruebas autorizado. La revisión independiente de los cambios no detectó bloqueantes pendientes.
