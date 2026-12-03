# WP Agent Bridge

Gestiona desde **Claude Desktop** las webs WordPress a las que haces mantenimiento, sin usuarios ni contraseñas de cada web y sin pagar API.

```
Claude Desktop ──MCP──▶ HUB (WordPress local, https://hubmdp.local) ──HTTPS + token──▶ webs WordPress (modo SITIO)
                                                              └──FTP / FTPS / SFTP──▶ cualquier web (también no WordPress)
```

Un único plugin con dos modos, que se elige en **Ajustes → WP Agent Bridge**:

| Modo | Dónde | Qué hace |
|---|---|---|
| **SITIO** | En cada web remota | Expone abilities de mantenimiento protegidas por un token |
| **HUB** | Solo en tu WordPress local | Guarda las webs (cifradas), habla con ellas y se las ofrece a Claude por MCP |

Requisitos: WordPress 6.9 o superior (trae la Abilities API) y PHP 8.0 o superior. El hub necesita además el plugin **MCP Adapter**.

---

## 1. Instalación en una web (modo SITIO)

1. Descarga `wp-agent-bridge.zip` de la [última release](https://github.com/burkum3/wp-agent-bridge/releases/latest) e instálalo en **Plugins → Añadir nuevo → Subir plugin**. Actívalo.
2. Ve a **Ajustes → WP Agent Bridge**. El modo por defecto ya es **SITIO**.
3. En **Actuar como**, elige un administrador que ya exista y guarda. Las órdenes del hub se ejecutan con sus permisos; el plugin no crea usuarios.
4. Pulsa **Generar token** y cópialo: **solo se muestra una vez**. La web guarda únicamente su hash SHA-256.
5. Si quieres, desactiva las abilities que no quieras permitir en esa web.

Seguridad del modo SITIO:
- El token solo se acepta en las rutas `wp-abilities/v1/wpab/*`. No da acceso a wp-admin, al resto de la API REST ni a abilities de otros plugins.
- Solo funciona por **HTTPS**. Tras 5 intentos fallidos desde una IP, esa IP queda bloqueada 15 minutos.
- Puedes **regenerar** el token (el anterior deja de funcionar) o **revocarlo** en cualquier momento.
- Cada acción se apunta en el **Registro** de esa misma página: fecha, ability, parámetros y resultado.
- No hay abilities que ejecuten PHP ni editen archivos.

Abilities del modo SITIO:

| Ability | Qué hace |
|---|---|
| `wpab/site-info` | Versión de WordPress y PHP, tema, constructor (Elementor, Divi…) y salud del sitio |
| `wpab/list-content` | Lista páginas o entradas |
| `wpab/get-content` | Lee una página o entrada |
| `wpab/list-updates` | Plugins, temas y núcleo, con sus actualizaciones pendientes |
| `wpab/install-plugin` | Instala un plugin de wordpress.org (y lo activa si se pide) |
| `wpab/toggle-plugin` | Activa o desactiva un plugin |
| `wpab/update` | Actualiza plugins, temas o el núcleo con el Upgrader de WordPress |

> Si la web está detrás de un proxy o CDN que termina el HTTPS (por ejemplo, Cloudflare en modo «Flexible»), WordPress puede no detectar el HTTPS y el token se rechazará. Usa el modo «Full» o define `$_SERVER['HTTPS'] = 'on'` en `wp-config.php` según tu proveedor.

## 2. Instalación en el hub (modo HUB, en Local)

1. En Local crea el sitio `hubmdp` (`https://hubmdp.local`) con WordPress 6.9 o superior.
2. Instala y activa el plugin **MCP Adapter**: en **Plugins → Añadir nuevo**, busca «MCP Adapter».
3. Instala **WP Agent Bridge** igual que en una web. En **Ajustes → WP Agent Bridge**, elige **HUB** y pulsa **Cambiar modo**.
4. **Añadir web**: nombre, URL, token (el que generaste en la web) y, si quieres, los datos de FTP:
   - Protocolo: FTP, FTPS (explícito) o SFTP.
   - Ruta raíz: por ejemplo, `/public_html`. Vacía = carpeta de inicio del usuario.
   - Una web **que no es WordPress** se da de alta solo con FTP, sin token.
5. Pulsa **Probar conexión**. La tabla muestra el último estado de cada web.

Los tokens y las contraseñas FTP se guardan **cifrados con sodium**, con una clave derivada de los salts de `wp-config.php` del hub. Si cambias esos salts, tendrás que volver a introducir los tokens y las contraseñas.

Abilities que el hub ofrece a Claude (servidor MCP `wpab-hub`):

| Herramienta | Qué hace |
|---|---|
| `wpab-hub-list-sites` | Lista las webs |
| `wpab-hub-site-status` | Estado de una web |
| `wpab-hub-run` | Ejecuta una ability en una o varias webs. Procesa 5 webs por llamada (1 si es `update` o `install-plugin`) y devuelve las `pending`. Si una web falla, el lote sigue y el informe lo indica |
| `wpab-ftp-list`, `wpab-ftp-read` | Listar carpetas y leer archivos (2 MB como máximo) |
| `wpab-ftp-write`, `wpab-ftp-delete`, `wpab-ftp-rename`, `wpab-ftp-mkdir` | Escribir, borrar, renombrar o mover y crear carpetas |

> ⚠️ Las herramientas que modifican algo están marcadas como **destructivas**, así que Claude Desktop te pedirá permiso cada vez. **No pulses «Permitir siempre»** en las de FTP ni en `wpab-hub-run` si quieres que siempre te pregunte.

## 3. Conectar Claude Desktop con el hub

El archivo de configuración de Claude Desktop en Windows es `claude_desktop_config.json`, dentro de `%LOCALAPPDATA%\Claude-Data\claude_…\` (versión de la Microsoft Store) o de `%APPDATA%\Claude\` (instalador clásico). También puedes abrirlo desde Claude Desktop en **Configuración → Desarrollador → Editar configuración**. Después de cambiarlo, cierra Claude Desktop del todo (también desde la bandeja del sistema) y vuelve a abrirlo.

### Opción A (recomendada): un botón

1. Necesitas Node.js instalado (`npx`).
2. Cierra Claude Desktop (también desde la bandeja del sistema).
3. En el hub, ve a **Ajustes → WP Agent Bridge → Conectar Claude Desktop** y pulsa **Conectar Claude Desktop**.
4. Abre Claude Desktop. Ya está.

El botón crea una contraseña de aplicación para tu usuario (y sustituye la anterior si la había) y añade el servidor `wp-agent-bridge` al archivo de configuración de Claude Desktop. No toca nada más de ese archivo y deja una copia `.bak`. Encuentra el archivo tanto en la versión de la Microsoft Store (`%LOCALAPPDATA%\Claude-Data\claude_…\`) como en la del instalador clásico (`%APPDATA%\Claude\`). Si no puede escribirlo, te muestra el JSON para copiarlo a mano. El panel indica si Claude Desktop ya está conectado.

Si prefieres hacerlo a mano, crea la contraseña en **Usuarios → Perfil → Contraseñas de aplicación** y usa esta plantilla:

```json
{
  "mcpServers": {
    "wp-agent-bridge": {
      "command": "npx",
      "args": ["-y", "@automattic/mcp-wordpress-remote@latest"],
      "env": {
        "WP_API_URL": "https://hubmdp.local/wp-json/wpab/mcp",
        "WP_API_USERNAME": "TU_USUARIO_ADMIN_DEL_HUB",
        "WP_API_PASSWORD": "xxxx xxxx xxxx xxxx xxxx xxxx",
        "OAUTH_ENABLED": "false",
        "WP_API_TIMEOUT_MS": "600000",
        "NODE_TLS_REJECT_UNAUTHORIZED": "0"
      }
    }
  }
}
```

- `WP_API_TIMEOUT_MS` sube el tiempo de espera a 10 minutos para que las actualizaciones no se corten.
- `NODE_TLS_REJECT_UNAUTHORIZED=0` hace falta porque Node no confía en el certificado de Local. Solo afecta a este proceso, que únicamente habla con tu hub local. Si prefieres no usarlo, pon en su lugar `"NODE_EXTRA_CA_CERTS": "ruta\\al\\certificado-de-hubmdp.local.crt"`.

### Opción B: STDIO con WP-CLI (`wp mcp-adapter serve`)

Claude Desktop lanza WP-CLI directamente, sin HTTP. En Windows con Local tienes que usar el PHP de Local y que WP-CLI pueda conectar con el MySQL del sitio, que solo está disponible mientras el sitio está arrancado en Local. Las rutas de ejemplo dependen de tu instalación:

```json
{
  "mcpServers": {
    "wp-agent-bridge": {
      "command": "C:\\ruta\\a\\php.exe",
      "args": [
        "C:\\ruta\\a\\wp-cli.phar",
        "--path=C:\\Users\\Pablo\\Local Sites\\hubmdp\\app\\public",
        "mcp-adapter",
        "serve",
        "--server=wpab-hub",
        "--user=TU_USUARIO_ADMIN_DEL_HUB"
      ]
    }
  }
}
```

Para probarlo antes desde **Open site shell** en Local:

```
echo '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}' | wp mcp-adapter serve --server=wpab-hub --user=TU_USUARIO
```

## 4. Probarlo en local

wp-env necesita Docker, así que la guía usa Local:

1. Crea dos sitios en Local: `hubmdp` (hub) y `cliente-prueba` (sitio). En los dos, activa **SSL → Trust**.
2. En `cliente-prueba`: activa el plugin, elige un administrador y genera el token.
3. En `hubmdp`: modo HUB, MCP Adapter activo, da de alta `https://cliente-prueba.local` con el token y pulsa **Probar conexión**. Debe mostrar la versión de WordPress y PHP. Con webs `*.local` o `*.test` el hub no verifica el certificado, porque los de Local no son de confianza para PHP.
4. Conecta Claude Desktop (apartado 3) y pídele: «Lista mis webs», «¿Qué actualizaciones tiene cliente-prueba?».
5. Autocomprobación sin WordPress (token, cifrado, rutas FTP y lotes):
   ```
   php -d extension=sodium -d extension=mbstring tests/selfcheck.php
   ```

Si una web de pruebas no tiene HTTPS, puedes añadir `define( 'WPAB_ALLOW_HTTP', true );` en su `wp-config.php`. **Solo funciona** si `WP_ENVIRONMENT_TYPE` es `local`.

## 5. Publicar una nueva versión

1. Sube la versión en `wp-agent-bridge.php`, en la cabecera `Version:` y en la constante `WPAB_VERSION`. Las dos deben coincidir.
2. Haz commit y push a `main`.
3. Crea el tag y súbelo:
   ```
   git tag v0.2.0
   git push origin v0.2.0
   ```
4. La GitHub Action **Release** comprueba que la versión coincide con el tag, crea `wp-agent-bridge.zip` (sin `docs/` ni `tests/`) y lo adjunta a la release.
5. Las webs ven la actualización en **Escritorio → Actualizaciones**, gracias a Plugin Update Checker. Y desde Claude, con `wpab/update`.

## Fuera de la v1

- Editar maquetación de Elementor (`_elementor_data` y regenerar CSS).
- Copias de seguridad automáticas antes de actualizar.
- Claves SSH para SFTP (de momento, solo contraseña).

## Librerías incluidas

- [Plugin Update Checker](https://github.com/YahnisElsts/plugin-update-checker) 5.x (MIT)
- [phpseclib](https://github.com/phpseclib/phpseclib) 3.0.59 (MIT), para SFTP
- [paragonie/constant_time_encoding](https://github.com/paragonie/constant_time_encoding) 3.1.5 (MIT)
