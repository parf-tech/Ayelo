"""Compare deux réglages du pool PHP-FPM passés en alternance (run.sh, PERF_FPM_AB).

Usage : python3 -I resume_fpm_ab.py <dossier des résultats>
Lit summary-<échelle>-<A|B>-<rang>.json (résumés k6) et fpm-<échelle>-<A|B>-<rang>.txt (relevés de la page d'état), et affiche, par
échelle et variante, la médiane des passages : latence médiane et p95, p95 de chaque passage, file d'attente maximale devant FPM.
A = réglage de l'image, B = réglage essayé. Une variante n'est meilleure que si elle l'est dans la plupart des passages : regarder
« p95 de chaque passage », pas seulement la médiane.
"""
import json
import pathlib
import re
import statistics
import sys

folder = pathlib.Path(sys.argv[1])
runs = {}

for summary in sorted(folder.glob("summary-*-[AB]-*.json")):
    found = re.match(r"^summary-(?P<scale>[0-9.]+)-(?P<variant>[AB])-(?P<rank>\d+)$", summary.stem)
    if not found:
        continue
    metrics = json.loads(summary.read_text(encoding="utf-8"))["metrics"]

    def value(name, key):
        return metrics.get(name, {}).get(key, 0)

    queue_max = 0
    queue_share = 0.0
    fpm_file = folder / f"fpm-{found['scale']}-{found['variant']}-{found['rank']}.txt"
    if fpm_file.exists():
        queues = [int(m.group(1)) for m in re.finditer(r"^listen queue:\s+(\d+)", fpm_file.read_text(encoding="utf-8", errors="replace"), re.M)]
        if queues:
            queue_max = max(queues)
            queue_share = 100 * sum(1 for q in queues if q > 0) / len(queues)

    runs.setdefault((float(found["scale"]), found["variant"]), []).append({
        "rps": value("http_reqs", "rate"),
        "med": value("http_req_duration", "med"),
        "p95": value("http_req_duration", "p(95)"),
        "send": value("http_req_duration{name:send}", "p(95)"),
        "queue": queue_max,
        "queue_share": queue_share,
        "failed": value("http_req_failed", "passes"),
    })

if not runs:
    sys.exit("aucun résumé de palier alterné")

print(f"{'échelle':8} {'variante':9} {'passages':>8} {'req/s':>7} {'médiane ms':>11} {'p95 ms':>8} {'p95 envoi':>10} {'file max':>9} {'% file>0':>9} {'échecs':>7}   p95 de chaque passage")
for scale in sorted({s for s, _ in runs}):
    for variant in ("A", "B"):
        rows = runs.get((scale, variant))
        if not rows:
            continue

        def middle(key):
            return statistics.median(row[key] for row in rows)

        each = " ".join(f"{row['p95']:.0f}" for row in rows)
        print(f"{scale:<8} {variant:9} {len(rows):8d} {middle('rps'):7.1f} {middle('med'):11.0f} {middle('p95'):8.0f} {middle('send'):10.0f} "
              f"{middle('queue'):9.0f} {middle('queue_share'):9.1f} {sum(row['failed'] for row in rows):7.0f}   {each}")
