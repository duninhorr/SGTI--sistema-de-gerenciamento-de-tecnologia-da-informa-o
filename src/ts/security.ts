import type { SgtiFetchOptions } from './types';

const HTML_ESCAPE_MAP: Record<string, string> = {
  '&': '&amp;',
  '<': '&lt;',
  '>': '&gt;',
  '"': '&quot;',
  "'": '&#39;',
  '`': '&#96;',
};

export function escapeHtml(input: unknown): string {
  if (input === null || input === undefined) {
    return '';
  }
  return String(input).replace(/[&<>"'`]/g, (ch) => HTML_ESCAPE_MAP[ch] ?? ch);
}

export function sanitizeHtml(dirty: string): string {
  if (typeof window !== 'undefined' && window.DOMPurify) {
    return window.DOMPurify.sanitize(dirty, { USE_PROFILES: { html: true } });
  }
  return escapeHtml(dirty);
}

export function getCsrfToken(): string {
  const meta = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]');
  return meta?.content?.trim() ?? '';
}

export async function sgtiFetch(url: string, options: SgtiFetchOptions = {}): Promise<Response> {
  const { timeoutMs = 15000, headers, ...rest } = options;
  const controller = new AbortController();
  const timer = window.setTimeout(() => controller.abort(), timeoutMs);

  const mergedHeaders = new Headers(headers ?? {});
  if (!mergedHeaders.has('X-Requested-With')) {
    mergedHeaders.set('X-Requested-With', 'XMLHttpRequest');
  }
  const csrf = getCsrfToken();
  if (csrf && !mergedHeaders.has('X-CSRF-Token')) {
    mergedHeaders.set('X-CSRF-Token', csrf);
  }

  try {
    return await window.fetch(url, {
      ...rest,
      headers: mergedHeaders,
      signal: controller.signal,
    });
  } finally {
    window.clearTimeout(timer);
  }
}
