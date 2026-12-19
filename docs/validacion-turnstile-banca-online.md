# Turnstile en banca online

## Alcance

- Widget y validación de servidor en `/banca-online-2026` y el envío por `/pago-rapido`.
- Widget y validación en la contratación anterior por país/plan, y en su paso de tarjeta.
- Montaje y retirada de widgets durante la navegación sin recarga y al pasar del configurador a la tarjeta.
- Renovación del token tras errores de envío, conservando datos y referencia de pago. El token consumido no se guarda en los datos de reintento de sesión.
- Límite por IP compartido con formularios públicos y ocultamiento de capacidades de banca en las rutas y procedencias de auditoría.

Se mantienen las claves y la activación de **Registros y seguridad**. No se requieren nuevas variables ni migraciones. Tras subir todos los archivos, limpiar las vistas y rutas almacenadas con `php artisan view:clear` y `php artisan route:clear`.

## Verificación

- 94 pruebas PHP correctas de banca, pagos rápidos, comprobantes, Stripe principal, seguridad pública y formularios CRM: 1120 aserciones.
- 44 pruebas adicionales correctas de Google y cobertura de autenticación: 1085 aserciones.
- Una comprobación adicional correcta de recuperación ante fallo de la pasarela: 11 aserciones.
- 4 pruebas JavaScript correctas: montaje tardío y tamaños, verificación antes de tokenizar, reintentos y transición al paso de tarjeta.
- Revisión de las tres pantallas en 1440, 390 y 320 px, sin desbordamiento horizontal. Se usó un sustituto local del widget para comprobar el diseño; se bloquearon las conexiones externas de esa revisión y la carga real de Stripe.
- Sintaxis PHP/JavaScript y `git diff --check`: correctos.

Las pruebas usan SQLite en memoria, Siteverify simulado y pasarelas simuladas. No se realizaron cobros ni se activaron configuraciones en producción. Los webhooks y las páginas de confirmación no solicitan CAPTCHA; continúan sus validaciones existentes.

## Incidencia del catálogo detectada al ampliar la revisión

`BancaOnlineCatalogCmsTest::test_selected_components_override_seeded_features_and_fixed_prices` falla: espera una lista vacía de beneficios y `BancaOnlineCatalog::packageFeatures` devuelve el beneficio configurado. Es una prueba directa del catálogo; ni ese servicio ni esa prueba se modificaron en esta ampliación. Los dos casos restantes de dicha suite pasaron. La discrepancia del catálogo queda pendiente y no se cuenta entre las pruebas satisfactorias anteriores.
