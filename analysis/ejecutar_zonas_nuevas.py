import subprocess, sys, json, os, shutil

# Centro de cada corregimiento (lat, lng) desde el geojson de limites.
# bbox de ~3 km x 3 km como las demas zonas: ancho 0.027 lon, alto 0.027 lat aprox.
ZONAS = [
    # place, district, slug, prefix, lat, lng
    ("Nuevo Emperador", "Arraiján", "nuevo_emperador", "FW-NE", 9.0551, -79.7235),
    ("Cerro Silvestre", "Arraiján", "cerro_silvestre", "FW-CS", 8.9335, -79.6801),
    ("Juan Demóstenes Arosemena", "Arraiján", "juan_d_a", "FW-JD", 8.9349, -79.7285),
    ("Puerto Caimito", "La Chorrera", "puerto_caimito", "FW-PC", 8.8716, -79.7281),
    ("Guadalupe", "La Chorrera", "guadalupe", "FW-GU", 8.8572, -79.8256),
    ("Obaldía", "La Chorrera", "obaldia", "FW-OB", 8.8815, -79.9564),
    ("Playa Leona", "La Chorrera", "playa_leona", "FW-PL", 8.8140, -79.7876),
    ("Mendoza", "La Chorrera", "mendoza", "FW-ME", 9.0605, -79.8467),
    ("Nueva Gorgona", "Chame", "nueva_gorgona", "FW-NG", 8.5585, -79.8741),
    ("Sorá", "Chame", "sora", "FW-SO", 8.6462, -80.0097),
    ("Campana", "Chame", "campana", "FW-CP", 8.6882, -79.8576),
    ("El Higo", "San Carlos", "el_higo", "FW-EH", 8.4776, -80.0443),
]

HALF_LON = 0.0135
HALF_LAT = 0.0135

def bbox(lng, lat):
    return [round(lng-HALF_LON,4), round(lat-HALF_LAT,4), round(lng+HALF_LON,4), round(lat+HALF_LAT,4)]

def copy_to_repo(slug):
    srcs = [f"analysis/{slug}_result.json", f"analysis/{slug}_cells.csv"]
    pngs = [f"forestwatch/analysis/{slug}_{s}.png" for s in ("ndvi_2023","ndvi_2025","change","rgb_2023","rgb_2025")]
    for s in srcs:
        if os.path.exists(s):
            shutil.copy(s, f"ForestWatch-Panama/analysis/")
    for s in pngs:
        if os.path.exists(s):
            shutil.copy(s, f"ForestWatch-Panama/forestwatch/analysis/")
    # tambien xampp local si existe y no lo hizo el script
    for s in pngs:
        if os.path.exists(s):
            dst = s.replace("forestwatch/analysis", "xampp/forestwatch/analysis", 1)
            os.makedirs(os.path.dirname(dst), exist_ok=True)
            shutil.copy(s, dst)

resultados = []
for place, district, slug, prefix, lat, lng in ZONAS:
    b = bbox(lng, lat)
    print(f"\n=== {place} ({district}) bbox={b} ===", flush=True)
    cmd = ["py","-3","analysis/analyze_valle_hermoso.py",
           "--place", place, "--district", district, "--slug", slug, "--prefix", prefix,
           "--bbox", str(b[0]), str(b[1]), str(b[2]), str(b[3])]
    r = subprocess.run(cmd, capture_output=True, text=True, timeout=900)
    out = (r.stdout or "")[-1500:]
    err = (r.stderr or "")[-800:]
    print(out)
    if r.returncode != 0:
        print("ERROR", place, err)
        resultados.append((place, "ERROR", err[:200]))
        continue
    # contar alertas del json
    try:
        d = json.load(open(f"analysis/{slug}_result.json", encoding="utf-8"))
        n = len(d.get("alerts", []))
        resultados.append((place, f"OK {n} alertas, perdida {d.get('loss_ha')} ha", ""))
    except Exception as e:
        resultados.append((place, f"OK sin leer json: {e}", ""))
    copy_to_repo(slug)

print("\n\n=== RESUMEN ===")
for p, s, e in resultados:
    print(p, "->", s, e)
