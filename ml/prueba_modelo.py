"""Prueba del modelo Random Forest entrenado. Muestra paso a paso."""
import csv
import glob
import os
import pickle

import numpy as np

BASE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
FEATURES_BASE = ["ndvi_before", "ndvi_after", "mean_drop", "valid_fraction"]


def build(nb, na, md, vf):
    ratio = na / nb if nb > 0.01 else 0.0
    rel = md / nb if nb > 0.01 else 0.0
    return [nb, na, md, vf, ratio, rel, (nb + na) / 2.0]


print("=" * 60)
print("PASO 1: Cargar el modelo entrenado")
print("=" * 60)
with open(os.path.join(BASE, "ml", "modelo_rf.pkl"), "rb") as f:
    paquete = pickle.load(f)
modelo = paquete["model"]
print("Modelo cargado:", type(modelo).__name__)
print("Arboles:", modelo.n_estimators)
print("Variables que usa:", paquete["features"])
print()

print("=" * 60)
print("PASO 2: Probar 3 celdas de ejemplo")
print("=" * 60)
ejemplos = [
    ("Con perdida fuerte", 0.75, 0.30, 0.45, 0.90),
    ("Sin perdida", 0.70, 0.68, 0.02, 0.90),
    ("Caso dudoso", 0.50, 0.38, 0.12, 0.80),
    ("Bosque denso sin cambio", 0.85, 0.84, 0.01, 0.60),
    ("Perdida con nube (pocos pixeles validos)", 0.75, 0.30, 0.45, 0.10),
]
for nombre, nb, na, md, vf in ejemplos:
    x = np.array([build(nb, na, md, vf)])
    prob = float(modelo.predict_proba(x)[0][1])
    decision = "ALERTA" if prob >= 0.5 else "sin alerta"
    print(f"\n-- {nombre}")
    print(f"   NDVI antes={nb}  despues={na}  caida={md}  pixeles validos={vf}")
    print(f"   Probabilidad de perdida: {prob:.3f} ({prob*100:.1f} %)")
    print(f"   Decision del modelo (umbral 0.50): {decision}")
print()

print("=" * 60)
print("PASO 3: Probar con todas las celdas reales (877)")
print("=" * 60)
files = sorted(glob.glob(os.path.join(BASE, "analysis", "*_cells.csv")))
total = tp = fp = fn = tn = 0
for path in files:
    zona = os.path.basename(path).replace("_cells.csv", "")
    with open(path, newline="", encoding="utf-8") as f:
        for row in csv.DictReader(f):
            nb = float(row["ndvi_before"]); na = float(row["ndvi_after"])
            md = float(row["mean_drop"]); vf = float(row["valid_fraction"])
            regla = 1 if float(row["area_ha"]) >= 1.0 and vf >= 0.2 else 0
            prob = float(modelo.predict_proba(np.array([build(nb, na, md, vf)]))[0][1])
            pred = 1 if prob >= 0.5 else 0
            total += 1
            if pred == 1 and regla == 1: tp += 1
            elif pred == 1 and regla == 0: fp += 1
            elif pred == 0 and regla == 1: fn += 1
            elif pred == 0 and regla == 0: tn += 1
print(f"Total de celdas: {total}")
print(f"Aciertos en alerta (modelo y regla): {tp}")
print(f"Falsas alarmas (modelo si, regla no): {fp}")
print(f"Alertas perdidas (regla si, modelo no): {fn}")
print(f"Aciertos sin alerta: {tn}")
print(f"Acuerdo total modelo-regla: {(tp+tn)/total*100:.1f} %")
print()
print("Nota: esto mide acuerdo con la regla actual.")
print("El modelo aun no fue probado contra verdad de campo.")
print("Fin de la prueba.")
