import { existsSync, createReadStream, statSync } from 'node:fs';
import { extname, join, normalize, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import { defineConfig, type Plugin, type ProxyOptions } from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';

const php = 'http://127.0.0.1:8080';
const phpRoot = normalize(join(fileURLToPath(new URL('.', import.meta.url)), '..', 'crm-php'));
const phpAssets = join(phpRoot, 'assets');
const phpRootPrefix = phpRoot.endsWith(sep) ? phpRoot : phpRoot + sep;

const MIME: Record<string, string> = {
  '.css': 'text/css; charset=utf-8',
  '.js': 'text/javascript; charset=utf-8',
  '.svg': 'image/svg+xml',
  '.png': 'image/png',
  '.woff2': 'font/woff2',
  '.json': 'application/json',
  '.webmanifest': 'application/manifest+json',
};

/**
 * Design CSS lives in crm-php/assets (not Vite). Serve it from disk on :5173.
 * Never fall through to SPA HTML for /assets/* — that made localhost look "naked"
 * (browser got index.html with Content-Type text/css → 0 rules).
 */
function serveCrmAssets(): Plugin {
  return {
    name: 'serve-crm-php-assets',
    configureServer(server) {
      const crmCss = join(phpAssets, 'crm.css');
      if (!existsSync(crmCss)) {
        server.config.logger.error(
          `[crm] Brak ${crmCss} — UI na :5173 będzie bez styli. Sprawdź drzewo crm-php/assets.`,
        );
      }

      server.middlewares.use((req, res, next) => {
        const raw = (req.url || '').split('?')[0] || '';
        let disk: string | null = null;
        let mustOwn = false;

        if (raw.startsWith('/assets/')) {
          mustOwn = true;
          disk = join(phpAssets, decodeURIComponent(raw.slice('/assets/'.length)));
        } else if (raw === '/favicon.svg' || raw === '/favicon.png' || raw === '/favicon.ico') {
          mustOwn = true;
          disk = raw === '/favicon.svg'
            ? join(phpRoot, 'favicon.svg')
            : join(phpRoot, raw === '/favicon.ico' ? 'favicon.png' : 'favicon.png');
        } else if (raw === '/manifest.webmanifest') {
          mustOwn = true;
          disk = join(phpRoot, 'manifest.webmanifest');
        }

        if (!disk) return next();

        const safe = normalize(disk);
        const underRoot = safe === phpRoot || safe.startsWith(phpRootPrefix);
        if (!underRoot) {
          res.statusCode = 403;
          res.end('Forbidden');
          return;
        }

        if (!existsSync(safe) || !statSync(safe).isFile()) {
          // Critical: do NOT next() → SPA would return index.html as "CSS".
          if (mustOwn) {
            res.statusCode = 404;
            res.setHeader('Content-Type', 'text/plain; charset=utf-8');
            res.end(`Missing CRM asset: ${raw}`);
            return;
          }
          return next();
        }

        res.setHeader('Content-Type', MIME[extname(safe).toLowerCase()] || 'application/octet-stream');
        res.setHeader('Cache-Control', 'no-store');
        createReadStream(safe).pipe(res);
      });

      server.httpServer?.once('listening', () => {
        const log = server.config.logger;
        if (existsSync(crmCss)) {
          const n = statSync(crmCss).size;
          if (n < 1000) {
            log.error(`[crm] crm.css za mały (${n} B) — UI może być bez styli`);
          } else {
            log.info(`[crm] crm-php/assets/crm.css na dysku OK (${n} B)`);
          }
        }
        // HTTP smoke (best-effort): Vite bywa IPv6/`localhost`; nie blokuj DEV przy ECONNREFUSED.
        const addr = server.httpServer?.address();
        const port = typeof addr === 'object' && addr ? addr.port : 5173;
        setTimeout(() => {
          void import('node:http').then(({ default: http }) => {
            const tryHost = (host: string, onFail: () => void) => {
              http
                .get(`http://${host}:${port}/assets/crm.css`, (res) => {
                  const chunks: Buffer[] = [];
                  res.on('data', (c) => chunks.push(c as Buffer));
                  res.on('end', () => {
                    const body = Buffer.concat(chunks).toString('utf8');
                    const html = body.trimStart().startsWith('<!');
                    const ct = String(res.headers['content-type'] || '');
                    if (res.statusCode !== 200 || html || !ct.includes('text/css')) {
                      log.error(
                        `[crm] Smoke HTTP FAILED (${host}: status=${res.statusCode}, ct=${ct}, html=${html})`,
                      );
                    } else {
                      log.info(`[crm] Smoke HTTP /assets/crm.css OK (${body.length} B)`);
                    }
                  });
                })
                .on('error', () => onFail());
            };
            tryHost('127.0.0.1', () => tryHost('localhost', () => log.warn('[crm] Smoke HTTP: pominięty (port jeszcze nie gotowy)')));
          });
        }, 500);
      });
    },
  };
}

/** PHP-only paths. SPA routes must NOT be listed here or Vite steals them. */
const phpPrefixes = [
  '/api',
  '/backup/download',
  '/polityka-prywatnosci',
  '/privacy',
  '/f',
  '/audyt-pv',
  '/downloads',
  '/forms',
  '/sw.js',
];

const phpProxy: Record<string, ProxyOptions> = {};
for (const prefix of phpPrefixes) {
  phpProxy[prefix] = {
    target: php,
    changeOrigin: false,
  };
}

export default defineConfig(({ command }) => ({
  plugins: [react(), tailwindcss(), serveCrmAssets()],
  // Tailwind v4 via plugin — nie ładuj PostCSS z katalogu nadrzędnego monorepo.
  css: {
    postcss: {
      plugins: [],
    },
  },
  base: command === 'build' ? '/ui/' : '/',
  build: {
    outDir: '../crm-php/ui',
    emptyOutDir: true,
    assetsDir: 'assets',
  },
  server: {
    port: 5173,
    strictPort: true,
    proxy: phpProxy,
  },
}));
