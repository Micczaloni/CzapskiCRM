# CzapskiCRM

**PL:** Demo CRM sprzedażowego — React + TypeScript (`web/`) i PHP 8 + SQLite (`crm-php/`).  
Czysta kopia portfolio: bez danych klientów, bez sekretów, bez nazw prawdziwych firm.

**EN:** Sales CRM demo — React + TypeScript UI and a PHP 8 + SQLite API.  
Sanitized portfolio snapshot: no customer data, no secrets, no real company names.

**Live demo:** https://test.stworzmystrone.pl — login on request; UI language switch PL / EN in the top bar.

> Not a production system. Anyone can self-register at `/register` as admin (demo). Set `PUBLIC_REGISTER=0` to disable.

## Stack

| Layer | Tech | Role |
|-------|------|------|
| UI | React 19 + Vite (`web/`) | Views, navigation, forms |
| API | PHP 8 (`crm-php/`) | Session, RBAC, CSRF, SQLite |
| Data | SQLite `crm-php/data/crm.sqlite` | Created on first run (gitignored) |

## Local setup

```bash
git clone https://github.com/Micczaloni/CzapskiCRM.git
cd CzapskiCRM

cd crm-php
cp .env.example .env          # Windows: copy .env.example .env

cd ../web
npm install

cd ..
npm run dev
```

- UI: http://localhost:5173/
- API: http://127.0.0.1:8080/

Open **http://localhost:5173/register** to create an admin account (optional sample leads). Every signup gets the admin role for local demo testing.

## Build

```bash
npm run build
```

Output: `crm-php/ui/`.

## Security

Do **not** commit `crm-php/.env` or `crm-php/data/`.

## License

MIT — see [LICENSE](LICENSE).
