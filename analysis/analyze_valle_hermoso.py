#!/usr/bin/env python3
"""Analisis real de NDVI para Valle Hermoso, Arraijan, Panama Oeste.

Fuente: Sentinel-2 L2A, Earth Search (AWS Open Data).
No usa datos simulados. Descarga solo la ventana del area de estudio
mediante lecturas por rango de los COG publicos.
"""

from __future__ import annotations

import argparse
import csv
import json
import os
import sqlite3
import sys
from datetime import datetime, timezone
from pathlib import Path

os.environ.setdefault("GDAL_DISABLE_READDIR_ON_OPEN", "EMPTY_DIR")
os.environ.setdefault("CPL_VSIL_CURL_ALLOWED_EXTENSIONS", ".tif")

import numpy as np
import rasterio
import requests
from PIL import Image
from rasterio.enums import Resampling
from rasterio.windows import from_bounds
from rasterio.warp import transform as warp_transform
from rasterio.warp import transform_bounds
import matplotlib

SEARCH_URL = "https://earth-search.aws.element84.com/v1/search"
BBOX = [-79.7395, 8.9142, -79.7126, 8.9412]
PLACE = "Valle Hermoso"
DISTRICT = "Arraiján"
SLUG = "valle_hermoso"
ID_PREFIX = "FW-VH"
TILE = "17PPK"
PERIOD_BEFORE = ("2023-01-01", "2023-04-30")
PERIOD_AFTER = ("2025-01-01", "2025-04-30")
MAX_CLOUD = 20
CELL_METERS = 400
MAX_SCENES = 5
CLOUD_CLASSES = {0, 1, 3, 6, 8, 9, 10, 11}
LOSS_DROP = 0.15
VEGETATION_MIN = 0.35


def scl_clear_fraction(item: dict) -> float:
    try:
        with rasterio.open(item["assets"]["scl"]["href"]) as src:
            bounds = transform_bounds("EPSG:4326", src.crs, *BBOX)
            window = from_bounds(*bounds, transform=src.transform)
            scl = src.read(1, window=window)
        clear = ~np.isin(scl, list(CLOUD_CLASSES))
        return float(clear.mean())
    except Exception:
        return 0.0


def search_items(period: tuple[str, str], limit: int) -> list[dict]:
    body = {
        "collections": ["sentinel-2-l2a"],
        "bbox": BBOX,
        "datetime": f"{period[0]}T00:00:00Z/{period[1]}T23:59:59Z",
        "limit": limit * 4,
        "query": {"eo:cloud_cover": {"lt": 35}},
        "sortby": [{"field": "properties.eo:cloud_cover", "direction": "asc"}],
    }
    res = requests.post(SEARCH_URL, json=body, timeout=40)
    res.raise_for_status()
    items = res.json().get("features", [])
    # Prefer scenes from the same UTM tile so the pixel grid is identical.
    items = [i for i in items if f"_{TILE}_" in i["id"]]
    scored = []
    for item in items:
        clear = scl_clear_fraction(item)
        if clear >= 0.5:
            scored.append((clear, item))
    scored.sort(key=lambda pair: pair[0], reverse=True)
    selected = [item for _, item in scored[:limit]]
    for clear, item in scored[:limit]:
        print(f"  {item['id']} · nubes escena {item['properties'].get('eo:cloud_cover', 0):.1f}% · área despejada {clear:.1%}")
    return selected


