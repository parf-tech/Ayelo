"""Résume les relevés de la page d'état de PHP-FPM pris pendant un palier de charge (run.sh, fpm_sampler).

Usage : python3 -I resume_fpm.py <fichier de relevés> [pm.max_children=24]

Le fichier alterne une ligne « == <secondes epoch> » et les compteurs de la page d'état. La page d'état occupe elle-même un processus :
quand tous sont pris, sa réponse attend, donc un trou dans les relevés est en soi un signe de saturation (il est compté).
"""
import pathlib
import re
import sys

path = pathlib.Path(sys.argv[1])
max_children = int(sys.argv[2]) if len(sys.argv) > 2 else 24
if not path.exists():
    sys.exit("aucun relevé")

samples = []
current = None
for line in path.read_text(encoding="utf-8", errors="replace").splitlines():
    stamp = re.match(r"^== (\d+)$", line)
    if stamp:
        current = {"t": int(stamp.group(1))}
        samples.append(current)
        continue
    counter = re.match(r"^(listen queue|max listen queue|idle processes|active processes|total processes|max active processes|max children reached|slow requests):\s+(\d+)", line)
    if counter and current is not None:
        current[counter.group(1)] = int(counter.group(2))

complete = [s for s in samples if "active processes" in s]
if not complete:
    sys.exit("aucun relevé complet (la page d'état n'a jamais répondu : saturation ou page d'état absente)")

gaps = sum(1 for a, b in zip(samples, samples[1:]) if b["t"] - a["t"] > 3)
empty = len(samples) - len(complete)
n = len(complete)
active = [s["active processes"] for s in complete]
queue = [s.get("listen queue", 0) for s in complete]
busy = sum(1 for a in active if a >= max_children - 1)
first, last = complete[0], complete[-1]

print(f"relevés : {n} (un par seconde), sans réponse : {empty}, trous de plus de 3 s : {gaps}")
print(f"processus actifs : médiane {sorted(active)[n // 2]}, maximum {max(active)} sur {max_children} ; "
      f"{100 * busy / n:.0f} % des relevés avec {max_children - 1} ou {max_children} actifs (page d'état comprise)")
print(f"file d'attente devant FPM : maximum {max(queue)}, {100 * sum(1 for q in queue if q > 0) / n:.0f} % des relevés avec au moins une requête en attente")
print(f"« max children reached » gagné pendant le palier : {last.get('max children reached', 0) - first.get('max children reached', 0)} ; "
      f"requêtes lentes (seuil FPM_SLOWLOG_TIMEOUT) : {last.get('slow requests', 0) - first.get('slow requests', 0)}")
