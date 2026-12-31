/*
 * Contrôle des dépendances de production du mobile (CI, `npm run audit:gate`) : refuse tout avis de niveau high ou critical,
 * sauf ceux que `audit-exceptions.json` accepte NOMMÉMENT (identifiant GHSA, raison, date de révision). Une exception périmée
 * fait échouer le contrôle : elle doit être réexaminée ou retirée. Un nouvel avis sur le même paquet n'est jamais accepté.
 */
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

const BLOCKING = new Set(['high', 'critical']);

/** Avis de niveau bloquant, dédoublonnés par adresse (un avis peut remonter par plusieurs paquets). */
function blockingAdvisories(report) {
  const found = new Map();
  for (const vulnerability of Object.values(report.vulnerabilities ?? {})) {
    for (const via of vulnerability.via ?? []) {
      if (typeof via === 'object' && via !== null && BLOCKING.has(via.severity)) found.set(via.url, via);
    }
  }
  return [...found.values()];
}

const advisoryId = (url) => String(url).split('/').pop();

/**
 * @param {object} report résultat de `npm audit --json`
 * @param {{advisory: string, package: string, reason: string, reviewBy: string}[]} exceptions
 * @param {string} today date du jour, `AAAA-MM-JJ`
 */
function evaluate(report, exceptions, today) {
  const byId = new Map(exceptions.map((exception) => [exception.advisory, exception]));
  const blocked = [];
  const expired = [];
  const accepted = [];
  const seen = new Set();

  for (const advisory of blockingAdvisories(report)) {
    const id = advisoryId(advisory.url);
    seen.add(id);
    const exception = byId.get(id);
    const line = { id, name: advisory.name, severity: advisory.severity, title: advisory.title };
    if (!exception) blocked.push(line);
    else if (exception.reviewBy < today) expired.push({ ...line, reviewBy: exception.reviewBy });
    else accepted.push({ ...line, reviewBy: exception.reviewBy });
  }

  const unused = exceptions.filter((exception) => !seen.has(exception.advisory)).map((exception) => exception.advisory);

  return { ok: blocked.length === 0 && expired.length === 0, blocked, expired, accepted, unused };
}

function main() {
  const exceptions = JSON.parse(fs.readFileSync(path.join(process.cwd(), 'audit-exceptions.json'), 'utf8'));
  const run = spawnSync('npm', ['audit', '--omit=dev', '--json'], { encoding: 'utf8', maxBuffer: 1 << 28, shell: process.platform === 'win32' });
  let report;
  try {
    report = JSON.parse(run.stdout);
  } catch {
    console.error("Audit illisible : npm audit n'a pas renvoyé de JSON.", run.stderr);
    process.exit(2);
  }
  if (report.error) {
    console.error('npm audit a échoué :', report.error.summary ?? report.error);
    process.exit(2);
  }

  const result = evaluate(report, exceptions, new Date().toISOString().slice(0, 10));
  for (const item of result.accepted) process.stdout.write(`accepté jusqu'au ${item.reviewBy} : ${item.name} ${item.id} (${item.severity})
`);
  for (const id of result.unused) process.stdout.write(`exception sans objet, à retirer de audit-exceptions.json : ${id}
`);
  for (const item of result.expired) console.error(`EXCEPTION PÉRIMÉE (révision due le ${item.reviewBy}) : ${item.name} ${item.id}, ${item.title}`);
  for (const item of result.blocked) console.error(`AVIS BLOQUANT : ${item.severity} ${item.name} ${item.id}, ${item.title}`);
  if (!result.ok) process.exit(1);
  process.stdout.write(`audit des dépendances de production : aucun avis high ou critical hors exceptions (${result.accepted.length} accepté(s)).
`);
}

if (require.main === module) main();

module.exports = { evaluate, blockingAdvisories };