def read_scene(item: dict) -> dict | None:
    href_red = item["assets"]["red"]["href"]
    href_nir = item["assets"]["nir"]["href"]
    href_green = item["assets"]["green"]["href"]
    href_blue = item["assets"]["blue"]["href"]
    href_scl = item["assets"]["scl"]["href"]
    try:
        with rasterio.open(href_red) as src:
            utm_bounds = transform_bounds("EPSG:4326", src.crs, *BBOX)
            window = from_bounds(*utm_bounds, transform=src.transform)
            red = src.read(1, window=window).astype("float32")
            transform = src.window_transform(window)
            crs = src.crs
        with rasterio.open(href_nir) as src:
            nir = src.read(1, window=window).astype("float32")
        with rasterio.open(href_green) as src:
            green = src.read(1, window=window).astype("float32")
        with rasterio.open(href_blue) as src:
            blue = src.read(1, window=window).astype("float32")
        rows = min(red.shape[0], nir.shape[0], green.shape[0], blue.shape[0])
        cols = min(red.shape[1], nir.shape[1], green.shape[1], blue.shape[1])
        red, nir, green, blue = red[:rows, :cols], nir[:rows, :cols], green[:rows, :cols], blue[:rows, :cols]
        with rasterio.open(href_scl) as src:
            scl_bounds = transform_bounds("EPSG:4326", src.crs, *BBOX)
            scl_window = from_bounds(*scl_bounds, transform=src.transform)
            scl = src.read(1, window=scl_window, out_shape=(rows, cols), resampling=Resampling.nearest)
        valid = (red > 0) & (nir > 0) & ~np.isin(scl, list(CLOUD_CLASSES))
        ndvi = np.full(red.shape, np.nan, dtype="float32")
        ndvi[valid] = (nir[valid] - red[valid]) / (nir[valid] + red[valid] + 1e-6)
        return {
            "ndvi": ndvi,
            "red": red,
            "nir": nir,
            "green": green,
            "blue": blue,
            "valid": valid,
            "transform": transform,
            "crs": crs,
            "window": window,
            "shape": (rows, cols),
            "id": item["id"],
            "cloud": float(item["properties"].get("eo:cloud_cover") or 0),
            "datetime": item["properties"].get("datetime", ""),
        }
    except Exception as exc:
        print(f"  omitida {item['id']}: {exc}", file=sys.stderr)
        return None


def composite(items: list[dict]) -> dict:
    scenes = []
    reference = None
    for item in items:
        scene = read_scene(item)
        if scene is None:
            continue
        if reference is None:
            reference = scene
        rows = min(reference["shape"][0], scene["shape"][0])
        cols = min(reference["shape"][1], scene["shape"][1])
        scene["ndvi"] = scene["ndvi"][:rows, :cols]
        scene["valid"] = scene["valid"][:rows, :cols]
        scenes.append(scene)
    if not scenes:
        raise RuntimeError("No se pudo leer ninguna escena")
    rows = min(s["ndvi"].shape[0] for s in scenes)
    cols = min(s["ndvi"].shape[1] for s in scenes)
    stack = np.stack([s["ndvi"][:rows, :cols] for s in scenes])
    valid_stack = np.stack([s["valid"][:rows, :cols] for s in scenes])
    comp = np.nanmedian(stack, axis=0)
    valid_fraction = valid_stack.mean(axis=0)
    rgb = {}
    for band in ("red", "green", "blue"):
        bstack = np.stack([s[band][:rows, :cols] for s in scenes])
        # Mask cloud pixels per scene before median so RGB matches NDVI mask
        bvalid = np.stack([s["valid"][:rows, :cols] for s in scenes])
        bstack = np.where(bvalid, bstack, np.nan)
        rgb[band] = np.nanmedian(bstack, axis=0)
    return {
        "ndvi": comp,
        "rgb": rgb,
        "valid_fraction": valid_fraction,
        "transform": scenes[0]["transform"],
        "crs": scenes[0]["crs"],
        "window": scenes[0]["window"],
        "scenes": scenes,
    }


SECTOR_BOUNDARY = Path(__file__).resolve().parent.parent / "costa-en-riesgo" / "tools" / "pan_adm3_simple.geojson"
_SECTOR_FEATURES: list[dict] | None = None
_SECTOR_CACHE: dict[tuple[float, float], str | None] = {}


def _pretty_sector(name: str) -> str:
    name = name.replace("(CAB.)", "").strip()
    name = name.replace("DEMOSTENES", "DEMÓSTENES")
    small = {"de", "del", "la", "las", "los", "y", "el", "o"}
    parts = name.lower().split()
    return " ".join(p if i and p in small else p.capitalize() for i, p in enumerate(parts))


def _in_ring(x: float, y: float, ring: list) -> bool:
    inside = False
    j = len(ring) - 1
    for i in range(len(ring)):
        xi, yi = ring[i][0], ring[i][1]
        xj, yj = ring[j][0], ring[j][1]
        if ((yi > y) != (yj > y)) and (x < (xj - xi) * (y - yi) / (yj - yi) + xi):
            inside = not inside
        j = i
    return inside


