/**
 * Dernier filtre avant l'envoi d'un événement d'erreur à Sentry (option `beforeSend`). Reprend la règle du serveur
 * (`App\Logging\SentryScrubber`) : on garde le type de l'erreur, son message masqué et la pile d'appels sans variables ni lignes de
 * code ; on retire le reste (compte, requête, miettes, données libres, nom de l'appareil, étiquettes libres, langue et fuseau).
 *
 * Limite : un message d'erreur écrit par notre code avec un pseudo ou un texte de membre partirait tel quel (après masquage des
 * adresses e-mail, identifiants et jetons). Ne jamais mettre de donnée de membre dans un message d'erreur.
 */

const MAX_LENGTH = 500;

/** Étiquettes conservées ; toute autre est retirée. */
const KEPT_TAGS = ['area'];

/** Contextes techniques conservés, et pour chacun les seules clés gardées (`name` de l'appareil, langue et fuseau en sont exclus). */
const KEPT_CONTEXTS: Record<string, readonly string[]> = {
  os: ['name', 'version'],
  device: ['family', 'model', 'simulator', 'arch', 'brand'],
  app: ['app_name', 'app_version', 'app_build'],
};

const KEPT_FRAME_KEYS = ['filename', 'function', 'module', 'lineno', 'colno', 'in_app'];

const UUID = /[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/gi;
const EMAIL = /[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/gi;
const BEARER = /Bearer\s+\S+/gi;
const IPV4 = /\b\d{1,3}(?:\.\d{1,3}){3}\b/g;
// Suite d'au moins 20 caractères mêlant lettres et chiffres : jeton, clé, identifiant opaque.
const TOKEN = /\b(?=[A-Za-z0-9_-]*\d)(?=[A-Za-z0-9_-]*[A-Za-z])[A-Za-z0-9_-]{20,}\b/g;
// Paramètres d'adresse : jetons, curseurs, recherches.
const QUERY = /\?[^\s"')]*/g;

/** Message d'erreur débarrassé de ce qui désigne une personne, borné à 500 caractères. */
export function scrubText(value: string): string {
  return value
    .replace(EMAIL, '[e-mail]')
    .replace(BEARER, 'Bearer [jeton]')
    .replace(UUID, '[id]')
    .replace(IPV4, '[ip]')
    .replace(QUERY, '?[retiré]')
    .replace(TOKEN, '[jeton]')
    .slice(0, MAX_LENGTH);
}

function pick(source: unknown, keys: readonly string[]): Record<string, unknown> {
  const out: Record<string, unknown> = {};
  if (typeof source !== 'object' || source === null) return out;
  for (const key of keys) {
    const value = (source as Record<string, unknown>)[key];
    if (value !== undefined) out[key] = typeof value === 'string' ? scrubText(value) : value;
  }
  return out;
}

function scrubFrames(frames: unknown): unknown {
  return Array.isArray(frames) ? frames.map((frame) => pick(frame, KEPT_FRAME_KEYS)) : frames;
}

function scrubException(exception: unknown): unknown {
  if (typeof exception !== 'object' || exception === null) return exception;
  const copy = { ...(exception as Record<string, unknown>) };
  if (typeof copy.value === 'string') copy.value = scrubText(copy.value);
  const stacktrace = copy.stacktrace;
  if (typeof stacktrace === 'object' && stacktrace !== null) {
    copy.stacktrace = { ...(stacktrace as Record<string, unknown>), frames: scrubFrames((stacktrace as Record<string, unknown>).frames) };
  }
  return copy;
}

/** Nettoie un événement d'erreur ; rend le même objet type, sans les champs retirés. */
export function scrubEvent<T extends object>(event: T): T {
  const out: Record<string, unknown> = { ...(event as Record<string, unknown>) };

  delete out.user;
  delete out.request;
  delete out.extra;
  delete out.server_name;
  out.breadcrumbs = [];

  if (typeof out.message === 'string') out.message = scrubText(out.message);
  if (typeof out.transaction === 'string') out.transaction = scrubText(out.transaction);

  if (typeof out.contexts === 'object' && out.contexts !== null) {
    const contexts: Record<string, unknown> = {};
    for (const [name, keys] of Object.entries(KEPT_CONTEXTS)) {
      const context = (out.contexts as Record<string, unknown>)[name];
      if (context !== undefined) contexts[name] = pick(context, keys);
    }
    out.contexts = contexts;
  }

  if (typeof out.tags === 'object' && out.tags !== null) {
    out.tags = pick(out.tags, KEPT_TAGS);
  }

  const exception = out.exception;
  if (typeof exception === 'object' && exception !== null && Array.isArray((exception as Record<string, unknown>).values)) {
    out.exception = { ...(exception as Record<string, unknown>), values: ((exception as Record<string, unknown>).values as unknown[]).map(scrubException) };
  }

  if (typeof out.stacktrace === 'object' && out.stacktrace !== null) {
    out.stacktrace = { ...(out.stacktrace as Record<string, unknown>), frames: scrubFrames((out.stacktrace as Record<string, unknown>).frames) };
  }

  return out as T;
}
