# WP Agent Bridge — diseño v1

## Para qué
Gestionar desde Claude Desktop las webs a las que Pablo hace mantenimiento, sin usuario/contraseña de cada web y sin pagar API. Claude habla por MCP con un WordPress local (HUB, en Local para Windows) y el hub envía las órdenes a cada web.

## Objetivos
- Un solo plugin con dos modos (Ajustes → modo SITIO o HUB).
- Modo sitio: token propio por web y abilities de mantenimiento (info, contenido, plugins/temas, instalar, activar, actualizar).
- Modo hub: alta de webs, prueba de conexión, tabla de estado, abilities para Claude (listar webs, estado, ejecutar en una o varias webs) y acceso FTP/FTPS/SFTP a cualquier web (WordPress o no).
- Actualizaciones desde las releases de GitHub.

## Fuera de la v1
Edición de Elementor, copias de seguridad antes de actualizar, claves SSH para SFTP (solo contraseña en v1).

## Anti-objetivos (aunque funcione, sería un fallo)
- Que el token sirva para algo más que las rutas de este plugin.
- Abilities que ejecuten PHP arbitrario o editen archivos **en el modo sitio**.
- Crear usuarios nuevos en las webs.
- Que un fallo en una web pare el lote entero.

## Restricciones
WordPress 6.9+ (Abilities API en el núcleo), PHP 8.0+, MCP Adapter 0.7.x (wordpress.org, slug `mcp-adapter`). Prefijo `wpab` en todo, `permission_callback` en todo.

## Cómo funciona

### Modo SITIO
- **Token**: se genera con `random_bytes(32)`, se muestra una sola vez y se guarda solo su SHA-256. Se puede regenerar y revocar.
- **Autenticación**: filtro `rest_authentication_errors` (se ejecuta solo en peticiones REST). Si la cabecera `X-WPAB-Token` va a una ruta `wp-abilities/v1/wpab/*`, por HTTPS, y el hash coincide (`hash_equals`), actúa como el **administrador existente elegido en Ajustes** (no se crean usuarios). Cualquier otra ruta con token se rechaza (403).
- **Límite de intentos**: 5 fallos por IP en 15 minutos (transient) y luego 403 durante 15 minutos.
- **Abilities** (categoría `wpab-mantenimiento`, `show_in_rest`, cada una se puede desactivar):
  `wpab/site-info`, `wpab/list-content`, `wpab/get-content`, `wpab/list-updates`, `wpab/install-plugin`, `wpab/toggle-plugin`, `wpab/update` (plugins, temas o núcleo con el Upgrader y `Automatic_Upgrader_Skin`).
- **Log**: opción `wpab_log` sin autoload, con tope de 500 entradas (fecha, ability, parámetros y resultado resumido). Se ve en el panel.

### Modo HUB
- **Webs**: opción `wpab_sites`. Cada web lleva nombre, URL, token (opcional) y FTP (opcional: protocolo ftp/ftps/sftp, host, puerto, usuario, contraseña y ruta raíz). Una web sin WordPress es una web con solo FTP. Los secretos se cifran con `sodium_crypto_secretbox` y una clave derivada de `wp_salt('auth')` y `wp_salt('secure_auth')`. Si se cambian los salts hay que volver a introducir los secretos (lo explica el README).
- **Panel**: alta, edición y borrado; botón «Probar conexión» (WP y FTP); tabla de estado.
- **Llamadas remotas**: a la API REST del núcleo `wp-abilities/v1/{ability}/run` con `wp_remote_request`. Usa GET para las de solo lectura, POST para las demás y DELETE para las destructivas, si la prueba en vivo lo confirma.
- **Lotes**: `wpab/run-remote` acepta una lista de webs, procesa como mucho 5 por llamada (con `set_time_limit` por web) y devuelve los resultados y las webs `pendientes`, para que Claude vuelva a llamar con el resto. Si una web falla, queda marcada y el lote sigue.
- **FTP** (`wpab/ftp-list`, `ftp-read`, `ftp-write`, `ftp-delete`, `ftp-rename`, `ftp-mkdir`): FTP y FTPS con la extensión `ftp` de PHP y SFTP con phpseclib 3 incluida en `lib/`. El contenido viaja como texto o como base64 para binarios. Las de escritura se marcan `destructive`, así que Claude Desktop pide permiso en cada uso. El README avisa de no pulsar «Permitir siempre» en esas herramientas.
- **MCP**: un servidor propio `wpab-hub` (`mcp_adapter_init` → `create_server`) que expone solo las abilities del hub. Conexión recomendada desde Claude Desktop: HTTP con `@automattic/mcp-wordpress-remote` y una contraseña de aplicación del hub local. STDIO (`wp mcp-adapter serve`) se documenta como alternativa.

### Actualizaciones
Plugin Update Checker v5p7 (el mismo que plugin-instagram), con los assets de release `wp-agent-bridge.zip`. GitHub Action: al hacer push de un tag `v*.*.*`, crea el zip sin `docs/` ni `.github/` y lo adjunta a la release.

## Enfoques considerados
1. **API REST de abilities del núcleo y token propio (elegido)**: no inventa endpoints y usa la validación de esquemas del núcleo. El coste es controlar bien qué rutas abre el token.
2. Endpoints REST propios: más control, pero duplican lo que ya hace el núcleo. Descartado por petición expresa.
3. Contraseñas de aplicación en cada web: sin código de autenticación propio, pero dan acceso a toda la REST. Va contra el objetivo.

## Lo que queda a criterio de quien lo construya
Los nombres internos, el formato exacto de la salida de cada ability y el diseño del panel (tablas estándar de wp-admin).

## Pruebas
No hay Docker, así que no se usa wp-env. Se prueba en Local con un sitio hub y un sitio cliente. Para pruebas locales sin HTTPS hay una constante `WPAB_ALLOW_HTTP`, que solo funciona si `wp_get_environment_type()` es `local`. El código de token, cifrado y lotes se comprueba con `php -l` y un script de autocomprobación.
