#!/usr/bin/env bash
# ============================================================
# Start lokalny — pilot CRM (tylko 127.0.0.1, nie 0.0.0.0)
# Użycie: bash scripts/start-pilot.sh
# Zatrzymanie: kill $(cat /tmp/crm-pilot.pid)
# ============================================================

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
CRM_ROOT="$(dirname "$SCRIPT_DIR")"        # crm-php/
PROJECT_ROOT="$(dirname "$CRM_ROOT")"     # PROJEKT-CRM/
WEB_ROOT="$PROJECT_ROOT/web"
ENV_FILE="$CRM_ROOT/.env"

PHP_HOST="127.0.0.1"
PHP_PORT="${CRM_PORT:-8080}"
VITE_PORT="${VITE_PORT:-5173}"
PID_FILE="/tmp/crm-pilot.pid"
VITE_PID_FILE="/tmp/crm-vite.pid"

# ── Kolory ───────────────────────────────────────────────────────────────────
RED='\033[0;31m'; GREEN='\033[0;32m'; YELLOW='\033[1;33m'
CYAN='\033[0;36m'; GRAY='\033[0;37m'; RESET='\033[0m'
ok()   { echo -e "  ${GREEN}[OK]${RESET}  $*"; }
err()  { echo -e " ${RED}[ERR]${RESET}  $*"; }
inf()  { echo -e " ${CYAN}[INF]${RESET}  $*"; }
warn() { echo -e "${YELLOW}[WARN]${RESET}  $*"; }

echo ""
echo -e "${CYAN}======================================${RESET}"
echo -e "${CYAN}  CRM PILOT — start lokalny (127.0.0.1)${RESET}"
echo -e "${CYAN}======================================${RESET}"
echo ""

# ── Cleanup przy wyjściu ─────────────────────────────────────────────────────
cleanup() {
    echo ""
    inf "Zatrzymuję serwery..."
    if [[ -f "$PID_FILE" ]]; then
        kill "$(cat "$PID_FILE")" 2>/dev/null && ok "PHP API zatrzymany" || true
        rm -f "$PID_FILE"
    fi
    if [[ -f "$VITE_PID_FILE" ]]; then
        kill "$(cat "$VITE_PID_FILE")" 2>/dev/null && ok "Vite zatrzymany" || true
        rm -f "$VITE_PID_FILE"
    fi
}
trap cleanup EXIT INT TERM

# ── 1. Sprawdź PHP ───────────────────────────────────────────────────────────
inf "Sprawdzam PHP..."
if ! command -v php &>/dev/null; then
    err "PHP nie znaleziony. Zainstaluj PHP 8.1+."
    exit 1
fi
PHP_VER=$(php -r "echo PHP_VERSION;")
ok "PHP $PHP_VER"

# ── 2. Sprawdź .env ──────────────────────────────────────────────────────────
inf "Sprawdzam .env..."
if [[ ! -f "$ENV_FILE" ]]; then
    err ".env nie istnieje: $ENV_FILE"
    warn "Skopiuj .env.example do .env i uzupełnij wartości."
    exit 1
fi
ok ".env znaleziony"

