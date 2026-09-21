/**
 * Local dev: PHP API (:8080) + React Vite (:5173).
 * Finds php.exe (PATH, then common XAMPP/Laragon paths).
 */
import { spawn } from 'node:child_process';
import { existsSync, readdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const appDir = join(root, 'crm-php');
const webDir = join(root, 'web');
const port = process.env.PORT || '8080';
const host = process.env.HOST || '127.0.0.1';

const candidates = [
  process.env.PHP_BIN,
  'C:\\xampp\\php\\php.exe',
  'C:\\tools\\php\\php.exe',
  'C:\\php\\php.exe',
].filter(Boolean);

function findPhp() {
  for (const c of candidates) {
    if (existsSync(c)) return c;
  }
  const laragonBase = 'C:\\laragon\\bin\\php';
  if (existsSync(laragonBase)) {
    for (const name of readdirSync(laragonBase)) {
      const p = join(laragonBase, name, 'php.exe');
      if (existsSync(p)) return p;
    }
  }
  return 'php';
}

const php = findPhp();
if (php !== 'php' && !existsSync(php)) {
  console.error(`[dev] PHP_BIN nie istnieje: ${php}`);
  process.exit(1);
}

if (!existsSync(join(appDir, 'index.php'))) {
  console.error('[dev] Brak crm-php/index.php — zły katalog projektu?');
  process.exit(1);
}

if (!existsSync(join(appDir, '.env'))) {
  console.warn('[dev] Brak crm-php/.env — skopiuj z .env.example przed logowaniem.');
}

if (!existsSync(join(webDir, 'node_modules'))) {
  console.warn('[dev] Brak web/node_modules — uruchom: cd web && npm install');
}

const children = [];

function start(name, cmd, args, cwd, extraEnv = {}) {
  console.log(`[dev] start ${name}`);
  const child = spawn(cmd, args, {
    cwd,
    stdio: 'inherit',
    shell: process.platform === 'win32',
    env: { ...process.env, ...extraEnv },
  });
  child.on('error', (err) => {
    console.error(`[dev] ${name}: ${err.message}`);
    process.exit(1);
  });
  children.push(child);
  return child;
}

console.log(`[dev] PHP API: http://${host}:${port}/`);
console.log(`[dev] React UI: http://localhost:5173/  ← otwieraj to (nie samo :${port})`);
console.log(`[dev] Style: Vite serwuje crm-php/assets/*.css z dysku (smoke w logu Vite)`);
console.log(`[dev] Ctrl+C = stop obu`);

start('php', php, ['-S', `${host}:${port}`, 'router.php'], appDir);

if (existsSync(join(webDir, 'package.json'))) {
  start('vite', 'npm', ['run', 'dev'], webDir);
}

function shutdown() {
  for (const c of children) {
    try {
      c.kill();
    } catch {
      /* ignore */
    }
  }
  process.exit(0);
}

process.on('SIGINT', shutdown);
process.on('SIGTERM', shutdown);
