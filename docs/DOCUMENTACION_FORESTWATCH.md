# ForestWatch Panamá — Documento de funcionamiento

**Versión:** 12 de diciembre de 2026  
**Ámbito del proyecto:** Panamá Oeste  
**Cobertura real actual:** 14 zonas de Panamá Oeste: Valle Hermoso (barriada de Arraiján), La Chorrera, Capira, Chame, San Carlos, Veracruz, Vacamonte, Burunga, Santa Clara, Vista Alegre, El Coco, La Trinidad, Bejuco y Coronado  
**URL local:** http://localhost/forestwatch/  
**Estado:** piloto funcional con datos reales de Sentinel-2

---

## 1. Resumen

ForestWatch Panamá es una aplicación web para vigilar la cobertura vegetal en Panamá Oeste con imágenes del satélite Sentinel-2. La app permite ver un panel de control, un mapa de alertas, una comparación temporal, un informe técnico, reportes ciudadanos, puntos y un panel de administración.

La app no usa alertas de ejemplo ni cifras inventadas. El análisis real disponible hoy cubre **14 zonas de Panamá Oeste**:

- Área analizada: **12.492,12 ha** (14 ventanas de 3 km × 3 km; algunas se solapan de forma parcial, por lo que la suma no es el área única del territorio).
- Periodos comparados: temporadas secas de **2023** y **2025**.
- Escenas: **5 antes / 5 después por zona**.
- Alertas: **146 celdas de 400 m**.
- Pérdida detectada: **52,69 ha** (1,18 % del área total).
- NDVI medio por zona: el detalle está en la tabla.
- Última escena usada: **2025-04-18**.

| Zona | Distrito | Área (ha) | Pérdida (ha) | Alertas | NDVI antes → después | Última escena |
|---|---|---:|---:|---:|---|---|
| Bejuco | Chame | 891,02 | 7,07 | 4 | 0,733 → 0,733 | 2025-04-18 |
| Burunga | Arraiján | 894,00 | 0,00 | 0 | 0,484 → 0,524 | 2025-03-31 |
| Capira | Capira | 891,02 | 15,45 | 8 | 0,690 → 0,696 | 2025-04-18 |
| Chame | Chame | 891,02 | 0,00 | 0 | 0,751 → 0,795 | 2025-03-19 |
| Coronado | Chame | 891,02 | 64,50 | 28 | 0,546 → 0,535 | 2025-04-18 |
| El Coco | La Chorrera | 894,00 | 55,49 | 23 | 0,478 → 0,466 | 2025-04-18 |
| La Chorrera | La Chorrera | 894,00 | 1,02 | 1 | 0,321 → 0,363 | 2025-04-18 |
| La Trinidad | Capira | 891,02 | 32,45 | 7 | 0,622 → 0,669 | 2025-04-18 |
| San Carlos | San Carlos | 891,02 | 9,93 | 5 | 0,676 → 0,687 | 2025-03-31 |
| Santa Clara | Arraiján | 894,00 | 12,79 | 5 | 0,757 → 0,775 | 2025-03-31 |
| Vacamonte | Arraiján | 894,00 | 20,16 | 12 | 0,719 → 0,709 | 2025-03-04 |
| Valle Hermoso (barriada) | Arraiján | 891,00 | 26,29 | 13 | 0,416 → 0,419 | 2025-03-31 |
| Veracruz | Arraiján | 894,00 | 9,70 | 6 | 0,652 → 0,685 | 2025-03-31 |
| Vista Alegre | Arraiján | 891,00 | 80,80 | 34 | 0,541 → 0,521 | 2025-04-18 |
| **Total** | — | **12.492,12** | **335,65** | **146** | — | **2025-04-18** |

La app suma las 14 zonas. Otras zonas de Panamá Oeste aún no tienen análisis Sentinel-2 y no se muestran con cifras. La confianza promedio de las 146 alertas es **61 %**. El resto de este documento usa Valle Hermoso como ejemplo detallado, porque fue el primer análisis. Valle Hermoso es una barriada del distrito de Arraiján, no un distrito.

---

## 2. Alcance y estado real

| Tema | Estado actual |
|---|---|
| Región objetivo | Panamá Oeste |
| Zonas con análisis real | 14 zonas: Valle Hermoso, La Chorrera, Capira, Chame, San Carlos, Veracruz, Vacamonte, Burunga, Santa Clara, Vista Alegre, El Coco, La Trinidad, Bejuco y Coronado |
| Área total analizada | 12.492,12 ha (suma de ventanas; hay solapes parciales) |
| Pérdida total detectada | 52,69 ha |
| Alertas reales | 146 |
| Distritos sin análisis | Resto de Arraiján y otros distritos de Panamá Oeste |
| Datos de ejemplo | Eliminados |
| Alertas simuladas | Eliminadas |
| Verificación ciudadana simulada | Eliminada |
| Modelo de Machine Learning | No entrenado todavía |

