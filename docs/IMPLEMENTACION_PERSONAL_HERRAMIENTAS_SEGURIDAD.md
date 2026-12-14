# Actualización de personal, herramientas y seguridad

## Alcance funcional
- Edición y archivo lógico de empleados y usuarios. El retiro conserva el historial; impide desactivar o archivar al empleado con custodia pendiente. Un administrador debe desactivar una cuenta vinculada cuando el operador no posee permiso de gestión de usuarios.
- Cajón/grupo y categoría por herramienta, filtros, impresión por empleado, estado extraviado y seguimiento de reemplazo con incidencias.
- Carga inicial por lote: pegar desde Excel, sin encabezado, una fila por unidad con código único, nombre, marca, estado (bueno/regular/dañado/extraviado/mantenimiento), notas y reemplazo (sí/no). El formulario permite registrar un documento y fecha de origen. Si se confirma la custodia personal actual, seleccionar al empleado activo; el registro distingue custodia inicial de entrega nueva. No se deduce automáticamente la fecha de entrega del documento.
- Asignación múltiple atómica; no admite herramientas no disponibles. Un extravío no genera devolución física. El cierre administrativo requiere una segunda confirmación y conserva el historial. Si aparece la herramienta, se registra su recuperación con observaciones.
- Los datos reales de los documentos quedan pendientes de carga autorizada; no hay seeders con empleados o herramientas del cliente.

## Despliegue seguro
La migración agrega columnas y una tabla de incidencias, sin borrar registros. Probar en una réplica SQL Server y verificar respaldo antes de desplegar en producción. La migración no elimina campos de historial en rollback.

Render termina TLS y redirige HTTP a HTTPS; Laravel ya reconoce el proxy y genera URLs HTTPS. Se agregan HSTS en HTTPS de producción, cabeceras de seguridad compatibles con impresión y no almacenamiento de respuestas web, cookies Secure y sesión cifrada como valores predeterminados en producción. Las sesiones existentes podrían requerir entrar de nuevo.

Configuración de producción a confirmar en Render (no publicar valores privados):
- APP_ENV=production
- APP_DEBUG=false
- APP_URL=https://<dominio>
- SESSION_SECURE_COOKIE=true
- SESSION_HTTP_ONLY=true
- SESSION_ENCRYPT=true
- DB_REQUIRE_SECURE_TRANSPORT=true (solo tras verificar el certificado)
- DB_ENCRYPT=yes
- DB_TRUST_SERVER_CERTIFICATE=no

La actualización conserva la configuración de conexión preexistente hasta activar DB_REQUIRE_SECURE_TRANSPORT. No activar el ajuste estricto hasta verificar que el certificado de SQL Server es confiable por el contenedor y que el nombre DB_HOST coincide con su certificado. No se debe usar TrustServerCertificate=yes como sustituto de validación en producción. La configuración del entorno sobrescribe los valores predeterminados; el indicador estricto fuerza Encrypt=yes y TrustServerCertificate=no sin depender de los valores anteriores. No rotar APP_KEY sin analizar datos cifrados existentes. Ejecutar en instancia de prueba con conexión real:
`php artisan security:verify-transport`
El comando no muestra credenciales y comprueba el cifrado efectivo de la sesión SQL mediante el DMV. Si la cuenta no puede consultar el DMV, pedir verificación al encargado de SQL Server.
Una vez confirmada la configuración, comprobar login, inventario, contabilidad, Kardex, herramientas e impresión; después desplegar.

## Protección del código
La compilación de producción minifica identificadores y contenido de JS/CSS y no publica source maps. No garantiza que sea imposible analizar el JavaScript que llega al navegador. PHP debe permanecer del lado servidor, fuera del directorio público; no se ofusca el código Laravel completo porque rompería potencialmente la carga de clases, reflexión y dependencias. No incorporar claves secretas en variables VITE_* ni cifrado simétrico con claves entregadas al navegador. El repositorio es público: revisar acceso de Render antes de hacerlo privado; no cambiar visibilidad ni secretos automáticamente.

## Validación
`php -d zend.assertions=1 -d assert.exception=1 tests/scripts/verificar_personal_herramientas.php` (solo SQLite en memoria, nunca producción).
`npm.cmd run typecheck`
`npm.cmd run build`
