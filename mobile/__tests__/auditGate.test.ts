import { blockingAdvisories, evaluate, type AuditException } from '../scripts/auditGate';

/** Forme de `npm audit --json` : un paquet vulnérable porte des avis (objets) ou renvoie vers un autre paquet (chaîne). */
function report(...advisories: { name: string; severity: string; id: string }[]) {
  const vulnerabilities: Record<string, unknown> = {};
  for (const a of advisories) {
    vulnerabilities[a.name] = {
      name: a.name,
      severity: a.severity,
      via: [{ source: 1, name: a.name, title: `Avis ${a.id}`, url: `https://github.com/advisories/${a.id}`, severity: a.severity }],
    };
  }
  // Un paquet qui dépend d'un paquet vulnérable : chaîne seulement, pas un avis en propre.
  vulnerabilities.parent = { name: 'parent', severity: 'high', via: [advisories[0]?.name ?? 'rien'] };

  return { vulnerabilities };
}

const exception = (advisory: string, reviewBy: string): AuditException => ({ advisory, package: 'domutils', reason: 'essai', reviewBy });

describe('contrôle des dépendances de production (auditGate)', () => {
  it('ne retient que les avis high et critical, une fois chacun', () => {
    const r = report({ name: 'a', severity: 'moderate', id: 'GHSA-aaaa' }, { name: 'b', severity: 'high', id: 'GHSA-bbbb' }, { name: 'c', severity: 'critical', id: 'GHSA-cccc' });

    expect(blockingAdvisories(r).map((x) => x.name)).toEqual(['b', 'c']);
  });

  it('passe sans avis bloquant', () => {
    expect(evaluate(report({ name: 'a', severity: 'moderate', id: 'GHSA-aaaa' }), [], '2026-12-31')).toMatchObject({ ok: true, blocked: [] });
  });

  it('refuse un avis high ou critical qui n\'est pas dans les exceptions', () => {
    const result = evaluate(report({ name: 'ws', severity: 'critical', id: 'GHSA-wwww' }), [], '2026-12-31');

    expect(result.ok).toBe(false);
    expect(result.blocked).toEqual([{ id: 'GHSA-wwww', name: 'ws', severity: 'critical', title: 'Avis GHSA-wwww' }]);
  });

  it('accepte un avis nommé dans les exceptions, avant sa date de révision', () => {
    const result = evaluate(report({ name: 'domutils', severity: 'high', id: 'GHSA-dddd' }), [exception('GHSA-dddd', '2027-02-28')], '2026-12-31');

    expect(result.ok).toBe(true);
    expect(result.accepted.map((x) => x.id)).toEqual(['GHSA-dddd']);
  });

  it('refuse une exception périmée : elle doit être réexaminée', () => {
    const result = evaluate(report({ name: 'domutils', severity: 'high', id: 'GHSA-dddd' }), [exception('GHSA-dddd', '2026-12-30')], '2026-12-31');

    expect(result.ok).toBe(false);
    expect(result.expired.map((x) => x.id)).toEqual(['GHSA-dddd']);
  });

  it('n\'accepte jamais un autre avis sur le même paquet', () => {
    const result = evaluate(report({ name: 'domutils', severity: 'high', id: 'GHSA-nouveau' }), [exception('GHSA-dddd', '2027-02-28')], '2026-12-31');

    expect(result.ok).toBe(false);
    expect(result.blocked.map((x) => x.id)).toEqual(['GHSA-nouveau']);
    expect(result.unused).toEqual(['GHSA-dddd']);
  });

  it('signale une exception devenue sans objet', () => {
    expect(evaluate(report({ name: 'a', severity: 'moderate', id: 'GHSA-aaaa' }), [exception('GHSA-dddd', '2027-02-28')], '2026-12-31').unused).toEqual(['GHSA-dddd']);
  });
});
