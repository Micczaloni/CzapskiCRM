# CzapskiCRM — React UI

React 19 + TypeScript + Vite. Backend: `../crm-php` (PHP 8 + SQLite).

## Development

From the repo root:

```bash
npm run dev
```

- PHP API: `http://127.0.0.1:8080/`
- React: `http://localhost:5173/`
- Vite proxies `/api` and public PHP routes. Session is HttpOnly + CSRF.

```bash
cd web
npm install
npm run dev
```

## Production build

```bash
npm run build
```

Writes `crm-php/ui/`. Set `CRM_SPA=1` in `.env` when serving the built files from PHP.