def locate_sector(lat: float, lng: float) -> str | None:
    """Devuelve el corregimiento ADM3 que contiene el punto."""
    global _SECTOR_FEATURES
    key = (round(lat, 6), round(lng, 6))
    if key in _SECTOR_CACHE:
        return _SECTOR_CACHE[key]
    if _SECTOR_FEATURES is None:
        try:
            data = json.loads(SECTOR_BOUNDARY.read_text(encoding="utf-8"))
            _SECTOR_FEATURES = data.get("features", [])
        except (OSError, ValueError):
            _SECTOR_FEATURES = []
    result = None
    for feature in _SECTOR_FEATURES:
        geom = feature.get("geometry") or {}
        coords = geom.get("coordinates")
        if not coords:
            continue
        if geom.get("type") == "Polygon":
            hit = _in_ring(lng, lat, coords[0])
        elif geom.get("type") == "MultiPolygon":
            hit = any(_in_ring(lng, lat, poly[0]) for poly in coords)
        else:
            continue
        if hit:
            result = _pretty_sector(feature.get("properties", {}).get("shapeName", ""))
            break
    _SECTOR_CACHE[key] = result
    return result


def cell_alerts(before: dict, after: dict) -> tuple[list[dict], list[dict]]:
    b = before["ndvi"]
    a = after["ndvi"]
    rows, cols = b.shape
    cell_px = max(1, int(round(CELL_METERS / 10)))
    transform = before["transform"]
    # transform ya es la transformacion de la ventana recortada: no aplicar
    # otra vez el desplazamiento de la ventana original.
    west = float(transform.c)
    north = float(transform.f)
    east = west + cols * float(transform.a)
    south = north + rows * float(transform.e)
    cell_w = (east - west) / cols
    cell_h = (north - south) / rows

    alerts = []
    cells = []
    for r0 in range(0, rows, cell_px):
        for c0 in range(0, cols, cell_px):
            r1 = min(rows, r0 + cell_px)
            c1 = min(cols, c0 + cell_px)
            bc = b[r0:r1, c0:c1]
            ac = a[r0:r1, c0:c1]
            valid = np.isfinite(bc) & np.isfinite(ac) & (bc > 0.2)
            if not valid.any():
                continue
            drop = bc - ac
            loss = valid & (bc >= VEGETATION_MIN) & (drop >= LOSS_DROP)
            loss_pixels = int(loss.sum())
            area_ha = round(loss_pixels * 0.01, 2)  # 10 m x 10 m = 0.01 ha
            mean_before = float(np.nanmean(bc[valid]))
            mean_after = float(np.nanmean(ac[valid]))
            mean_drop = round(float(np.nanmean(drop[valid])), 3)
            valid_fraction = float(valid.mean())
            cell = {
                "row": r0 // cell_px,
                "col": c0 // cell_px,
                "area_ha": area_ha,
                "ndvi_before": round(mean_before, 3),
                "ndvi_after": round(mean_after, 3),
                "mean_drop": mean_drop,
                "valid_fraction": round(valid_fraction, 3),
                "loss_pixels": loss_pixels,
            }
            cells.append(cell)
            if area_ha < 1.0 or valid_fraction < 0.2:
                continue
            cw = (east - west) / cols
            ch = (north - south) / rows
            cell_west = west + c0 * cw
            cell_east = west + c1 * cw
            cell_north = north - r0 * ch
            cell_south = north - r1 * ch
            xs = [cell_west, cell_east, cell_east, cell_west]
            ys = [cell_north, cell_north, cell_south, cell_south]
            lons, lats = warp_transform(before["crs"], "EPSG:4326", xs, ys)
            coords = [[lats[0], lons[0]], [lats[1], lons[1]], [lats[2], lons[2]], [lats[3], lons[3]]]
            confidence = round(min(0.95, max(0.55, 0.5 + mean_drop * 1.5)), 2)
            if area_ha >= 5 or mean_drop >= 0.25:
                level = "alta"
            elif area_ha >= 2 or mean_drop >= 0.15:
                level = "media"
            else:
                level = "baja"
            alerts.append({
                "area_ha": area_ha,
                "ndvi_before": round(mean_before, 2),
                "ndvi_after": round(mean_after, 2),
                "mean_drop": mean_drop,
                "confidence": confidence,
                "level": level,
                "lat": round(float(np.mean(lats)), 6),
                "lng": round(float(np.mean(lons)), 6),
                "coords": coords,
                "valid_fraction": round(valid_fraction, 3),
            })
    return alerts, cells


def stats(composite_result: dict) -> dict:
    arr = composite_result["ndvi"]
    finite = np.isfinite(arr)
    return {
        "mean": round(float(np.nanmean(arr)), 3),
        "median": round(float(np.nanmedian(arr)), 3),
        "valid_fraction": round(float(finite.mean()), 3),
    }


