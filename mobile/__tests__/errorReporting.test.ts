// Suivi d'erreurs (Sentry) de l'application : FERMÉ tant qu'aucune clé n'est posée, région UE seulement, rien qui désigne une personne.
// Le paquet natif est remplacé par un double : aucun appareil ici, on vérifie ce que NOUS lui demandons et ce que nous retirons.

import { initErrorReporting, isErrorReportingEnabled, parseDsn, resetErrorReportingForTests } from '../src/observability/errorReporting';
import { scrubEvent, scrubText } from '../src/observability/scrub';

const mockInit = jest.fn();
jest.mock('@sentry/react-native', () => ({ init: (...args: unknown[]) => mockInit(...args) }));

const EU_DSN = 'https://0123456789abcdef0123456789abcdef@o4500000000000000.ingest.de.sentry.io/4500000000000001';

beforeEach(() => {
  mockInit.mockReset();
  resetErrorReportingForTests();
  delete process.env.EXPO_PUBLIC_SENTRY_DSN;
});

describe('clé (DSN) : fermé par défaut, région UE seulement', () => {
  it('sans clé, rien ne démarre et le paquet n’est même pas chargé', () => {
    expect(initErrorReporting('')).toBe(false);
    expect(initErrorReporting(undefined)).toBe(false);
    expect(initErrorReporting('   ')).toBe(false);
    expect(mockInit).not.toHaveBeenCalled();
    expect(isErrorReportingEnabled()).toBe(false);
  });

  it.each([
    ['région États-Unis', 'https://0123456789abcdef0123456789abcdef@o1.ingest.us.sentry.io/2'],
    ['ancien hôte sans région', 'https://0123456789abcdef0123456789abcdef@o1.ingest.sentry.io/2'],
    ['hôte étranger qui imite Sentry', 'https://0123456789abcdef0123456789abcdef@o1.ingest.de.sentry.io.evil.example/2'],
    ['http sans chiffrement', 'http://0123456789abcdef0123456789abcdef@o1.ingest.de.sentry.io/2'],
    ['sans clé publique', 'https://o1.ingest.de.sentry.io/2'],
    ['identifiant de projet absent', 'https://0123456789abcdef0123456789abcdef@o1.ingest.de.sentry.io/'],
    ['chemin en plus', 'https://0123456789abcdef0123456789abcdef@o1.ingest.de.sentry.io/2/extra'],
    ['texte quelconque', 'pas une adresse'],
  ])('clé refusée, rien ne démarre : %s', (_label, dsn) => {
    expect(parseDsn(dsn)).toBeNull();
    expect(initErrorReporting(dsn)).toBe(false);
    expect(mockInit).not.toHaveBeenCalled();
  });

  it('une clé de la région UE est acceptée', () => {
    expect(parseDsn(` ${EU_DSN} `)).toBe(EU_DSN);
  });

  it('lit EXPO_PUBLIC_SENTRY_DSN par défaut', () => {
    process.env.EXPO_PUBLIC_SENTRY_DSN = EU_DSN;
    expect(initErrorReporting()).toBe(true);
    expect(mockInit).toHaveBeenCalledTimes(1);
  });
});

describe('réglages donnés à Sentry', () => {
  it('coupe tout ce qui n’est pas un rapport d’erreur, et branche le nettoyage', () => {
    expect(initErrorReporting(EU_DSN)).toBe(true);

    const options = mockInit.mock.calls[0]![0] as Record<string, unknown>;
    expect(options).toMatchObject({
      dsn: EU_DSN,
      sendDefaultPii: false,
      tracesSampleRate: 0,
      enableAutoSessionTracking: false,
      attachScreenshot: false,
      attachViewHierarchy: false,
      maxBreadcrumbs: 0,
      enableCaptureFailedRequests: false,
    });
    expect(options.beforeSend).toBe(scrubEvent);
    expect((options.beforeBreadcrumb as () => unknown)()).toBeNull();
    expect(options).not.toHaveProperty('debug');
    expect(isErrorReportingEnabled()).toBe(true);
  });

  it('ne démarre qu’une fois', () => {
    initErrorReporting(EU_DSN);
    initErrorReporting(EU_DSN);
    expect(mockInit).toHaveBeenCalledTimes(1);
  });
});