La app muestra una nota de cobertura:

> Cobertura real actual: 14 zonas de Panamá Oeste con análisis Sentinel-2. Otras zonas aún no tienen análisis Sentinel-2.

Esto evita que el usuario confunda el alcance del proyecto con la cobertura real disponible.

---

## 3. Arquitectura

| Capa | Tecnología | Ubicación |
|---|---|---|
| Interfaz | HTML, CSS y JavaScript | `forestwatch/index.html` |
| Mapa | Leaflet + imágenes de Esri/OpenStreetMap | Navegador |
| Backend principal | PHP 8.2 + SQLite | `xampp/forestwatch/api/` |
| Servidor local | XAMPP / Apache | `http://localhost/forestwatch/` |
| Backend alternativo | Node.js 24 + SQLite | `server/` |
| Análisis satelital | Python 3 + numpy + rasterio + requests | `analysis/analyze_valle_hermoso.py` |
| Base de datos | SQLite | `C:\xampp\htdocs\forestwatch\api\data\forestwatch.db` |
| Imágenes NDVI | PNG generados por Python | `forestwatch/analysis/` |

La versión principal es la de XAMPP/PHP. La versión Node existe como alternativa, pero no es la que se está usando en `http://localhost/forestwatch/`.

El frontend sigue el estilo de una plantilla de panel oscuro de TemplateMonster, **Descubrir – Bootstrap 5 Dark Admin (#395063)**: barra lateral oscura, tarjetas KPI, gráficos de barras y tablas. Es una plantilla de pago (23 €), por lo que no se descargó. El diseño se recreó con CSS propio, sin copiar su código. La app se mantiene en un solo archivo (`forestwatch/index.html`) y conserva todos los IDs y datos reales.

---

## 4. Fuente de datos

### 4.1 Satélite

- **Sentinel-2 L2A**.
- Bandas usadas: **B04 (rojo)** y **B08 (infrarrojo cercano)**, a 10 m.
- Máscara de nubes: **SCL** (Scene Classification Layer), a 20 m. Se remuestrea a 10 m.
- Proveedor: **Earth Search de Element 84**, sobre **AWS Open Data**.
- No requiere credenciales ni pago.

### 4.2 Periodos

| Periodo | Fechas |
|---|---|
| Antes | 2023-01-01 a 2023-04-30 |
| Después | 2025-01-01 a 2025-04-30 |

Se usan temporadas secas para reducir nubes y comparar condiciones parecidas.

### 4.3 Selección de escenas

El script busca escenas Sentinel-2 L2A sobre el área. Luego:

1. Filtra la cuadrícula **17PPK** para que todos los píxeles estén alineados.
2. Lee la capa SCL de cada escena.
3. Calcula qué porcentaje del área está despejado.
4. Descarta escenas con menos de **50 % de área despejada**.
5. Ordena por área despejada y usa las **5 mejores** de cada periodo.

No se usa el porcentaje de nubes de toda la escena como único criterio. Una escena puede tener 5 % de nubes en total y estar completamente nublada sobre Valle Hermoso. Por eso se evalúa el área de estudio.

---

## 5. Flujo del análisis

1. El script consulta el catálogo STAC de Earth Search.
2. Descarga solo la ventana del área de estudio de los COG (Cloud Optimized GeoTIFF). No descarga la escena completa.
3. Lee rojo, infrarrojo cercano y SCL.
4. Remuestrea SCL a 10 m con vecino más cercano.
5. Enmascara nubes, sombras, agua y píxeles sin dato.
6. Calcula el NDVI de cada escena:

   \[
   NDVI = \frac{NIR - RED}{NIR + RED}
   \]

7. Combina las 5 escenas de cada periodo con la **mediana** por píxel. La mediana reduce el efecto de una escena con nubes o sombras.
8. Divide el área en celdas de **400 m × 400 m**.
9. En cada celda busca píxeles con pérdida:
   - NDVI antes ≥ 0,35 (vegetación).
   - Caída de NDVI ≥ 0,15.
   - Píxel válido (sin nube, sombra, agua o sin dato).
10. Calcula la superficie de pérdida:

    \[
    \text{hectáreas} = \text{píxeles con pérdida} \times 0,01
    \]

    Cada píxel de 10 m × 10 m mide 100 m² = 0,01 ha.
11. Calcula la confianza y el nivel de cada celda.
12. Guarda un JSON, un CSV, tres imágenes PNG y actualiza SQLite.
13. La interfaz lee todo desde `GET /api/bootstrap`.

---

## 6. NDVI, celdas y superficie

### 6.1 NDVI

El NDVI mide la salud de la vegetación. Sus valores van de -1 a 1.

| Valor | Interpretación general |
|---|---|
| Alto (0,6 a 0,9) | Vegetación densa y sana |
| Medio (0,3 a 0,6) | Vegetación moderada o cultivo |
| Bajo (0 a 0,3) | Suelo desnudo, construcción o vegetación seca |
| Negativo | Agua, sombra o superficies sin vegetación |

Una caída de NDVI indica menos vegetación o vegetación más seca. **No prueba por sí sola deforestación.** También puede ser cosecha, incendio, sequía, construcción o estacionalidad.

### 6.2 Celdas de 400 m

El mapa no muestra píxeles sueltos. Muestra celdas de 400 m × 400 m:

- 40 × 40 píxeles de 10 m.
- 1.600 píxeles por celda.
- 16 ha por celda completa.

La superficie de la alerta **no es el área total del cuadro**. Es solo la suma de los píxeles con pérdida dentro de la celda.

Ejemplo:

- Una celda tiene 337 píxeles con pérdida.
- 337 × 0,01 ha = **3,37 ha**.
- El cuadro del mapa mide 16 ha, pero la alerta indica 3,37 ha de pérdida dentro del cuadro.

### 6.3 Área analizada (ejemplo: Valle Hermoso)

El detalle de esta sección usa Valle Hermoso como ejemplo. Las otras cuatro zonas tienen su propio JSON y su propia fila en la tabla del resumen.

- Área: 3 km × 3 km = 9 km² = **900 ha**.
- Área efectiva calculada con la ventana de píxeles: **891 ha**.
- Pérdida detectada: **26,29 ha**.
- Porcentaje: 26,29 / 891 = **2,95 %**.

### 6.4 Resultado general

En Valle Hermoso, el NDVI medio del área completa pasó de **0,416** a **0,419**. Es una subida pequeña. Esto significa que **no hubo una pérdida generalizada** en los 891 ha. Las 13 alertas son pérdidas localizadas en celdas concretas. En las otras zonas también subió el NDVI medio; las alertas son pérdidas locales dentro de cada celda.

---

## 7. Confianza y niveles

Esta es la parte que más se confunde. La app muestra dos cosas diferentes:

1. **Confianza:** un porcentaje (por ejemplo, 61 %).
2. **Nivel:** alta, media o baja.

No son lo mismo.

### 7.1 Qué mide la confianza

La confianza mide **la fuerza de la caída de NDVI dentro de una celda**. No mide la probabilidad de que haya deforestación. No es una probabilidad de un modelo entrenado.

Fórmula:

\[
\text{confianza} = 0{,}5 + 1{,}5 \times \text{caída media de NDVI}
\]

El resultado se limita entre **0,55** y **0,95**.

La **caída media de NDVI** es:

\[
\text{caída media} = \text{promedio de } (NDVI_{antes} - NDVI_{después})
\]

Se calcula con **todos los píxeles válidos de la celda**, no solo con los píxeles que superan el umbral de pérdida. Se excluyen nubes, sombras, agua y píxeles sin dato. Por eso una pérdida pequeña dentro de una celda grande puede dar confianza baja.

### 7.2 Ejemplo paso a paso

Supongamos una celda de 400 m:

- NDVI antes: **0,60**.
- NDVI después: **0,45**.
- Caída: 0,60 - 0,45 = **0,15**.

Aplicamos la fórmula:

\[
0{,}5 + 1{,}5 \times 0{,}15 = 0{,}725
\]

La confianza es **72,5 %**.

Si la caída fuera 0,05:

\[
0{,}5 + 1{,}5 \times 0{,}05 = 0{,}575
\]

La confianza sería **57,5 %**.

Si la caída fuera 0,20:

\[
0{,}5 + 1{,}5 \times 0{,}20 = 0{,}80
\]

La confianza sería **80 %**.

Caso real de pérdida localizada, **FW-VH008**:

- La celda tiene **1,15 ha** de pérdida detectada, dentro de un cuadro de 16 ha.
- El NDVI medio de **toda la celda** pasó de **0,75** a **0,74**.
- La caída media de la celda es **0,013**.
- Confianza: 0,5 + 1,5 × 0,013 = **0,52**, limitada a **55 %**.
- Nivel: **Baja**, porque el área es menor a 2 ha.

La pérdida está en una parte pequeña de la celda. El resto de la celda tuvo poco cambio o subió. Por eso el promedio de la celda cae poco y la confianza es baja. Si se calculara solo con los píxeles de pérdida, la caída sería ≥ 0,15; pero la app usa **toda la celda** para la confianza. Esto explica por qué una alerta pequeña puede tener 55 % y no 70 %.

### 7.3 Qué mide el nivel

El nivel indica **prioridad de revisión**. Combina el área de pérdida y la caída media.

| Nivel | Regla |
|---|---|
| Alta | Área ≥ 5 ha **o** caída media ≥ 0,25 |
| Media | Área ≥ 2 ha **o** caída media ≥ 0,15 |
| Baja | No cumple las reglas anteriores |

La confianza solo usa la caída. El nivel usa área y caída. Por eso dos celdas pueden tener una confianza parecida y un nivel distinto.

Ejemplo real:

| Alerta | Área | Caída | Confianza | Nivel | Explicación |
|---|---:|---:|---:|---|---|
| FW-VH001 | 1,86 ha | 0,075 | 61 % | Baja | Área menor a 2 ha |
| FW-VH002 | 3,37 ha | 0,077 | 62 % | Media | Área mayor o igual a 2 ha |

La confianza es casi igual. La diferencia de nivel viene del área.

### 7.4 Por qué no es una probabilidad

Un 60 % de confianza **no significa** “60 % de probabilidad de deforestación”. Significa que la caída de NDVI es moderada.

Para obtener una probabilidad real haría falta:

- Un modelo entrenado.
- Datos etiquetados y verificados.
- Una calibración con casos reales.
- Validación en campo.

Eso todavía no existe. La app lo dice claramente: **no se ha entrenado un modelo de Machine Learning**.

### 7.5 Valores actuales de las 13 alertas (Valle Hermoso)

| ID | Área (ha) | NDVI antes | NDVI después | Caída media | Confianza | Nivel | Píxeles válidos |
|---|---:|---:|---:|---:|---:|---|---:|
| FW-VH001 | 1,86 | 0,57 | 0,50 | 0,075 | 61 % | Baja | 51 % |
| FW-VH002 | 3,37 | 0,65 | 0,57 | 0,077 | 62 % | Media | 84 % |
| FW-VH003 | 2,64 | 0,53 | 0,45 | 0,077 | 62 % | Media | 61 % |
| FW-VH004 | 2,04 | 0,48 | 0,41 | 0,074 | 61 % | Media | 59 % |
| FW-VH005 | 1,18 | 0,62 | 0,58 | 0,042 | 56 % | Baja | 58 % |
| FW-VH006 | 4,39 | 0,65 | 0,55 | 0,094 | 64 % | Media | 99 % |
| FW-VH007 | 2,69 | 0,67 | 0,58 | 0,094 | 64 % | Media | 66 % |
| FW-VH008 | 1,15 | 0,75 | 0,74 | 0,013 | 55 % | Baja | 77 % |
| FW-VH009 | 2,10 | 0,50 | 0,44 | 0,057 | 59 % | Media | 67 % |
| FW-VH010 | 1,23 | 0,47 | 0,46 | 0,014 | 55 % | Baja | 89 % |
| FW-VH011 | 1,08 | 0,58 | 0,53 | 0,050 | 57 % | Baja | 84 % |
| FW-VH012 | 1,48 | 0,65 | 0,59 | 0,063 | 59 % | Baja | 89 % |
| FW-VH013 | 1,08 | 0,41 | 0,36 | 0,050 | 57 % | Baja | 67 % |

El promedio de confianza de estas 13 alertas es **59 %**. Es el promedio de las alertas, no del área completa. El área completa tuvo un cambio medio de **+0,006**, es decir, una subida pequeña.

### 7.6 Reglas de validez

Una celda solo se convierte en alerta si cumple:

- Área de pérdida ≥ **1 ha**.
- Píxeles válidos ≥ **20 %** de la celda.
- NDVI antes ≥ **0,35** en los píxeles de pérdida.
- Caída ≥ **0,15** en los píxeles de pérdida.

Si una celda tiene muchas nubes, no se usa. Si tiene poca vegetación antes, no se marca como pérdida de bosque.

---

## 8. Base de datos

La base SQLite contiene estas tablas:

| Tabla | Función |
|---|---|
| `users` | Usuarios, rol, puntos y contraseña cifrada |
| `alerts` | Alertas reales y alertas creadas por reportes ciudadanos |
| `analysis_runs` | Metadatos de cada análisis satelital |
| `reports` | Reportes ciudadanos con evidencia |
| `report_confirmations` | Confirmaciones de la comunidad |
| `notifications` | Notificaciones internas |
| `audit` | Registro de acciones |

### 8.1 `analysis_runs`

Guarda:

- Lugar y distrito.
- BBox del área.
- Área analizada y pérdida total.
- Periodos antes y después.
- Número de escenas.
- NDVI medio antes y después.
- Cambio medio.
- Método y fuente.
- Fecha y fecha de creación.

### 8.2 `alerts`

Guarda:

- ID, distrito, lugar.
- Área de pérdida.
- Confianza y nivel.
- Estado.
- Fecha.
- Latitud, longitud y coordenadas del polígono.
- `report_id` si viene de un reporte ciudadano.
- Fuente, método, periodo, NDVI antes/después y escenas.

### 8.3 Actualización

El script de análisis:

1. Borra las alertas de análisis anteriores **de la misma zona** (`report_id IS NULL AND place = ? AND district = ?`).
2. Conserva las alertas de reportes ciudadanos y las de otras zonas.
3. Inserta las alertas nuevas de la zona.
4. Inserta un registro en `analysis_runs` con su `slug`.
5. Borra notificaciones y auditoría con “datos de ejemplo”.
6. Inserta una notificación y una auditoría del análisis real.

No borra usuarios, reportes ciudadanos ni confirmaciones.

---

## 9. API

| Método | Ruta | Función |
|---|---|---|
| GET | `/api/health` | Comprobar que el servidor responde |
| POST | `/api/auth/login` | Iniciar sesión |
| POST | `/api/auth/register` | Crear cuenta |
| GET | `/api/bootstrap` | Cargar usuario, alertas, análisis, reportes, notificaciones y auditoría |
| POST | `/api/reports` | Crear reporte ciudadano |
| POST | `/api/reports/{id}/confirm` | Confirmar reporte de otro usuario |
| PATCH | `/api/reports/{id}` | Verificar o rechazar reporte (admin) |
| PATCH | `/api/alerts/{id}` | Cambiar estado de alerta (admin) |
| POST | `/api/rewards/redeem` | Canjear puntos |

La API usa sesión con cookie. Las rutas de administración exigen rol `admin`.

---

## 10. Funcionalidades de la app

### 10.1 Inicio de sesión y registro

- Usuario y contraseña.
- Registro con usuario, correo y contraseña de mínimo 8 caracteres.
- Usuarios de prueba:
  - `admin / admin` (administrador)
  - `usuario / usuario` (usuario normal)
- En producción se deben cambiar estas contraseñas.

### 10.2 Dashboard

Muestra:

- **Área analizada:** 12.492,12 ha (suma de las 14 ventanas).
- **Alertas activas:** 146.
- **Pérdida detectada:** 52,7 ha.
- **Índice de confianza promedio:** 59 %, promedio de las alertas, no del área completa.
- Nota de cobertura real: 14 zonas de Panamá Oeste; otras zonas no tienen análisis.
- Distribución por distrito: Arraiján, La Chorrera, Capira, Chame y San Carlos.
- Niveles de confianza: 0 altas, 11 medias, 16 bajas.
- Alertas recientes.
- Notificaciones.

### 10.3 Mapa

- Mapa satelital y mapa de calles.
- Capa «Distritos y corregimientos»: límites oficiales de los 5 distritos y 54 corregimientos de Panamá Oeste (geoBoundaries ADM2/ADM3 simplificados, CC BY 4.0; archivo `data/panama_limites.geojson`).
- Lugares con nombre de OpenStreetMap para el detalle fino de calles y barrios.
- El «lugar detectado» de un reporte usa primero el límite oficial que contiene el punto y después el lugar conocido más cercano; si no calza, muestra solo el distrito. Nunca inventa un lugar.
- Buscador de lugares con Nominatim.
- Polígonos de alertas, coloreados por nivel.
- Rectángulos discontinuos de las 5 áreas analizadas.
- Leyenda: alta, media, baja y área analizada.
- Al hacer clic en un polígono se muestra:
  - Distrito, lugar y sector.
  - Superficie de pérdida.
  - Confianza.
  - Fecha.
  - Fuente, método y periodo.
  - NDVI antes y después.
  - Escenas usadas.
  - Centroide.
- Nota: cada cuadro es una celda de 400 m; el área de la alerta es la pérdida dentro de la celda.

### 10.4 Alertas

- Tabla con ID, distrito, lugar, sector, superficie, confianza, nivel y fecha.
- **Buscador** por ID, distrito, lugar, sector o barriada. No distingue mayúsculas ni tildes.
- **Filtros** por nivel y distrito, con botón **Limpiar**.
- Contador **X de Y alertas** para saber cuántas coinciden.
- Sugerencias de lugares y sectores mientras se escribe.
- El **sector** es el corregimiento que contiene el centroide de la alerta, según el polígono ADM3 de geoBoundaries (CC BY 4.0).
- Detalle seleccionado.
- Notas metodológicas:
  - Una caída de NDVI no prueba deforestación.
  - Se necesita verificación adicional.
  - Resolución de 10 m.
  - Celdas de 400 m.
  - Fórmula de confianza y reglas de nivel.
- Los administradores pueden cambiar el estado:
  - Pendiente.
  - En revisión.
  - Resuelta.
  - Falsa alarma.

### 10.5 Comparación temporal

- Selector de zona para comparar las 14 zonas analizadas. Cada zona nueva entra sola en la lista.
- Imagen NDVI real de 2023.
- Imagen NDVI real de 2025.
- Botón «Vista real»: imagen de colores reales (rojo, verde, azul) de 2023 y 2025, con casas y calles visibles.
- Botón «NDVI»: imagen de vegetación (rojo a verde según vigor).
- Periodo, número de escenas, NDVI medio y fuente.
- Barra de cambio: porcentaje del área analizada con pérdida.
- Diferencia media de NDVI del área completa.

Las imágenes se generan con los datos reales, no son degradados decorativos.

### 10.6 Reporte

- Área de estudio dinámica.
- Fuente: Sentinel-2 L2A, Earth Search / AWS Open Data.
- Método: mediana NDVI, máscara SCL, umbral 0,15, celdas de 400 m.
- Aclaración: no se ha entrenado un modelo de Machine Learning.
- Fórmula de confianza.
- Resultados: 891 ha, 13 alertas, 26,3 ha, NDVI 0,416 → 0,419.
- Limitaciones.
- Exportar CSV real con las alertas.
- Exportar PDF con la impresión del navegador.

### 10.7 Reportes ciudadanos

- Formulario con distrito, lugar, latitud, longitud, descripción y foto opcional.
- Mapa para elegir la ubicación.
- Búsqueda de lugares.
- Verificación automática:
  - Con credenciales de Sentinel Hub: consulta NDVI de dos ventanas de 90 días.
  - Sin credenciales: el reporte queda **pendiente**. No se inventan NDVI, no se crea alerta y no se dan puntos.
- Confirmación comunitaria: dos usuarios pueden confirmar un reporte y pasa a verificado.
- Administración: verificar o rechazar manualmente.

### 10.8 Cuenta y puntos

- Puntos actuales.
- Niveles:
  - Novato: 0 puntos.
  - Guardián: 50 puntos.
  - Protector: 150 puntos.
- Reportes verificados y área reportada.
- Botón para activar notificaciones del navegador.
- Canje de recompensas:
  - Certificado digital: 20 puntos.
  - Plantación de un árbol: 50 puntos.
  - Cupón de vivero: 30 puntos.

Los puntos se descuentan al canjear. La entrega física de árboles o cupones no está integrada; es un paso externo.

### 10.9 Administración

- Lista de reportes ciudadanos.
- Verificar o rechazar reportes.
- Cambiar estado de alertas.
- Resumen de reportes y usuarios.
- Resumen por distrito con reportes y área verificada.
- Auditoría de acciones.
- La app no envía datos a sistemas externos: todo queda en la base local.

---

## 11. Roles y seguridad

### 11.1 Roles

| Rol | Permisos |
|---|---|
| `user` | Ver dashboard, mapa, alertas, comparación, reporte, crear reportes, confirmar reportes, cuenta y puntos |
| `admin` | Todo lo anterior + administración de reportes, alertas y auditoría |

### 11.2 Seguridad

- Contraseñas cifradas con `password_hash` en PHP y `scrypt` en Node.
- Sesiones con cookie `HttpOnly` y `SameSite=Strict`.
- Validación de origen para escrituras.
- Límite de intentos de login: 12 por minuto.
- Límite de registro: 5 por hora.
- Límite de reportes: 20 por hora por usuario.
- Validación de distrito, coordenadas, texto y tamaño de foto.
- La foto debe ser PNG, JPG o WebP y pesar menos de 2 MB.

Para producción:

- Cambiar usuarios y contraseñas de prueba.
- Usar HTTPS.
- Revisar los límites.
- No subir secretos a Git.

---

## 12. Reportes ciudadanos y verificación

### 12.1 Con credenciales de Sentinel Hub

Si existen `SENTINEL_HUB_CLIENT_ID` y `SENTINEL_HUB_CLIENT_SECRET`:

1. El servidor pide NDVI de dos ventanas de 90 días.
2. Compara el trimestre actual con el mismo trimestre del año anterior.
3. Si la caída es ≥ 0,08, el reporte se verifica.
4. Se crea una alerta y se dan puntos.

### 12.2 Sin credenciales

Si no hay credenciales:

- El reporte queda en estado **pendiente**.
- No se inventan NDVI.
- No se crea alerta.
- No se dan puntos.
- El usuario ve un mensaje claro.

La app no usa un modo simulado.

### 12.3 Confirmación comunitaria

- Un usuario no puede confirmar su propio reporte.
- Dos confirmaciones cambian el estado a **verificado**.
- La confirmación comunitaria no suma puntos en el código actual.
- Un administrador puede verificar o rechazar manualmente.

### 12.4 Diferencia con el análisis de Valle Hermoso

El análisis de Valle Hermoso usa **Earth Search**, no Sentinel Hub. La verificación de reportes ciudadanos usa Sentinel Hub solo si hay credenciales. Son dos caminos distintos. Una mejora futura es usar Earth Search también para los reportes ciudadanos.

---

## 13. Puntos y recompensas

### 13.1 Cómo se ganan puntos

Solo un reporte ciudadano **verificado** da puntos:

\[
\text{puntos} = \min(150, \max(10, \text{redondear}(\text{área} \times 10)))
\]

Ejemplos:

- 1,0 ha → 10 puntos.
- 3,0 ha → 30 puntos.
- 15,0 ha → 150 puntos.
- 20,0 ha → 150 puntos (límite).

Un reporte pendiente o rechazado no da puntos.

### 13.2 Niveles

| Nivel | Puntos |
|---|---:|
| Novato | 0 |
| Guardián | 50 |
| Protector | 150 |

### 13.3 Recompensas

| Recompensa | Costo |
|---|---:|
| Certificado digital | 20 puntos |
| Plantación de un árbol | 50 puntos |
| Cupón de vivero | 30 puntos |

El canje descuenta los puntos. La entrega no está automatizada.

---

## 14. Cómo ejecutar

### 14.1 XAMPP

1. Abrir el Panel de Control de XAMPP.
2. Iniciar **Apache**.
3. Abrir `http://localhost/forestwatch/`.
4. Iniciar sesión con `admin / admin` o `usuario / usuario`.

La base de datos está en:

```
C:\xampp\htdocs\forestwatch\api\data\forestwatch.db
```

### 14.2 Análisis real

Desde la raíz del proyecto:

```bash
python analysis/analyze_valle_hermoso.py
```

El script:

- Busca escenas Sentinel-2.
- Calcula NDVI.
- Genera las imágenes.
- Actualiza la base SQLite.
- Inserta las alertas y el registro de análisis.

No requiere credenciales.

### 14.3 Servidor Node alternativo

```bash
npm start
```

Abre `http://localhost:8000`. No es la versión principal.

### 14.4 Variables opcionales de Sentinel Hub

Copiar `.env.example` como `.env` y completar:

```
SENTINEL_HUB_CLIENT_ID=
SENTINEL_HUB_CLIENT_SECRET=
SENTINEL_HUB_BASE=https://services.sentinel-hub.com
```

Sin estas variables, la verificación de reportes ciudadanos queda pendiente. No se simula.

---

## 15. Archivos importantes

| Archivo | Función |
|---|---|
| `forestwatch/index.html` | Interfaz principal |
| `forestwatch/analysis/*.png` | Imágenes NDVI reales |
| `xampp/forestwatch/api/index.php` | API PHP |
| `xampp/forestwatch/api/db.php` | Esquema SQLite y usuarios |
| `analysis/analyze_valle_hermoso.py` | Análisis Sentinel-2 |
| `analysis/valle_hermoso_result.json` | Resultado completo del análisis |
| `analysis/valle_hermoso_cells.csv` | Estadísticas por celda |
| `server/index.js` | API Node alternativa |
| `server/verify.js` | Verificación Sentinel Hub o pendiente |
| `DOCUMENTACION_FORESTWATCH.md` | Este documento |

---

## 16. Limitaciones

- **Nubes:** Panamá tiene mucha nubosidad. Se usan 5 escenas y una mediana, pero algunas celdas pueden tener poca cobertura válida.
- **Resolución:** 10 m por píxel. Cambios menores a una celda pueden no detectarse.
- **Celdas de 400 m:** el mapa muestra cuadros grandes; el área de la alerta es la pérdida dentro del cuadro.
- **Estacionalidad:** una caída de NDVI puede ser sequía, cosecha o cambio de cultivo.
- **NDVI no es deforestación:** es una señal. Se necesita verificación.
- **Sin Machine Learning:** no hay modelo entrenado. La confianza es un índice heurístico.
- **Cinco zonas reales:** Valle Hermoso, La Chorrera, Capira, Chame y San Carlos. El resto de Panamá Oeste aún no tiene análisis.
- **Sin envío externo:** la app no integra servicios de envío a terceros.
- **Reportes ciudadanos:** sin Sentinel Hub, quedan pendientes.
- **Recompensas:** el canje es interno; la entrega es externa.

---

## 17. Próximos pasos

1. Agregar más zonas de Panamá Oeste (ya hay cinco analizadas; faltan otras áreas de Arraiján y del resto de la región).
2. Mantener los totales por distrito y por zona al agregar análisis.
3. Conservar las alertas de todas las zonas en el mapa.
4. Entrenar un modelo de Machine Learning con datos etiquetados y verificados.
5. Validar alertas en campo con inspecciones georreferenciadas.
6. Validar alertas en campo.
7. Usar Earth Search para verificar reportes ciudadanos sin depender de Sentinel Hub.
8. Agregar series de tiempo y más periodos.

---

## 18. Verificación realizada

- La API responde con **891 ha**, **13 alertas** y el análisis real.
- El dashboard muestra **891 ha**, **13 alertas**, **26,3 ha** y **59 %**.
- El mapa muestra **13 cuadros reales** en Valle Hermoso.
- La comparación muestra las **imágenes NDVI reales** de 2023 y 2025.
- El reporte muestra el área, el periodo y los resultados reales.
- El detalle de alerta muestra fuente, método, periodo, NDVI y escenas.
- No hay notificaciones ni auditoría con “datos de ejemplo”.
- PHP pasa la revisión de sintaxis.
- JavaScript pasa la revisión de sintaxis.
- La app está en `http://localhost/forestwatch/`.

---

## 19. Glosario

| Término | Significado |
|---|---|
| **NDVI** | Índice de vegetación que compara rojo e infrarrojo cercano |
| **Sentinel-2 L2A** | Imagen satelital corregida de superficie |
| **SCL** | Capa de clasificación de escena; marca nubes, sombras y agua |
| **COG** | GeoTIFF optimizado para leer solo una parte del archivo |
| **STAC** | Catálogo para buscar imágenes satelitales |
| **BBox** | Rectángulo de coordenadas que define el área de estudio |
| **Celda** | Cuadro de 400 m × 400 m usado para agrupar píxeles |
| **Alerta** | Celda con pérdida de NDVI suficiente para revisión |
| **Confianza** | Índice de fuerza de la caída de NDVI (55–95 %) |
| **Nivel** | Prioridad de revisión: alta, media o baja |
| **Análisis** | Ejecución completa del script sobre una zona |
| **Píxel válido** | Píxel sin nube, sombra, agua o dato faltante |

---

**Fin del documento.**

## Administración (cola única de trabajo)

La vista de administración reúne **reportes ciudadanos y alertas** en una sola cola de trabajo,
ordenada por antigüedad por defecto (el caso más antiguo primero). Incluye:

- Contadores: casos abiertos, vencidos, sin responsable, canjes pendientes y recuperaciones pendientes,
  con avisos cuando hay vencidos, canjes o recuperaciones sin atender.
- Filtros por tipo, estado, distrito, responsable (incluye «sin responsable» y «asignados a mí»),
  plazo (vencidos, vencen hoy, vencen en ≤3 días, sin plazo) y búsqueda por ID, lugar, usuario o sector.
  Órdenes: más antigua, más reciente, por plazo más cercano y por prioridad.
- **Ficha completa** al abrir un caso: evidencia NDVI/Sentinel-2 o de verificación del reporte, foto si
  existe, botones «Ver en mapa» y «Abrir en Alertas», estado, responsable, plazo, notas internas e historial
  (auditoría filtrada por el caso).
- **Duplicados** (solo reportes): se marca un reporte como duplicado de otro y la ficha sugiere posibles
  duplicados por mismo lugar y distrito.
- **Canjes**: cada canje crea un registro `pendiente`; el administrador lo marca `entregado` o lo cancela
  (cancelar devuelve los puntos). El usuario ve sus canjes y su estado en «Cuenta y puntos».
- **Usuarios**: lista con correo, rol, puntos, reportes y canjes; el administrador puede suspender o
  reactivar cuentas (no la propia ni cuentas de administrador). Una cuenta suspendida no puede iniciar sesión.
- **Recuperación de contraseña**: la solicitud queda registrada (tabla `password_requests`); el administrador
  fija una contraseña temporal desde la bandeja. No hay envío automático de correos.
- **Exportaciones**: CSV de la cola filtrada, CSV de auditoría y copia de seguridad JSON
  (`/api/admin/backup`, sin contraseñas ni fotos). Auditoría con buscador, hasta 100 registros.

Datos nuevos: columnas `assignee`/`due_date` en `reports` y `alerts`, `duplicate_of` en `reports`,
`suspended` en `users`, y tablas `case_notes`, `redemptions` y `password_requests` (mismos cambios en PHP y Node).

