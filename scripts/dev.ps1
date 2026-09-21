# Local DEV — Node/PHP z D:\PROJEKTY_D\_tools (gdy nie ma npm w PATH)
$ErrorActionPreference = 'Stop'
$repo = Split-Path -Parent $PSScriptRoot
$workspace = Split-Path -Parent $repo
$nodeCandidates = @(
  (Join-Path $workspace '_tools\node'),
  (Join-Path $repo '_tools\node')
)
$phpCandidates = @(
  (Join-Path $workspace '_tools\php\php.exe'),
  (Join-Path $repo '_tools\php\php.exe')
)
$node = $nodeCandidates | Where-Object { Test-Path $_ } | Select-Object -First 1
$php  = $phpCandidates | Where-Object { Test-Path $_ } | Select-Object -First 1
if ($node) { $env:Path = "$node;$env:Path" }
if ($php)  { $env:PHP_BIN = $php }
Set-Location $repo
Write-Host "UI:  http://localhost:5173/  (nie 8080 — tam jest tylko API)"
Write-Host "API: http://127.0.0.1:8080/"
if (-not (Get-Command npm -ErrorAction SilentlyContinue)) {
  throw "npm nie jest w PATH. Zainstaluj Node albo trzymaj go w _tools\node."
}
npm run dev
