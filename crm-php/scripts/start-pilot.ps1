# ============================================================
# Start lokalny — pilot CRM (tylko 127.0.0.1, nie 0.0.0.0)
# Uruchom z katalogu crm-php\: powershell -ExecutionPolicy Bypass -File scripts\start-pilot.ps1
# ============================================================

$ErrorActionPreference = 'Stop'

# ── Ścieżki ──────────────────────────────────────────────────────────────────
$ScriptDir  = Split-Path -Parent $MyInvocation.MyCommand.Path
$CrmRoot    = Split-Path -Parent $ScriptDir     # crm-php/
$ProjectRoot = Split-Path -Parent $CrmRoot      # PROJEKT-CRM/
$WebRoot    = Join-Path $ProjectRoot "web"
$EnvFile    = Join-Path $CrmRoot ".env"

$PHP_HOST   = "127.0.0.1"
$PHP_PORT   = "8080"
$VITE_PORT  = "5173"

# ── Kolory ───────────────────────────────────────────────────────────────────
function Write-Ok  ($msg) { Write-Host "  [OK]  $msg" -ForegroundColor Green }
function Write-Err ($msg) { Write-Host " [ERR]  $msg" -ForegroundColor Red }
function Write-Inf ($msg) { Write-Host " [INF]  $msg" -ForegroundColor Cyan }
function Write-Warn($msg) { Write-Host "[WARN]  $msg" -ForegroundColor Yellow }

Write-Host ""
Write-Host "======================================" -ForegroundColor Cyan
Write-Host "  CRM PILOT — start lokalny (127.0.0.1)" -ForegroundColor Cyan
Write-Host "======================================" -ForegroundColor Cyan
Write-Host ""

# ── 1. Sprawdź PHP ───────────────────────────────────────────────────────────
Write-Inf "Sprawdzam PHP..."
try {
    $phpVer = php -r "echo PHP_VERSION;" 2>&1
    Write-Ok "PHP $phpVer"
} catch {
    Write-Err "PHP nie znaleziony. Zainstaluj PHP 8.1+ i dodaj do PATH."
    exit 1
}

# ── 2. Sprawdź .env ──────────────────────────────────────────────────────────
Write-Inf "Sprawdzam .env..."
if (-not (Test-Path $EnvFile)) {
    Write-Err ".env nie istnieje w $CrmRoot"
    Write-Warn "Skopiuj .env.example do .env i uzupełnij wartości."
    exit 1
}
Write-Ok ".env znaleziony"

# Wczytaj .env do zmiennych
$envVars = @{}
Get-Content $EnvFile | Where-Object { $_ -match '^\s*([^#][^=]+)=(.*)$' } | ForEach-Object {
    $parts = $_ -split '=', 2
    $envVars[$parts[0].Trim()] = $parts[1].Trim()
}

# ── 3. Weryfikacja konfiguracji bezpieczeństwa ────────────────────────────────
Write-Inf "Weryfikuję konfigurację bezpieczeństwa..."
$ok = $true

# APP_ENV
$appEnv = $envVars['APP_ENV']
if ($appEnv -eq 'production') {
    Write-Ok "APP_ENV=production"
} elseif ($appEnv -eq 'development') {
    Write-Warn "APP_ENV=development — pilot w trybie deweloperskim (OK dla lokalnego testu)"
} else {
    Write-Warn "APP_ENV=$appEnv — nieznana wartość"
}