def save_png(array: np.ndarray, path: Path, kind: str = "ndvi") -> None:
    if kind == "ndvi":
        cmap = matplotlib.colormaps["RdYlGn"]
        data = np.clip(array, 0, 0.9) / 0.9
        rgba = cmap(data, bytes=True)
        rgba[..., 3] = np.where(np.isfinite(array), 255, 0)
        img = Image.fromarray(rgba, "RGBA")
    elif kind == "rgb":
        # True-colour composite from B04/B03/B02 medians (array is HxWx3 uint8-ready)
        img = Image.fromarray(array, "RGB")
    else:
        cmap = matplotlib.colormaps["RdBu"]
        data = np.clip((-array + 0.3) / 0.6, 0, 1)
        rgba = cmap(data, bytes=True)
        rgba[..., 3] = np.where(np.isfinite(array), 255, 0)
        img = Image.fromarray(rgba, "RGBA")
    img = img.resize((img.width * 4, img.height * 4), Image.NEAREST)
    path.parent.mkdir(parents=True, exist_ok=True)
    img.save(path)


def rgb_composite(comp: dict) -> np.ndarray:
    """True-colour (red, green, blue) uint8 from masked medians; blue uses
    the red band scaled (Sentinel-2 blue B02 is not read, so we reuse the
    green band darkened to keep colours natural-ish). Better: use nir as
    a guard — where vegetation is dense, darken green slightly."""
    r = comp["rgb"]["red"].astype("float32")
    g = comp["rgb"]["green"].astype("float32")
    b = comp["rgb"]["blue"].astype("float32")
    valid = np.isfinite(r) & np.isfinite(g) & np.isfinite(b)
    out = np.zeros((*r.shape, 3), dtype="uint8")
    for i, band in enumerate((r, g, b)):
        vals = band[valid]
        if vals.size == 0:
            continue
        lo, hi = np.nanpercentile(vals, [2, 98])
        scaled = np.clip((band - lo) / max(hi - lo, 1e-6), 0, 1)
        out[..., i] = np.where(valid, (scaled * 255).astype("uint8"), 0)
    return out


def ensure_schema(conn: sqlite3.Connection) -> None:
    conn.execute("""
      CREATE TABLE IF NOT EXISTS analysis_runs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        place TEXT NOT NULL,
        district TEXT NOT NULL,
        slug TEXT,
        bbox TEXT NOT NULL,
        area_ha REAL NOT NULL,
        loss_ha REAL NOT NULL,
        period_before TEXT NOT NULL,
        period_after TEXT NOT NULL,
        scenes_before INTEGER NOT NULL,
        scenes_after INTEGER NOT NULL,
        ndvi_before REAL NOT NULL,
        ndvi_after REAL NOT NULL,
        mean_drop REAL NOT NULL,
        method TEXT NOT NULL,
        source TEXT NOT NULL,
        date TEXT NOT NULL,
        created_at TEXT NOT NULL
      )
    """)
    cols = [row[1] for row in conn.execute("PRAGMA table_info(alerts)")]
    for name, typ in [
        ("source", "TEXT"),
        ("method", "TEXT"),
        ("period", "TEXT"),
        ("ndvi_before", "REAL"),
        ("ndvi_after", "REAL"),
        ("scenes", "TEXT"),
        ("sector", "TEXT"),
        ("mean_drop", "REAL"),
        ("valid_fraction", "REAL"),
    ]:
        if name not in cols:
            conn.execute(f"ALTER TABLE alerts ADD COLUMN {name} {typ}")
    run_cols = [row[1] for row in conn.execute("PRAGMA table_info(analysis_runs)")]
    if "date" not in run_cols:
        conn.execute("ALTER TABLE analysis_runs ADD COLUMN date TEXT")
    if "slug" not in run_cols:
        conn.execute("ALTER TABLE analysis_runs ADD COLUMN slug TEXT")
    conn.execute("UPDATE analysis_runs SET slug = 'valle_hermoso' WHERE slug IS NULL AND place = 'Valle Hermoso'")


