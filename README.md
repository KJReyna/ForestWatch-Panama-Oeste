# ForestWatch Panamá

Vigilancia de la cobertura vegetal de **Panamá Oeste** con imágenes reales del satélite **Sentinel-2** (2023 vs 2025) y reporte ciudadano.

## Entregables del curso

| Entrega | Archivo |
|---|---|
| 1. La app | `forestwatch/index.html` (versión XAMPP/PHP en `xampp-forestwatch/`) |
| 2. Documento para presentar (resumen 8–12 págs.) | `docs/Documento_Resumen_ForestWatch_Panama.docx` |
| 3. Documento Informativo Digital | `entrega/Documento_Informativo_Digital_ForestWatch.html` |
| Presentación del semestral (PPTX) | `entrega/Presentacion_ForestWatch_Panama.pptx` |
| Guion del video (4–6 min) | `entrega/Guion_Video_ForestWatch.md` |

## Resultados reales

- 5 zonas: Valle Hermoso (Arraiján), La Chorrera, Capira, Chame y San Carlos.
- **4.458,06 ha** analizadas · **27 alertas** · **52,69 ha** de pérdida detectada.
- Confianza promedio 59 %. La confianza mide la fuerza del cambio NDVI; **no** es probabilidad de deforestación ni un modelo de ML entrenado.

## Cómo ejecutar

**Versión principal (XAMPP):** abrir el Panel de Control de XAMPP → Apache → `http://localhost/forestwatch/`.
Usuarios de prueba: `admin / admin` y `usuario / usuario` (cambiar en producción).

**Versión alternativa (Node):** `npm start` → `http://localhost:8000`.

**Repetir el análisis:** `python analysis/analyze_valle_hermoso.py` (sin credenciales).

Ver el detalle completo en `docs/DOCUMENTACION_FORESTWATCH.md`.
