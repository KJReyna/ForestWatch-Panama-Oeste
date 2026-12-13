"""Entrena un Random Forest con las celdas Sentinel-2 ya analizadas.

Etiqueta: la regla actual de alerta (area_ha >= 1.0 y valid_fraction >= 0.2).
Variables base: ndvi_before, ndvi_after, mean_drop, valid_fraction.
Variables derivadas (mejora probada en la rama ml-entrenamiento):
  ratio = ndvi_after / ndvi_before, rel_drop = mean_drop / ndvi_before,
  mean_ndvi = (ndvi_before + ndvi_after) / 2.
Sin loss_pixels ni area_ha como variables: contienen la respuesta.

Medicion honesta: GroupKFold por zona (7 turnos). El modelo nunca entrena
con la zona que evalua en cada turno.

Uso (desde la raiz del repo):
    py -3 ml/entrenar_rf.py
Salida: ml/modelo_rf.pkl y ml/metricas_entrenamiento.json
"""
import csv
import glob
import json
import os
import pickle

import numpy as np
from sklearn.ensemble import RandomForestClassifier
from sklearn.model_selection import GroupKFold, train_test_split
from sklearn.metrics import accuracy_score, precision_score, recall_score, f1_score, roc_auc_score, confusion_matrix

BASE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
FEATURES = ["ndvi_before", "ndvi_after", "mean_drop", "valid_fraction"]


def build(rows_data):
    """rows_data: dict de arrays base -> matriz con variables derivadas."""
    nb, na, md, vf = rows_data["ndvi_before"], rows_data["ndvi_after"], rows_data["mean_drop"], rows_data["valid_fraction"]
    ratio = np.where(nb > 0.01, na / np.maximum(nb, 0.01), 0.0)
    rel_drop = np.where(nb > 0.01, md / np.maximum(nb, 0.01), 0.0)
    mean_ndvi = (nb + na) / 2.0
    cols = [nb, na, md, vf, ratio, rel_drop, mean_ndvi]
    names = FEATURES + ["ratio_ndvi", "rel_drop", "mean_ndvi"]
    return np.column_stack(cols), names


def load_cells():
    files = sorted(glob.glob(os.path.join(BASE, "analysis", "*_cells.csv")))
    if not files:
        raise SystemExit("No hay archivos analysis/*_cells.csv")
    raw = {name: [] for name in FEATURES}
    labels, groups = [], []
    for path in files:
        zona = os.path.basename(path).replace("_cells.csv", "")
        with open(path, newline="", encoding="utf-8") as f:
            for row in csv.DictReader(f):
                for name in FEATURES:
                    raw[name].append(float(row[name]))
                labels.append(1 if float(row["area_ha"]) >= 1.0 and float(row["valid_fraction"]) >= 0.2 else 0)
                groups.append(zona)
    data = {k: np.array(v) for k, v in raw.items()}
    X, names = build(data)
    return X, np.array(labels), np.array(groups), names


def metrics(y_true, y_prob):
    y_pred = (y_prob >= 0.5).astype(int)
    return {
        "accuracy": round(float(accuracy_score(y_true, y_pred)), 4),
        "precision": round(float(precision_score(y_true, y_pred, zero_division=0)), 4),
        "recall": round(float(recall_score(y_true, y_pred, zero_division=0)), 4),
        "f1": round(float(f1_score(y_true, y_pred, zero_division=0)), 4),
        "roc_auc": round(float(roc_auc_score(y_true, y_prob)), 4),
    }


def make_model():
    return RandomForestClassifier(n_estimators=300, random_state=42, n_jobs=-1, class_weight="balanced")


def main():
    X, y, groups, names = load_cells()

    # Referencia optimista: mezcla celdas de todas las zonas.
    X_tr, X_te, y_tr, y_te = train_test_split(X, y, test_size=0.25, random_state=42, stratify=y)
    holdout = make_model().fit(X_tr, y_tr)
    holdout_metrics = metrics(y_te, holdout.predict_proba(X_te)[:, 1])

    # Medida honesta: nunca entrena con la zona que evalua.
    probs = np.zeros(len(y))
    for train_idx, test_idx in GroupKFold(n_splits=7).split(X, y, groups):
        model = make_model().fit(X[train_idx], y[train_idx])
        probs[test_idx] = model.predict_proba(X[test_idx])[:, 1]
    zone_metrics = metrics(y, probs)
    zone_metrics["confusion_matrix_tn_fp_fn_tp"] = confusion_matrix(y, (probs >= 0.5).astype(int)).tolist()

    final = make_model().fit(X, y)
    out_dir = os.path.join(BASE, "ml")
    with open(os.path.join(out_dir, "modelo_rf.pkl"), "wb") as f:
        pickle.dump({"model": final, "features": names}, f)

    result = {
        "features": names,
        "nota": "Variables derivadas ratio_ndvi, rel_drop, mean_ndvi. Sin area_ha ni loss_pixels (filtracion). Etiqueta = regla actual (area>=1.0 ha y valid_fraction>=0.2). Validacion por zona completa.",
        "total_celdas": int(len(y)),
        "alertas_regla": int(y.sum()),
        "holdout_aleatorio": holdout_metrics,
        "validacion_por_zona": zone_metrics,
        "feature_importance": {name: round(float(v), 4) for name, v in zip(names, final.feature_importances_)},
        "settings": {"n_estimators": 300, "class_weight": "balanced", "random_state": 42},
    }
    with open(os.path.join(out_dir, "metricas_entrenamiento.json"), "w", encoding="utf-8") as f:
        json.dump(result, f, indent=2, ensure_ascii=False)
    print(json.dumps(result, indent=2, ensure_ascii=False))


if __name__ == "__main__":
    main()
