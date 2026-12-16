# Organización del menú de la App

El administrador puede abrir **Configuración → Organizar menú** para cambiar nombres, orden, categorías y roles que pueden ver cada elemento. Puede arrastrar filas, usar las flechas o elegir otra categoría. La vista previa no concede permisos: cada persona sigue viendo solo los destinos permitidos.

Los cambios se guardan como preferencias de presentación en `settings`, clave `navigation.layout.v1`. No se escriben archivos de rutas ni la configuración de AdminLTE. Los destinos, iconos y permisos proceden exclusivamente del código. Cada elemento conserva también los permisos de sus categorías originales al moverlo. Los cambios concurrentes se rechazan para evitar sobrescribir la edición de otro administrador. El menú del portal Cliente conserva su configuración independiente.

## Pantallas nuevas

El catálogo se vuelve a construir a partir del menú de código y las rutas registradas. Una pantalla GET autenticada, con nombre, sin parámetros obligatorios y con método de controlador `index`, `listing`, `create`, `show` o `edit`, que todavía no figure en el menú, aparece automáticamente en **Sin catalogar**. Su acceso en el menú queda limitado a administradores, además de los controles de autorización de la propia ruta.

No se convierten en enlaces las rutas POST/PUT/PATCH/DELETE, callbacks OAuth, búsquedas, sincronizaciones, descargas, exportaciones ni rutas que requieran el ID de un registro. Estas solicitudes necesitan contexto o son operaciones, no pantallas de entrada. Para nuevos puntos de entrada, usa un método de pantalla explícito y conserva sus middleware/policies; nunca publiques una acción con efectos secundarios mediante GET.

Renombrar un botón no modifica el nombre técnico de su ruta. Una pantalla eliminada del código desaparece del catálogo, aunque existan preferencias antiguas. Los nuevos elementos se incorporan sin reemplazar la organización guardada.

## Visibilidad por roles

El superadministrador dispone además de **Ocultar elemento**. Ocultar una categoría retira también sus descendientes del menú. El elemento permanece en el organizador para poder volver a mostrarlo; no se elimina su ruta. Los administradores normales conservan la edición de nombres, orden y roles, pero no pueden cambiar esta ocultación, omitir un elemento oculto al guardar ni hacerlo visible moviéndolo fuera de una categoría oculta. La preferencia se guarda en `settings`; no requiere una migración nueva.

Cada categoría y botón permite elegir **Todos los roles con permiso** (comportamiento inicial) o una lista de roles internos. Una lista vacía oculta ese elemento para todos los roles. Si una persona tiene varios roles, basta con que uno esté seleccionado. También debe cumplir la visibilidad de la categoría donde se encuentra el botón.

La selección solo limita la presentación del menú; no concede ni elimina permisos de las rutas. Los controles originales del botón y de sus categorías de origen siguen vigentes. El portal Cliente mantiene su menú independiente. Para recuperar el editor si ocultaste su botón, un administrador autorizado puede abrir `/admin/navigation` directamente.