# Wczytaj .env (ignoruj komentarze)
while IFS='=' read -r key val; do
    [[ "$key" =~ ^[[:space:]]*# ]] && continue
    [[ -z "$key" ]] && continue
    key="${key// /}"
    val="${val%%#*}"    # usuń inline komentarz
    val="${val//\"/}"   # usuń cudzysłowy
    val="${val// /}"
    export "$key=$val" 2>/dev/null || true
done < "$ENV_FILE"

# ── 3. Weryfikacja konfiguracji bezpieczeństwa ────────────────────────────────
inf "Weryfikuję konfigurację bezpieczeństwa..."
CONFIG_OK=1

APP_ENV="${APP_ENV:-development}"
if [[ "$APP_ENV" == "production" ]]; then
    ok "APP_ENV=production"
elif [[ "$APP_ENV" == "development" ]]; then
    warn "APP_ENV=development — pilot w trybie deweloperskim (OK dla lokalnego testu)"
else
    warn "APP_ENV=$APP_ENV"
fi

SESSION_SECRET="${SESSION_SECRET:-}"
WEAK_PATTERNS="change-me changeme secret dev local crm-secret password"
IS_WEAK=0
for w in $WEAK_PATTERNS; do
    if [[ "${SESSION_SECRET,,}" == *"$w"* ]]; then IS_WEAK=1; break; fi
done
if [[ -z "$SESSION_SECRET" || $IS_WEAK -eq 1 ]]; then
    err "SESSION_SECRET jest pusty lub domyślny!"
    warn "Wygeneruj: openssl rand -hex 32"
    CONFIG_OK=0
elif [[ ${#SESSION_SECRET} -lt 32 ]]; then
    warn "SESSION_SECRET za krótki (${#SESSION_SECRET} znaków, min 32)"
else
    ok "SESSION_SECRET OK (${#SESSION_SECRET} znaków)"
fi

BACKUP_ENCRYPT="${BACKUP_ENCRYPT:-0}"
BACKUP_ENCRYPT_KEY="${BACKUP_ENCRYPT_KEY:-}"
if [[ "$BACKUP_ENCRYPT" == "1" ]]; then
    if [[ -z "$BACKUP_ENCRYPT_KEY" || ${#BACKUP_ENCRYPT_KEY} -lt 64 ]]; then
        err "BACKUP_ENCRYPT=1 ale BACKUP_ENCRYPT_KEY jest pusty lub za krótki!"
        warn "Wygeneruj: openssl rand -hex 32"
        CONFIG_OK=0
    elif [[ "$BACKUP_ENCRYPT_KEY" == "$SESSION_SECRET" ]]; then
        err "BACKUP_ENCRYPT_KEY == SESSION_SECRET — użyj osobnych kluczy!"
        CONFIG_OK=0
    else
        ok "BACKUP_ENCRYPT=1, klucz OK (${#BACKUP_ENCRYPT_KEY} znaków)"
    fi
else
    warn "BACKUP_ENCRYPT=0 — backupy NIESZYFROWANE (OK dla dev, wymagane=1 dla produkcji)"
fi

if [[ $CONFIG_OK -eq 0 ]]; then
    echo ""
    err "Konfiguracja ma błędy krytyczne. Popraw .env przed startem."
    exit 1
fi

# ── 4. Sprawdź port ──────────────────────────────────────────────────────────
inf "Sprawdzam port $PHP_PORT..."
if ss -tlnp 2>/dev/null | grep -q ":$PHP_PORT " || \
   netstat -tlnp 2>/dev/null | grep -q ":$PHP_PORT "; then
    warn "Port $PHP_PORT może być już zajęty (ss/netstat). Sprawdź ręcznie."
fi

# ── 5. Sprawdź data/ ─────────────────────────────────────────────────────────
DATA_DIR="$CRM_ROOT/data"
if [[ ! -d "$DATA_DIR" ]]; then
    mkdir -p "$DATA_DIR"
    chmod 700 "$DATA_DIR"
    ok "Katalog data/ utworzony"
else
    ok "Katalog data/ istnieje"
fi

# ── 6. Weryfikacja bind — KLUCZOWE ───────────────────────────────────────────
echo ""
echo -e "${CYAN}  BEZPIECZEŃSTWO SIECI${RESET}"
echo -e "${GRAY}  ─────────────────────────────────────────────────────${RESET}"
ok  "PHP API: http://$PHP_HOST:$PHP_PORT (TYLKO localhost)"
inf "Połączenia zewnętrzne do portu $PHP_PORT są niemożliwe."
warn "NIE uruchamiaj z '0.0.0.0:$PHP_PORT' jeśli pilot ma być tylko lokalny!"
echo ""

# ── 7. Start PHP built-in server ─────────────────────────────────────────────
inf "Uruchamiam PHP API na $PHP_HOST:$PHP_PORT..."
cd "$CRM_ROOT"
nohup php -S "$PHP_HOST:$PHP_PORT" index.php \
    > /tmp/crm-php.log 2>&1 &
echo $! > "$PID_FILE"
PHP_PID=$!

sleep 1.5

if kill -0 "$PHP_PID" 2>/dev/null; then
    ok "PHP API działa (PID: $PHP_PID)"
else
    err "PHP API nie startował. Log:"
    cat /tmp/crm-php.log
    exit 1
fi

# Weryfikacja bind — sprawdź czy 127.0.0.1 a nie 0.0.0.0
sleep 0.5
if command -v ss &>/dev/null; then
    BIND_LINE=$(ss -tlnp 2>/dev/null | grep ":$PHP_PORT " || true)
elif command -v netstat &>/dev/null; then
    BIND_LINE=$(netstat -tlnp 2>/dev/null | grep ":$PHP_PORT " || true)
else
    BIND_LINE=""
fi

if [[ -n "$BIND_LINE" ]]; then
    if echo "$BIND_LINE" | grep -q "0\.0\.0\.0"; then
        err "UWAGA: Serwer nasłuchuje na 0.0.0.0:$PHP_PORT (DOSTĘPNY Z ZEWNĄTRZ)!"
        warn "Zatrzymaj i uruchom z jawnym $PHP_HOST."
    elif echo "$BIND_LINE" | grep -q "127\.0\.0\.1"; then
        ok "Potwierdzono: nasłuchuje tylko na 127.0.0.1:$PHP_PORT"
    else
        inf "Bind: $BIND_LINE"
    fi
fi

# ── 8. Opcjonalnie: Vite ─────────────────────────────────────────────────────
echo ""
if [[ -f "$WEB_ROOT/package.json" ]]; then
    inf "Znaleziono frontend React w web/"
    read -rp "  Uruchomić Vite dev server na porcie $VITE_PORT? [T/n]: " START_VITE
    if [[ "${START_VITE:-T}" != "n" && "${START_VITE:-T}" != "N" ]]; then
        cd "$WEB_ROOT"
        nohup npm run dev -- --port "$VITE_PORT" --host 127.0.0.1 \
            > /tmp/crm-vite.log 2>&1 &
        echo $! > "$VITE_PID_FILE"
        sleep 3
        if kill -0 "$(cat "$VITE_PID_FILE")" 2>/dev/null; then
            ok "Vite dev server działa na http://127.0.0.1:$VITE_PORT"
        else
            warn "Vite nie startował — sprawdź /tmp/crm-vite.log"
        fi
        cd "$CRM_ROOT"
    fi
else
    inf "Brak package.json w web/ — pomijam Vite"
fi

# ── 9. Podsumowanie ──────────────────────────────────────────────────────────
echo ""
echo -e "${GREEN}======================================${RESET}"
echo -e "${GREEN}  PILOT URUCHOMIONY${RESET}"
echo -e "${GREEN}======================================${RESET}"
echo ""
echo -e "  PHP API:    ${CYAN}http://127.0.0.1:$PHP_PORT${RESET}"
echo -e "  Frontend:   ${CYAN}http://127.0.0.1:$VITE_PORT${RESET}  (jeśli uruchomiony)"
echo ""
echo -e "  ${CYAN}Testy akceptacyjne:${RESET}"
echo -e "  ${GRAY}ss -tlnp | grep $PHP_PORT   # powinno pokazać 127.0.0.1, nie 0.0.0.0${RESET}"
echo -e "  ${GRAY}curl -s http://127.0.0.1:$PHP_PORT/api/status | python3 -m json.tool${RESET}"
echo -e "  ${GRAY}curl -s http://EXTERNAL_IP:$PHP_PORT/  # powinno zwrócić: Connection refused${RESET}"
echo ""
echo -e "  ${GRAY}Logi PHP:  tail -f /tmp/crm-php.log${RESET}"
echo -e "  ${GRAY}Logi Vite: tail -f /tmp/crm-vite.log${RESET}"
echo -e "  ${GRAY}Stop:      kill \$(cat $PID_FILE)${RESET}"
echo ""

# ── 10. Tail logów PHP ───────────────────────────────────────────────────────
inf "Wyświetlam logi PHP (Ctrl+C aby zatrzymać)..."
tail -f /tmp/crm-php.log
