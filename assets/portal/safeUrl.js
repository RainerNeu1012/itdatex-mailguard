const ALLOWED_PROTOCOLS = new Set(['https:', 'http:', 'mailto:']);

export function safeExternalUrl(raw) {
  if (typeof raw !== 'string') return '';
  const value = raw.trim();
  try {
    return ALLOWED_PROTOCOLS.has(new URL(value).protocol) ? value : '';
  } catch {
    return '';
  }
}
