// Garde-fou des parcours Maestro (`.maestro/`, specs/010-mobile-app T080). Maestro ne tourne pas ici (aucun émulateur) : ce test ne prouve
// PAS que les parcours passent, il empêche seulement deux dérives silencieuses : un fichier YAML invalide, et un identifiant de test
// (`id:`) qui n'existe plus dans le code de l'application (renommé ou supprimé) sans que le parcours soit mis à jour.

import fs from 'fs';
import { load, loadAll } from 'js-yaml';
import path from 'path';

const root = path.join(__dirname, '..');
const dir = path.join(root, '.maestro');
const flowFiles = fs.readdirSync(dir).filter((f) => f.endsWith('.yaml') && f !== 'config.yaml');

function walk(folder: string): string[] {
  return fs.readdirSync(folder, { withFileTypes: true }).flatMap((entry) => {
    const full = path.join(folder, entry.name);
    if (entry.isDirectory()) return entry.name === 'node_modules' ? [] : walk(full);
    return /\.(ts|tsx)$/.test(entry.name) ? [full] : [];
  });
}

const sources = [...walk(path.join(root, 'src')), ...walk(path.join(root, 'app'))].map((f) => fs.readFileSync(f, 'utf8')).join('\n');

/** Identifiants de test déclarés dans le code, en littéraux (`testID="x"`, `tabBarButtonTestID: 'x'`). */
function declaredLiterals(): Set<string> {
  const literals = new Set<string>();
  for (const m of sources.matchAll(/(?:testID|tabBarButtonTestID)\s*[=:]\s*\{?\s*['"]([A-Za-z0-9_-]+)['"]/g)) literals.add(m[1] as string);
  return literals;
}

/**
 * Identifiants construits par le code (modèle de chaîne) : déclarés un à un, avec le modèle et la valeur qui les produisent. Un modèle ne
 * doit jamais valider un identifiant à lui seul (`conversation-${id}` accepterait « conversation-nimportequoi »).
 */
const DYNAMIC: Record<string, { template: string; value: string }> = {
  'report-harassment': { template: 'report-${r}', value: "'harassment'" },
  'swipe-card': { template: "interactive ? 'swipe-card'", value: "'swipe-card-next'" },
};

function collectIds(node: unknown, out: string[] = []): string[] {
  if (Array.isArray(node)) node.forEach((n) => collectIds(n, out));
  else if (node !== null && typeof node === 'object') {
    for (const [key, value] of Object.entries(node as Record<string, unknown>)) {
      if (key === 'id' && typeof value === 'string') out.push(value);
      else collectIds(value, out);
    }
  }
  return out;
}

describe('parcours Maestro', () => {
  const appJson = JSON.parse(fs.readFileSync(path.join(root, 'app.json'), 'utf8')) as { expo: { ios: { bundleIdentifier: string }; android: { package: string } } };

  it('il y a au moins les six parcours critiques et le sous-parcours de connexion', () => {
    expect(flowFiles).toEqual(expect.arrayContaining(['01-inscription-age.yaml', '02-decouverte-message.yaml', '03-message-hors-ligne.yaml', '04-blocage.yaml', '05-signalement.yaml', '06-suppression-compte.yaml', '_connexion.yaml']));
  });

  it('la configuration est valide et ne lance pas le sous-parcours ni les parcours destructifs par défaut', () => {
    const config = load(fs.readFileSync(path.join(dir, 'config.yaml'), 'utf8')) as { flows: string[]; excludeTags: string[] };
    expect(config.flows).toEqual(['0*.yaml']);
    expect(config.excludeTags).toContain('destructif');
  });

  it('les deux plateformes ont le même identifiant d’application, celui des parcours', () => {
    expect(appJson.expo.ios.bundleIdentifier).toBe(appJson.expo.android.package);
  });

  it.each(flowFiles)('%s : YAML valide (en-tête puis commandes), bon identifiant d’application', (file) => {
    const [header, commands] = loadAll(fs.readFileSync(path.join(dir, file), 'utf8')) as [{ appId: string; tags?: string[] }, unknown[]];
    expect(header.appId).toBe(appJson.expo.android.package);
    expect(Array.isArray(commands)).toBe(true);
    expect((commands as unknown[]).length).toBeGreaterThan(0);
  });

  it.each(flowFiles)('%s : chaque identifiant de test existe dans le code', (file) => {
    const literals = declaredLiterals();
    const [, commands] = loadAll(fs.readFileSync(path.join(dir, file), 'utf8')) as [unknown, unknown[]];
    const missing = collectIds(commands).filter((id) => {
      if (literals.has(id)) return false;
      const dynamic = DYNAMIC[id];
      return !(dynamic && sources.includes(dynamic.template) && sources.includes(dynamic.value));
    });
    expect(missing).toEqual([]);
  });

  it('les parcours qui modifient les données sont marqués « destructif »', () => {
    for (const file of ['04-blocage.yaml', '06-suppression-compte.yaml']) {
      const [header] = loadAll(fs.readFileSync(path.join(dir, file), 'utf8')) as [{ tags?: string[] }];
      expect(header.tags).toContain('destructif');
    }
  });

  it('aucun mot de passe ni adresse réelle écrit dans les parcours (tout vient des variables)', () => {
    for (const file of flowFiles) {
      const text = fs.readFileSync(path.join(dir, file), 'utf8');
      expect(text).not.toMatch(/@example\.test|@ayelo\.fr|password:\s*["'][^$]/i);
    }
  });
});
