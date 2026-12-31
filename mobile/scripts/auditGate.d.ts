export type AuditException = { advisory: string; package: string; reason: string; reviewBy: string };
export type AuditLine = { id: string; name: string; severity: string; title: string; reviewBy?: string };
export type AuditResult = { ok: boolean; blocked: AuditLine[]; expired: AuditLine[]; accepted: AuditLine[]; unused: string[] };

export function evaluate(report: unknown, exceptions: AuditException[], today: string): AuditResult;
export function blockingAdvisories(report: unknown): { url: string; name: string; severity: string; title: string }[];
