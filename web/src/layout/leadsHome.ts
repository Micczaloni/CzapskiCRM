const LAST_PIPELINE_KEY = 'crm_last_pipeline';

export function readLastPipeline(): string {
  try {
    const slug = localStorage.getItem(LAST_PIPELINE_KEY) || '';
    if (/^[a-z0-9\-]+$/.test(slug) && slug !== 'www') {
      return slug;
    }
  } catch {
    /* ignore */
  }
  return 'consulting';
}

export function rememberPipeline(slug: string): void {
  if (!/^[a-z0-9\-]+$/.test(slug) || slug === 'www') return;
  try {
    localStorage.setItem(LAST_PIPELINE_KEY, slug);
  } catch {
    /* ignore */
  }
}

export function leadsHomePath(): string {
  return `/deals/${readLastPipeline()}`;
}
