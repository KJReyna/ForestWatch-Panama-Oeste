# ForestWatch Panamá en XAMPP

Esta carpeta funciona con Apache y PHP de XAMPP. No necesita Node.

## Instalar

1. Copia esta carpeta completa a `C:\xampp\htdocs\forestwatch`.
2. Abre el Panel de Control de XAMPP.
3. Inicia **Apache**.
4. Abre <http://localhost/forestwatch/>.

También puedes copiar solo el contenido de esta carpeta a `htdocs\forestwatch`.

## Usuarios

| Usuario | Contraseña | Rol |
| --- | --- | --- |
| admin | admin | administrador |
| usuario | usuario | usuario |

También puedes crear una cuenta nueva desde la pantalla de login.

## Base de datos

Archivo: `api/data/forestwatch.db`.

Para empezar de cero:

1. Detén Apache.
2. Borra `api/data/forestwatch.db` y los archivos `forestwatch.db-wal` y `forestwatch.db-shm`.
3. Inicia Apache otra vez.

La carpeta `api/data` está protegida por `.htaccess`.

## Requisitos

- PHP 8 o superior.
- Extensión `pdo_sqlite`.
- Apache con `mod_rewrite`.

XAMPP normalmente ya trae todo. Si aparece un error de SQLite, abre
`C:\xampp\php\php.ini`, activa `extension=pdo_sqlite` y reinicia Apache.

## Verificación real de NDVI

Sin credenciales, el reporte ciudadano queda pendiente y no se crea una alerta automática. La app no usa datos simulados.

Para usar Sentinel Hub, agrega estas variables al entorno de Apache o al
`.htaccess` del proyecto:

```apache
SetEnv VERIFY_PROVIDER auto
SetEnv SENTINEL_HUB_CLIENT_ID tu_id
SetEnv SENTINEL_HUB_CLIENT_SECRET tu_secreto
SetEnv SENTINEL_HUB_BASE https://services.sentinel-hub.com
```

No subas secretos a Git.

## Análisis real de Valle Hermoso

Desde la raíz del proyecto, ejecuta:

```bash
python analysis/analyze_valle_hermoso.py
```

El script descarga Sentinel-2 L2A desde Earth Search, calcula el NDVI de dos
periodos, genera las imágenes de comparación y actualiza la base SQLite con las
alertas reales. No requiere credenciales.

## Si no responde la API

Comprueba que `mod_rewrite` esté activo en Apache y que el archivo
`.htaccess` esté en la carpeta `forestwatch`.

Para una prueba rápida sin Apache:

```bash
C:\xampp\php\php.exe -S 127.0.0.1:8010 -t xampp\forestwatch xampp\forestwatch\router.php
```

Luego abre <http://127.0.0.1:8010/>.