describe('nettoyage d’un événement avant envoi', () => {
  it('retire compte, requête, miettes, données libres, nom de l’appareil et variables de la pile', () => {
    const event = {
      user: { id: '42', email: 'awa@example.test', ip_address: '1.2.3.4' },
      request: { url: 'https://api.ayelo.fr/api/v1/me?token=secret', headers: { Authorization: 'Bearer abc' }, data: { body: 'texte privé' } },
      breadcrumbs: [{ message: 'tap sur Envoyer' }],
      extra: { brouillon: 'Salut toi' },
      server_name: 'iPhone de Awa',
      contexts: {
        os: { name: 'Android', version: '15' },
        device: { name: 'Pixel de Awa', model: 'Pixel 9', family: 'Pixel', simulator: false, storage_size: 1 },
        app: { app_name: 'Ayelo', app_version: '0.1.0' },
        react_native_context: { js_engine: 'hermes' },
        custom: { pseudo: 'Awa' },
        culture: { locale: 'fr-FR', timezone: 'Europe/Paris' },
      },
      tags: { area: 'messages', pseudo: 'Awa', 'event.origin': 'javascript' },
      exception: {
        values: [
          {
            type: 'TypeError',
            value: 'Cannot read properties of undefined (reading "body")',
            stacktrace: {
              frames: [{ filename: 'app:///index.bundle', function: 'send', lineno: 12, colno: 4, vars: { texte: 'Salut' }, context_line: 'const x = "secret"', pre_context: ['a'], post_context: ['b'] }],
            },
          },
        ],
      },
    };

    const out = scrubEvent(event);

    expect(out).not.toHaveProperty('user');
    expect(out).not.toHaveProperty('request');
    expect(out).not.toHaveProperty('extra');
    expect(out).not.toHaveProperty('server_name');
    expect(out.breadcrumbs).toEqual([]);
    expect(out.contexts).toEqual({
      os: { name: 'Android', version: '15' },
      device: { model: 'Pixel 9', family: 'Pixel', simulator: false },
      app: { app_name: 'Ayelo', app_version: '0.1.0' },
    });
    expect(out.tags).toEqual({ area: 'messages' });
    const frame = out.exception?.values?.[0]?.stacktrace?.frames?.[0];
    expect(frame).toEqual({ filename: 'app:///index.bundle', function: 'send', lineno: 12, colno: 4 });
    expect(out.exception?.values?.[0]).toMatchObject({ type: 'TypeError', value: 'Cannot read properties of undefined (reading "body")' });
    expect(JSON.stringify(out)).not.toMatch(/awa|secret|Salut|Pixel de/i);
  });

  it('masque adresses e-mail, identifiants, jetons et adresses IP dans un message d’erreur', () => {
    const uuid = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';
    const out = scrubEvent({
      message: `Échec pour awa@example.test (${uuid}) depuis 203.0.113.7 avec Bearer abcdef0123456789 et 1|AbCdEf0123456789XyZ0123456789`,
      exception: { values: [{ type: 'Error', value: `GET https://api.ayelo.fr/api/v1/conversations/${uuid}/messages?cursor=abc&token=zzz a échoué` }] },
    });

    const text = JSON.stringify(out);
    expect(text).not.toContain('awa@example.test');
    expect(text).not.toContain(uuid);
    expect(text).not.toContain('203.0.113.7');
    expect(text).not.toContain('abcdef0123456789');
    expect(text).not.toContain('cursor=abc');
    expect(text).not.toContain('token=zzz');
    expect(out.exception?.values?.[0]?.value).toContain('/api/v1/conversations/');
  });

  it('coupe les messages trop longs, sans rien y ajouter de personnel', () => {
    expect(scrubText('x'.repeat(2000)).length).toBeLessThanOrEqual(500);
  });

  it('un événement sans rien de tout cela traverse sans erreur', () => {
    expect(scrubEvent({})).toEqual({ breadcrumbs: [] });
  });
});
