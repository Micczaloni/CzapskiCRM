# CzapskiCRM — PHP API

PHP 8 + SQLite. UI is React (`../web/`, build output in `ui/`). No Node.js required on the server.

## Local

```bash
cd crm-php
cp .env.example .env
# SESSION_SECRET + SESSION_SECURE=0 on localhost
php -S 127.0.0.1:8080
```

Or from the repo root: `npm run dev` (PHP :8080 + Vite :5173).

Create the first admin on an empty database:

```bash
php scripts/bootstrap-local-admin.php
```

Login: `admin@example.com` / `local-crm-demo`

## Features

Login, leads (filters, checklist, survey, comments), contacts, notifications, users (admin), analytics, audit log, PWA / offline, password reset (SMTP).