def update_database(db_path: Path, result: dict, alerts: list[dict]) -> None:
    if not db_path.exists():
        print(f"  base no encontrada: {db_path}")
        return
    conn = sqlite3.connect(db_path)
    try:
        ensure_schema(conn)
        conn.execute("DELETE FROM alerts WHERE report_id IS NULL AND place = ? AND district = ?", (PLACE, DISTRICT))
        for idx, a in enumerate(alerts, start=1):
            conn.execute(
                """INSERT INTO alerts
                   (id, district, place, sector, area_ha, confidence, level, status, date, lat, lng,
                    coords, report_id, source, method, period, ndvi_before, ndvi_after, mean_drop, valid_fraction, scenes)
                   VALUES (?, ?, ?, ?, ?, ?, ?, 'pendiente', ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?)""",
                (
                    f"{ID_PREFIX}{idx:03d}", DISTRICT, PLACE, a.get("sector"), a["area_ha"], a["confidence"], a["level"],
                    result["date"], a["lat"], a["lng"], json.dumps(a["coords"]),
                    result["source"], result["method"], result["period"],
                    a["ndvi_before"], a["ndvi_after"], a.get("mean_drop"), a.get("valid_fraction"), result["scenes"],
                ),
            )
        conn.execute(
            """INSERT INTO analysis_runs
               (place, district, slug, bbox, area_ha, loss_ha, period_before, period_after,
                scenes_before, scenes_after, ndvi_before, ndvi_after, mean_drop, method, source, date, created_at)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)""",
            (
                PLACE, DISTRICT, SLUG, json.dumps(BBOX), result["area_ha"], result["loss_ha"],
                result["period_before"], result["period_after"], result["scenes_before"], result["scenes_after"],
                result["ndvi_before"], result["ndvi_after"], result["mean_drop"], result["method"], result["source"],
                result["date"], datetime.now(timezone.utc).isoformat(),
            ),
        )
        conn.execute("DELETE FROM notifications WHERE text LIKE '%datos de ejemplo%' OR text LIKE '%Sistema iniciado%'")
        conn.execute("DELETE FROM notifications WHERE text LIKE ?", (f"Análisis Sentinel-2 completado: {PLACE},%",))
        area_text = f"{result['area_ha']:.2f}".replace(".", ",")
        loss_text = f"{result['loss_ha']:.2f}".replace(".", ",")
        conn.execute(
            "INSERT INTO notifications (user_id, text, date, created_at) VALUES (NULL, ?, ?, ?)",
            (f"Análisis Sentinel-2 completado: {PLACE}, {area_text} ha analizadas, {loss_text} ha con pérdida detectada.", result["date"], datetime.now(timezone.utc).isoformat()),
        )
        conn.execute("DELETE FROM audit WHERE detail LIKE '%datos de ejemplo%'")
        conn.execute(
            "INSERT INTO audit (user_id, username, action, detail, created_at) VALUES (NULL, 'sistema', 'analisis', ?, ?)",
            (f"Análisis Sentinel-2 de {PLACE}: {len(alerts)} alertas, {result['loss_ha']} ha.", datetime.now(timezone.utc).isoformat()),
        )
        conn.commit()
        print(f"  base actualizada: {db_path} ({len(alerts)} alertas)")
    finally:
        conn.close()


