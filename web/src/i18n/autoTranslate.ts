/**
 * Przełącznik PL / EN bez zewnętrznych skryptów (zgodny z CSP `script-src 'self'`).
 *
 * Źródłowy interfejs jest po polsku. W trybie EN widoczne teksty i atrybuty
 * (placeholder, title, aria-label) są podmieniane według słownika `en.ts`
 * — na bieżąco, także po zmianach renderowanych przez React (MutationObserver).
 * Węzły tekstowe zmieniamy tylko przez `nodeValue`, więc React zachowuje swoje referencje.
 */
import { EN, EN_PATTERNS } from './en';

const STORAGE_KEY = 'crm_ui_lang';
const ATTRS = ['placeholder', 'title', 'aria-label'] as const;
const SKIP_TAGS = new Set(['SCRIPT', 'STYLE', 'NOSCRIPT', 'TEXTAREA', 'INPUT', 'CODE', 'PRE', 'svg', 'SVG']);

export type UiLang = 'pl' | 'en';

/** Ostatnia wartość zapisana przez tłumacza — żeby nie tłumaczyć własnych zmian w kółko. */
const lastText = new WeakMap<Text, string>();
const lastAttr = new WeakMap<Element, Map<string, string>>();
let observer: MutationObserver | null = null;

export function getUiLang(): UiLang {
  try {
    const v = localStorage.getItem(STORAGE_KEY) || localStorage.getItem('crm_lang');
    if (v === 'en' || (typeof v === 'string' && v.startsWith('en'))) return 'en';
  } catch {
    /* ignore */
  }
  return 'pl';
}

export function rememberUiLang(lang: UiLang): void {
  try {
    localStorage.setItem(STORAGE_KEY, lang);
  } catch {
    /* ignore */
  }
}

/** Tłumaczy pojedynczy napis; null = brak tłumaczenia (zostaw oryginał). */
export function translateString(raw: string): string | null {
  // Wieloliniowe notatki (np. „Klient: …\nAdres: …”) — każda linia osobno.
  if (/\n\s*\S/.test(raw.trim()) && EN[raw.replace(/\s+/g, ' ').trim()] === undefined) {
    let changed = false;
    const out = raw.split('\n').map((line) => {
      const t = translateString(line);
      if (t === null) return line;
      changed = true;
      return t;
    });
    return changed ? out.join('\n') : null;
  }
  const norm = raw.replace(/\s+/g, ' ').trim();
  if (!norm || !/[A-Za-zÀ-žĄĆĘŁŃÓŚŹŻąćęłńóśźż]/.test(norm)) return null;
  let out: string | undefined = EN[norm];
  if (out === undefined) {
    for (const [re, rep] of EN_PATTERNS) {
      re.lastIndex = 0;
      if (re.test(norm)) {
        re.lastIndex = 0;
        out = typeof rep === 'string' ? norm.replace(re, rep) : norm.replace(re, rep as (...a: string[]) => string);
        break;
      }
    }
  }
  if (out === undefined || out === norm) return null;
  const lead = /^\s*/.exec(raw)?.[0] ?? '';
  const trail = /\s*$/.exec(raw)?.[0] ?? '';
  return lead + out + trail;
}

function skipped(el: Element | null): boolean {
  for (let e = el; e; e = e.parentElement) {
    if (SKIP_TAGS.has(e.tagName)) return true;
    if (e.getAttribute('translate') === 'no' || e.classList.contains('notranslate')) return true;
    if ((e as HTMLElement).isContentEditable) return true;
  }
  return false;
}

function translateTextNode(n: Text): void {
  const v = n.nodeValue ?? '';
  if (lastText.get(n) === v) return;
  if (skipped(n.parentElement)) return;
  const t = translateString(v);
  if (t !== null && t !== v) {
    lastText.set(n, t);
    n.nodeValue = t;
  }
}

function translateAttrs(el: Element): void {
  for (const a of ATTRS) {
    const v = el.getAttribute(a);
    if (!v) continue;
    const mem = lastAttr.get(el);
    if (mem?.get(a) === v) continue;
    const t = translateString(v);
    if (t !== null && t !== v) {
      const m = mem ?? new Map<string, string>();
      m.set(a, t);
      lastAttr.set(el, m);
      el.setAttribute(a, t);
    }
  }
}

function translateTree(root: Node): void {
  if (root.nodeType === Node.TEXT_NODE) {
    translateTextNode(root as Text);
    return;
  }
  if (root.nodeType !== Node.ELEMENT_NODE) return;
  const el = root as Element;
  if (skipped(el)) return;
  translateAttrs(el);
  const walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT | NodeFilter.SHOW_ELEMENT);
  let n: Node | null;
  while ((n = walker.nextNode())) {
    if (n.nodeType === Node.TEXT_NODE) translateTextNode(n as Text);
    else translateAttrs(n as Element);
  }
}

function startObserver(): void {
  if (observer || typeof MutationObserver === 'undefined') return;
  observer = new MutationObserver((records) => {
    for (const r of records) {
      if (r.type === 'characterData') translateTextNode(r.target as Text);
      else if (r.type === 'attributes') translateAttrs(r.target as Element);
      else r.addedNodes.forEach((n) => translateTree(n));
    }
  });
  observer.observe(document.body, {
    subtree: true,
    childList: true,
    characterData: true,
    attributes: true,
    attributeFilter: [...ATTRS],
  });
}

function translateDocumentTitle(): void {
  const t = translateString(document.title);
  if (t) document.title = t;
}

/** Przełącz język. EN → na żywo; powrót do PL → przeładowanie (przywraca oryginalne teksty). */
export async function applyUiLanguage(lang: UiLang): Promise<void> {
  rememberUiLang(lang);
  document.documentElement.lang = lang;
  if (lang === 'pl') {
    if (observer) window.location.reload();
    return;
  }
  translateTree(document.body);
  translateDocumentTitle();
  startObserver();
}

/** Wywołaj raz po starcie aplikacji. */
export function bootAutoTranslate(): void {
  const lang = getUiLang();
  document.documentElement.lang = lang;
  if (lang === 'en') {
    translateTree(document.body);
    translateDocumentTitle();
    startObserver();
  }
}
