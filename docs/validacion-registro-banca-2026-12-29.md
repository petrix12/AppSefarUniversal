# Validación de registro y banca online · 29/12/2026

> Actualización: los errores de la suite general descritos en este informe histórico quedaron corregidos. El resultado vigente y los comandos de ejecución están en [Validación completa de la suite](validacion-suite-general-2026-12-29.md).

La ejecución final de los flujos afectados terminó sin fallos. La suite global exploratoria tiene problemas pendientes y no permite afirmar que toda la aplicación esté validada.

## Resultado final de los flujos afectados

| Comprobación | Resultado |
| --- | --- |
| PHP: registro, Google, confirmación de correo, acceso y pagos | 554 pruebas; 6215 aserciones; 0 fallos; 0 errores |
| JavaScript de `tests/JavaScript` y `tests/js` | 46 pruebas; 0 fallos |
| Sintaxis PHP de archivos nuevos/modificados y JavaScript de pagos | Correcta |
| `git diff --check` | Correcto |

Se verificaron cierre de sesión e ID/CSRF renovados al abrir `registerv2`, clientes bloqueados, coordinadores sin contrato, eliminación de «recordarme», rechazo de una cookie de acceso anterior, cancelación de segundo factor pendiente y posibilidad de iniciar sesión después con otra cuenta. La confirmación de correo, el progreso de Google y los datos/errores del formulario se conservan.

También se probaron correos de pagadores Gmail, Outlook y Sefar sin cuenta en el COS, correo del beneficiario y pasaporte, validación sintáctica, captcha/honeypot, pagos individuales y repartidos, asociación/revisión manual, aviso de contabilidad y reintentos sin crear otro pago. El JavaScript de restauración de caché se ejecutó en Node/VM para comprobar recarga al restaurar y ausencia de bucle al cargar normalmente.

## Correcciones encontradas durante las pruebas

1. **Redirección antes de cerrar sesión:** clientes bloqueados y coordinadores sin contrato recibían una redirección antes de alcanzar el controlador. Las dos regresiones reprodujeron HTTP 302 antes de la corrección. El cierre de sesión se movió a `LogoutForRegisterV2`, justo después de iniciar sesión HTTP y antes de los controles de acceso; ambas pruebas pasan. El middleware actúa solo en `register.v2.form`.
2. **Conflicto al reenviar un pago confirmado:** los datos de facturación de Stripe añadidos al registro hacían fallar la comparación con el formulario original. Dos regresiones reprodujeron HTTP 409. La comparación ahora excluye únicamente el enriquecimiento contable del servidor y permite recuperar el pago confirmado. Cambiar el pasaporte del beneficiario sigue devolviendo conflicto.
3. **Expectativa de prueba anterior:** la prueba de captcha de banca todavía exigía rechazar un correo por la lista de exclusiones del registro. Se actualizó para exigir rechazo de sintaxis inválida; las nuevas pruebas comprueban que un correo válido excluido del registro sí puede pagar y que el filtro del registro sigue activo.

## Exploración de la suite completa

La ejecución inicial de `vendor/bin/phpunit` examinó 2.004 pruebas y terminó con 125 errores, 10 fallos, 1 omitida y 10 marcadas como riesgosas. Este resultado corresponde a la ejecución exploratoria anterior a las correcciones indicadas; la suite global no se repitió después. La selección final de flujos afectados sí se volvió a ejecutar completa.

- 114 errores dependen de la conexión secundaria `onidex`, no disponible en este entorno de pruebas.
- Otros errores incluyen tablas ausentes en esquemas de pruebas, credenciales de HubSpot no configuradas y clases IMAP no disponibles.
- Los fallos globales incluyen catálogo de banca, estado COS, comunicaciones, informes de sobrepagos, espejo CRM, ruta inicial y agenda. La expectativa antigua de captcha indicada arriba quedó corregida y pasa en la ejecución final.

Los resultados globales requieren una revisión aparte; no se ha establecido una línea base limpia para atribuir cada fallo.

## Reproducción

```sh
vendor/bin/phpunit tests/Feature/QuickPayment*Test.php tests/Feature/PrimaryStripePaymentsTest.php tests/Feature/RegistrationEmailVerificationTest.php tests/Feature/RegistrationSecurityTest.php tests/Feature/RegistrationMeetingWebhookTest.php tests/Feature/GoogleAuthenticationTest.php tests/Feature/PublicRegistrationGuardTest.php tests/Feature/BancaOnlineCaptchaTest.php tests/Feature/WebRouteSecurityTest.php tests/Feature/ClientRouteAccessTest.php tests/Feature/ClientRestrictionTest.php tests/Feature/RouteAuthenticationCoverageTest.php tests/Feature/SharedEmailTemplateTest.php tests/Feature/EmailBrandingTest.php tests/Feature/InternalAccountRoleProtectionTest.php tests/Feature/TemporaryServicePricesTest.php
node --test tests/JavaScript/*.test.cjs tests/js/*.test.js
git diff --check
```

Registros locales de esta ejecución:

- PHP final: `/private/tmp/appsefar-focused-validation-20261229.log`
- JUnit final: `/private/tmp/appsefar-focused-validation-20261229.xml`
- JavaScript final: `/private/tmp/appsefar-js-validation-20261229.log`
- Exploración global inicial: `/private/tmp/appsefar-validation-20261229.log`
- JUnit global inicial: `/private/tmp/appsefar-validation-20261229.xml`

## Límites

Validación automatizada local. Las integraciones de los flujos seleccionados usan fixtures/mocks; no se han verificado un cobro real, una entrega SMTP real, un OAuth real ni el despliegue en producción. Las pruebas JavaScript no sustituyen una comprobación en un navegador real.
