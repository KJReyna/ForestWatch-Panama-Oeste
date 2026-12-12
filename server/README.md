# ForestWatch Panamá — servidor

Servidor Node.js sin dependencias externas. Usa SQLite integrado en Node 24.

## Arrancar

```bash
node server/index.js
```

Abrir <http://127.0.0.1:8000/>.

También puedes usar:

```bash
npm start
```

## Usuarios iniciales

| Usuario | Contraseña | Rol |
| --- | --- | --- |
| admin | admin | administrador |
| usuario | usuario | usuario |

Cambia estas contraseñas antes de publicar la app.

## Base de datos

Archivo: `server/data/forestwatch.db`.

Para empezar de cero:

1. Detén el servidor.
2. Borra `server/data/forestwatch.db*`.
3. Arranca otra vez. Se crean los usuarios de prueba. No se cargan alertas de ejemplo.

La carpeta `server/data/` está en `.gitignore`.

## Verificación real de NDVI

Sin credenciales, el reporte ciudadano queda pendiente y no se crea una alerta
automática. No se usan datos simulados. Para usar Sentinel-2:

1. Copia `.env.example` como `.env`.
2. Escribe `SENTINEL_HUB_CLIENT_ID` y `SENTINEL_HUB_CLIENT_SECRET`.
3. Deja `VERIFY_PROVIDER=auto` o pon `sentinelhub`.
4. Arranca el servidor con las variables cargadas.

El servidor pide dos ventanas de 90 días: el último trimestre y el mismo
trimestre del año anterior. Si Sentinel Hub falla, el reporte queda pendiente.

## Seguridad incluida

- Contraseñas con `scrypt` y sal única.
- Sesiones con cookie `HttpOnly` y `SameSite=Strict`.
- Límite de intentos de login y de reportes.
- Validación de distrito, coordenadas, texto y tamaño de foto.
- Rechazo de peticiones de otro origen.
- Cabeceras `X-Content-Type-Options`, `X-Frame-Options` y `Referrer-Policy`.
- Roles `admin` y `user`; el administrador modera reportes y alertas.

## Pendiente para producción

- HTTPS y `NODE_ENV=production` para cookie `Secure`.
- Cambiar contraseñas iniciales y definir política de respaldo.
- Revisar límites de subida y almacenamiento de fotos.
- Probar Sentinel Hub con credenciales reales.
- Auditoría de accesibilidad con lector de pantalla y teléfonos reales.