# SESSION_SECRET
$sessionSecret = $envVars['SESSION_SECRET']
if (-not $sessionSecret -or $sessionSecret -match '^(change-me|changeme|secret|dev|local|crm-secret)') {
    Write-Err "SESSION_SECRET jest pusty lub domyślny!"
    Write-Warn "Wygeneruj: php -r `"echo bin2hex(random_bytes(32)), PHP_EOL;`""
    $ok = $false
} elseif ($sessionSecret.Length -lt 32) {
    Write-Warn "SESSION_SECRET za krotki (${($sessionSecret.Length)} znaków, min 32)"
} else {
    Write-Ok "SESSION_SECRET OK ($($sessionSecret.Length) znaków)"
}

# BACKUP_ENCRYPT
$backupEncrypt = $envVars['BACKUP_ENCRYPT']
$backupKey     = $envVars['BACKUP_ENCRYPT_KEY']
if ($backupEncrypt -eq '1') {
    if (-not $backupKey -or $backupKey.Length -lt 64) {
        Write-Err "BACKUP_ENCRYPT=1 ale BACKUP_ENCRYPT_KEY jest pusty lub za krótki!"
        Write-Warn "Wygeneruj: openssl rand -hex 32"
        $ok = $false
    } elseif ($backupKey -eq $sessionSecret) {
        Write-Err "BACKUP_ENCRYPT_KEY == SESSION_SECRET — użyj osobnych kluczy!"
        $ok = $false
    } else {
        Write-Ok "BACKUP_ENCRYPT=1, klucz OK ($($backupKey.Length) znaków)"
    }
} else {
    Write-Warn "BACKUP_ENCRYPT=0 — backupy NIESZYFROWANE (OK dla dev, wymagane=1 dla produkcji)"
}

if (-not $ok) {
    Write-Host ""
    Write-Err "Konfiguracja ma błędy. Popraw .env przed startem."
    exit 1
}

# ── 4. Sprawdź port ──────────────────────────────────────────────────────────
Write-Inf "Sprawdzam port $PHP_PORT..."
$portInUse = netstat -an 2>$null | Select-String "[:.]$PHP_PORT\s+LISTEN"
if ($portInUse) {
    Write-Warn "Port $PHP_PORT jest już zajęty. Zatrzymaj obecny serwer lub zmień PHP_PORT w skrypcie."
    # Nie przerywamy — może to poprzednia instancja tego skryptu
}

# ── 5. Sprawdź czy data/ istnieje ───────────────────────────────────────────
$dataDir = Join-Path $CrmRoot "data"
if (-not (Test-Path $dataDir)) {
    New-Item -ItemType Directory -Path $dataDir | Out-Null
    Write-Ok "Katalog data/ utworzony"
} else {
    Write-Ok "Katalog data/ istnieje"
}

# ── 6. Weryfikacja bind — KLUCZOWE ───────────────────────────────────────────
Write-Host ""
Write-Host "  BEZPIECZENSTWO SIECI" -ForegroundColor Cyan
Write-Host "  ─────────────────────────────────────────────────────" -ForegroundColor DarkGray
Write-Ok  "PHP API: http://$PHP_HOST`:$PHP_PORT (TYLKO localhost)"
Write-Inf "Zewnetrzne polaczenia do portu $PHP_PORT sa niemozliwe z zewnatrz."
Write-Warn "NIE uruchamiaj z '0.0.0.0:$PHP_PORT' jesli pilot ma byc tylko lokalny!"
Write-Host ""

# ── 7. Start PHP built-in server ─────────────────────────────────────────────
Write-Inf "Uruchamiam PHP API na $PHP_HOST`:$PHP_PORT..."
$phpJob = Start-Job -ScriptBlock {
    param($root, $host_, $port)
    Set-Location $root
    php -S "$host_`:$port" index.php 2>&1
} -ArgumentList $CrmRoot, $PHP_HOST, $PHP_PORT

Start-Sleep -Seconds 2

# Sprawdź czy job wciąż działa
if ($phpJob.State -eq 'Running') {
    Write-Ok "PHP API dziala (PID job: $($phpJob.Id))"
} else {
    $output = Receive-Job $phpJob
    Write-Err "PHP API nie startowal!"
    Write-Host $output -ForegroundColor Red
    exit 1
}

# Weryfikacja: czy nasłuchuje na 127.0.0.1 a NIE na 0.0.0.0
Start-Sleep -Milliseconds 500
$listening = netstat -an 2>$null | Select-String "[:.]$PHP_PORT\s+LISTEN"
if ($listening) {
    $bindLine = $listening.ToString().Trim()
    if ($bindLine -match "0\.0\.0\.0") {
        Write-Err "UWAGA: Serwer nasluchuje na 0.0.0.0:$PHP_PORT (DOSTEPNY Z ZEWNATRZ)!"
        Write-Warn "Zatrzymaj i uruchom ponownie z jawnym 127.0.0.1."
    } elseif ($bindLine -match "127\.0\.0\.1") {
        Write-Ok "Potwierdzono: nasluchuje tylko na 127.0.0.1:$PHP_PORT"
    } else {
        Write-Inf "Bind: $bindLine"
    }
}

# ── 8. Opcjonalnie: uruchom frontend Vite ────────────────────────────────────
Write-Host ""
if (Test-Path (Join-Path $WebRoot "package.json")) {
    Write-Inf "Znaleziono frontend React w web/"
    $startVite = Read-Host "  Uruchomic Vite dev server na porcie $VITE_PORT? [T/n]"
    if ($startVite -ne 'n' -and $startVite -ne 'N') {
        $viteJob = Start-Job -ScriptBlock {
            param($webRoot, $port)
            Set-Location $webRoot
            npm run dev -- --port $port --host 127.0.0.1 2>&1
        } -ArgumentList $WebRoot, $VITE_PORT
        Start-Sleep -Seconds 3
        if ($viteJob.State -eq 'Running') {
            Write-Ok "Vite dev server dziala na http://127.0.0.1:$VITE_PORT"
        } else {
            $out = Receive-Job $viteJob
            Write-Warn "Vite nie startowal: $out"
        }
    }
} else {
    Write-Inf "Brak package.json w web/ — pomijam Vite"
}

# ── 9. Podsumowanie ──────────────────────────────────────────────────────────
Write-Host ""
Write-Host "======================================" -ForegroundColor Green
Write-Host "  PILOT URUCHOMIONY" -ForegroundColor Green
Write-Host "======================================" -ForegroundColor Green
Write-Host ""
Write-Host "  PHP API:     http://127.0.0.1:$PHP_PORT" -ForegroundColor White
Write-Host "  Frontend:   http://127.0.0.1:$VITE_PORT  (jesli uruchomiony)" -ForegroundColor White
Write-Host ""
Write-Host "  Testy akceptacyjne:" -ForegroundColor Cyan
Write-Host "  netstat -an | findstr $PHP_PORT   <- powinno pokazac 127.0.0.1 nie 0.0.0.0" -ForegroundColor DarkGray
Write-Host "  curl http://127.0.0.1:$PHP_PORT/api/status" -ForegroundColor DarkGray
Write-Host ""
Write-Host "  Zatrzymaj: Stop-Job $($phpJob.Id); Remove-Job $($phpJob.Id)" -ForegroundColor DarkGray
Write-Host "  Lub nacisnij Ctrl+C aby zakonczyc ten skrypt" -ForegroundColor DarkGray
Write-Host ""

# ── 10. Czekaj i pokazuj logi ────────────────────────────────────────────────
Write-Inf "Wyswietlam logi PHP (Ctrl+C aby zatrzymac)..."
try {
    while ($true) {
        $out = Receive-Job $phpJob
        if ($out) { Write-Host $out -ForegroundColor DarkGray }
        if ($phpJob.State -ne 'Running') {
            Write-Err "PHP API zatrzymal sie nieoczekiwanie!"
            break
        }
        Start-Sleep -Seconds 1
    }
} finally {
    Write-Inf "Zatrzymuje serwery..."
    Stop-Job $phpJob -ErrorAction SilentlyContinue
    Remove-Job $phpJob -ErrorAction SilentlyContinue
    if ($viteJob) {
        Stop-Job $viteJob -ErrorAction SilentlyContinue
        Remove-Job $viteJob -ErrorAction SilentlyContinue
    }
    Write-Ok "Zatrzymano."
}