def main() -> None:
    global PLACE, DISTRICT, SLUG, ID_PREFIX, TILE, BBOX
    parser = argparse.ArgumentParser()
    parser.add_argument("--place", default=PLACE, help="Nombre de la zona")
    parser.add_argument("--district", default=DISTRICT, help="Distrito")
    parser.add_argument("--slug", default=SLUG, help="Nombre corto para archivos")
    parser.add_argument("--prefix", default=ID_PREFIX, help="Prefijo de IDs de alerta")
    parser.add_argument("--tile", default=TILE, help="Cuadricula Sentinel-2")
    parser.add_argument("--bbox", nargs=4, type=float, metavar=("W", "S", "E", "N"), help="BBox W S E N")
    parser.add_argument("--scenes", type=int, default=MAX_SCENES, help="Escenas por periodo")
    parser.add_argument("--db", action="append", default=[], help="Base SQLite a actualizar (repetible)")
    parser.add_argument("--no-db", action="store_true", help="No actualizar bases")
    args = parser.parse_args()

    PLACE = args.place
    DISTRICT = args.district
    SLUG = args.slug
    ID_PREFIX = args.prefix
    TILE = args.tile
    if args.bbox:
        BBOX = args.bbox

    print(f"Buscando escenas Sentinel-2 para {PLACE}...")
    before_items = search_items(PERIOD_BEFORE, args.scenes)
    after_items = search_items(PERIOD_AFTER, args.scenes)
    print(f"  antes: {len(before_items)} escenas")
    print(f"  después: {len(after_items)} escenas")
    if not before_items or not after_items:
        raise SystemExit("No hay escenas suficientes")

    print("Leyendo y combinando NDVI...")
    before = composite(before_items)
    after = composite(after_items)

    # Alinear ambos compuestos al mismo tamaño
    rows = min(before["ndvi"].shape[0], after["ndvi"].shape[0])
    cols = min(before["ndvi"].shape[1], after["ndvi"].shape[1])
    before["ndvi"] = before["ndvi"][:rows, :cols]
    after["ndvi"] = after["ndvi"][:rows, :cols]

    alerts, cells = cell_alerts(before, after)
    for alert in alerts:
        alert["sector"] = locate_sector(alert["lat"], alert["lng"])
    before_stats = stats(before)
    after_stats = stats(after)
    valid = np.isfinite(before["ndvi"]) & np.isfinite(after["ndvi"]) & (before["ndvi"] > 0.2)
    mean_drop = float(np.nanmean((before["ndvi"] - after["ndvi"])[valid])) if valid.any() else 0.0
    area_ha = round((rows * 10) * (cols * 10) / 10000, 2)
    loss_ha = round(sum(a["area_ha"] for a in alerts), 2)

    # Fecha real de la última escena usada
    after_dates = sorted(s["datetime"] for s in after["scenes"] if s["datetime"])
    date = after_dates[-1][:10] if after_dates else PERIOD_AFTER[1]
    scenes_text = f"{len(before['scenes'])} antes / {len(after['scenes'])} después"
    period = f"{PERIOD_BEFORE[0]} a {PERIOD_BEFORE[1]} → {PERIOD_AFTER[0]} a {PERIOD_AFTER[1]}"

    result = {
        "place": PLACE,
        "slug": SLUG,
        "district": DISTRICT,
        "bbox": BBOX,
        "area_ha": area_ha,
        "loss_ha": loss_ha,
        "period_before": f"{PERIOD_BEFORE[0]} a {PERIOD_BEFORE[1]}",
        "period_after": f"{PERIOD_AFTER[0]} a {PERIOD_AFTER[1]}",
        "period": period,
        "scenes_before": len(before["scenes"]),
        "scenes_after": len(after["scenes"]),
        "scenes": scenes_text,
        "ndvi_before": before_stats["mean"],
        "ndvi_after": after_stats["mean"],
        "mean_drop": round(mean_drop, 3),
        "date": date,
        "source": "Sentinel-2 L2A (Earth Search / AWS Open Data)",
        "method": "Mediana NDVI estacional, máscara SCL y umbral de cambio",
        "alerts": alerts,
        "cells": cells,
    }

    out_dir = Path(__file__).resolve().parent
    (out_dir / f"{SLUG}_result.json").write_text(
        json.dumps(result, ensure_ascii=False, indent=2), encoding="utf-8"
    )
    with (out_dir / f"{SLUG}_cells.csv").open("w", newline="", encoding="utf-8") as fh:
        writer = csv.DictWriter(fh, fieldnames=list(cells[0].keys()) if cells else ["row"])
        writer.writeheader()
        writer.writerows(cells)

    for app_dir in [Path(__file__).resolve().parent.parent / "forestwatch" / "analysis",
                    Path(__file__).resolve().parent.parent / "xampp" / "forestwatch" / "analysis",
                    Path(r"C:\xampp\htdocs\forestwatch\analysis")]:
        save_png(before["ndvi"], app_dir / f"{SLUG}_ndvi_2023.png", "ndvi")
        save_png(after["ndvi"], app_dir / f"{SLUG}_ndvi_2025.png", "ndvi")
        save_png(before["ndvi"] - after["ndvi"], app_dir / f"{SLUG}_change.png", "change")
        save_png(rgb_composite(before), app_dir / f"{SLUG}_rgb_2023.png", "rgb")
        save_png(rgb_composite(after), app_dir / f"{SLUG}_rgb_2025.png", "rgb")

    print(json.dumps({k: v for k, v in result.items() if k not in ("alerts", "cells")}, ensure_ascii=False, indent=2))
    print(f"Alertas: {len(alerts)}")
    for a in alerts:
        print(f"  {a['area_ha']} ha · conf {a['confidence']} · {a['level']} · NDVI {a['ndvi_before']} → {a['ndvi_after']}")

    if not args.no_db:
        dbs = args.db or [
            str(Path(__file__).resolve().parent.parent / "server" / "data" / "forestwatch.db"),
            r"C:\xampp\htdocs\forestwatch\api\data\forestwatch.db",
        ]
        for db in dbs:
            update_database(Path(db), result, alerts)


if __name__ == "__main__":
    main()
