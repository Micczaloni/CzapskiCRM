Runtime directory for CzapskiCRM — do not commit crm.sqlite, backups, or keys.

crm.sqlite              — database (chmod 600), created on first run
backups/                — encrypted backups if enabled
cache/                  — safe to delete
ratelimit/              — safe to delete
files/                  — uploads
audit-key.bin           — auto-generated HMAC key (never commit)
www-sources.json        — local host→owner map (copy from www-sources.example.json)

Created automatically on first local run.
