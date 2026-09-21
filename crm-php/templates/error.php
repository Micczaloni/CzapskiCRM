<?php
/** @var int $status */
/** @var string $title */
/** @var string $message */
/** @var string $actionHref */
/** @var string $actionLabel */
$status = (int) ($status ?? 500);
$title = (string) ($title ?? 'Błąd');
$message = (string) ($message ?? 'Coś poszło nie tak.');
$actionHref = (string) ($actionHref ?? '/');
$actionLabel = (string) ($actionLabel ?? 'Wróć');
?><!DOCTYPE html>
<html lang="pl">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title><?= e($title) ?> · CzapskiCRM</title>
  <link rel="stylesheet" href="/assets/crm.css">
  <link rel="icon" href="/favicon.svg" type="image/svg+xml">
</head>
<body class="flex min-h-screen flex-col font-sans">
  <header class="border-b border-slate-200/70 bg-white/80">
    <div class="crm-shell flex items-center gap-3 py-3">
      <a href="/login" class="flex items-center gap-3 no-underline">
        <span class="crm-brand-mark flex h-10 w-10 items-center justify-center rounded-full text-sm font-bold text-white">CRM</span>
        <span class="text-[15px] font-bold tracking-tight text-hub-ink">CzapskiCRM</span>
      </a>
    </div>
  </header>
  <main class="crm-shell flex flex-1 flex-col justify-center py-16" id="main-content" tabindex="-1">
    <p class="crm-eyebrow">HTTP <?= (int) $status ?></p>
    <h1 class="mt-2 text-3xl font-bold tracking-tight text-hub-ink"><?= e($title) ?></h1>
    <p class="mt-3 max-w-lg text-base leading-relaxed text-slate-600"><?= e($message) ?></p>
    <div class="mt-8 flex flex-wrap gap-3">
      <a class="crm-btn-primary !min-h-11" href="<?= e(safe_url($actionHref)) ?>"><?= e($actionLabel) ?></a>
      <a class="crm-btn-ghost !min-h-11" href="/login">Logowanie</a>
    </div>
  </main>
</body>
</html>
