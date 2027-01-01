import { scrubEvent } from './scrub';

/**
 * Suivi d'erreurs de l'application (Sentry) : FERMÉ tant qu'aucune clé n'est posée. La clé (DSN) vient de EXPO_PUBLIC_SENTRY_DSN,
 * valeur posée à la construction par l'environnement EAS, jamais dans le dépôt. Elle n'est acceptée que pour la région UE
 * (hôte « ….ingest.de.sentry.io », comme pour le serveur) ; toute autre valeur laisse le suivi fermé.
 *
 * Le paquet natif n'est chargé que si la clé est valide : fermé, il ne s'exécute pas. Ce qui part, une fois ouvert : le type de
 * l'erreur, son message masqué, la pile d'appels sans variables, la version de l'application et le modèle du téléphone. Ni compte,
 * ni adresse IP, ni miettes de navigation, ni capture d'écran, ni mesure de performance (`scrub.ts`, `errorReporting.test.ts`).
 * Activation et fermeture : docs/runbooks/observabilite.md.
 */

/** Clé publique, hôte de la région UE, identifiant de projet : rien d'autre (pas de chemin en plus, pas d'http). */
const EU_DSN = /^https:\/\/[0-9a-f]{16,64}@[a-z0-9-]+\.ingest\.de\.sentry\.io\/\d+$/i;

let started = false;

/** Clé nettoyée, ou null si elle est absente ou ne désigne pas la région UE de Sentry. */
export function parseDsn(dsn: string | undefined): string | null {
  const value = (dsn ?? '').trim();
  return EU_DSN.test(value) ? value : null;
}

export function isErrorReportingEnabled(): boolean {
  return started;
}

/** Vrai si le suivi est ouvert. Sans clé valide : rien ne démarre et le paquet n'est pas chargé. À appeler une fois, au démarrage. */
export function initErrorReporting(dsn: string | undefined = process.env.EXPO_PUBLIC_SENTRY_DSN): boolean {
  if (started) return true;
  const valid = parseDsn(dsn);
  if (valid === null) return false;

  // Chargement tardif : un suivi fermé n'exécute aucun code du paquet.
  // eslint-disable-next-line @typescript-eslint/no-require-imports
  const Sentry = require('@sentry/react-native') as typeof import('@sentry/react-native');
  Sentry.init({
    dsn: valid,
    environment: __DEV__ ? 'development' : 'production',
    sendDefaultPii: false,
    // Rapports d'erreur seulement : ni performance, ni sessions, ni captures d'écran, ni miettes, ni échecs de requêtes.
    tracesSampleRate: 0,
    enableAutoSessionTracking: false,
    attachScreenshot: false,
    attachViewHierarchy: false,
    maxBreadcrumbs: 0,
    enableCaptureFailedRequests: false,
    beforeBreadcrumb: () => null,
    beforeSend: scrubEvent,
  });
  started = true;

  return true;
}

/** Remet le module à zéro entre deux essais. */
export function resetErrorReportingForTests(): void {
  started = false;
}
