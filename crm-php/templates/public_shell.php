<?php
/** Minimal shell for public PHP pages (polityka, audyt PV, embed forms). CRM UI is React. */
$pageTitle = $title ?? 'CzapskiCRM';
$csrfToken = $csrfToken ?? \Crm\Csrf::token();
$embed = !empty($embed);
$accentColor = \Crm\PublicLeadCapture::normalizeAccentColor((string) ($accentColor ?? ''));
ob_start();
require $templateFile;
$contentHtml = ob_get_clean();
$pageTitle = $title ?? $pageTitle;
?><!DOCTYPE html>
<html lang="pl">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="<?= e($accentColor) ?>">
  <meta name="robots" content="noindex, nofollow">
  <meta name="csrf-token" content="<?= e($csrfToken) ?>">
  <title><?= e($pageTitle) ?></title>
  <link rel="icon" href="/favicon.svg" type="image/svg+xml">
  <link rel="stylesheet" href="/assets/crm.css">
  <link rel="stylesheet" href="/assets/crm-ui.css?v=20260903-accent1">
  <?php if ($embed): ?>
  <style>
    :root{--crm-accent:<?= e($accentColor) ?>}
    .crm-embed-body{margin:0;min-height:0;background:transparent;overflow:hidden!important}
    .crm-embed-main{padding:0;margin:0}
    .crm-public-wrap,.crm-public-wrap--embed{margin:0 auto;width:100%;max-width:32rem;min-width:0;box-sizing:border-box;padding:0;--crm-accent:<?= e($accentColor) ?>}
    .crm-public-form{position:relative;display:flex!important;flex-direction:column!important;gap:1.15rem;width:100%;max-width:100%;box-sizing:border-box;margin:0;padding:1.25rem 1.15rem 1.35rem;border-radius:1.1rem;border:1px solid rgba(226,232,240,.95);background:#fff;box-shadow:0 1px 2px rgba(15,23,42,.04),0 10px 28px rgba(15,23,42,.06);--crm-accent:<?= e($accentColor) ?>}
    .crm-public-form--biz{gap:1.35rem}
    .crm-public-form__brand{margin:0;font-size:.6875rem;font-weight:700;letter-spacing:.14em;text-transform:uppercase;color:var(--crm-accent,#00AB35)}
    .crm-public-form__title{margin:.2rem 0 0;font-size:1.25rem;font-weight:800;letter-spacing:-.03em;line-height:1.25;color:#0b1220}
    .crm-public-form__lead{margin:.35rem 0 0;font-size:.875rem;line-height:1.4;color:#64748b}
    .crm-public-field{display:block;min-width:0;margin:0}
    .crm-public-field__label{display:block;margin:0 0 .4rem;font-size:.8125rem;font-weight:650;color:#334155}
    .crm-public-form .crm-input{display:block;width:100%;max-width:100%;min-width:0;min-height:3rem;box-sizing:border-box;padding:.7rem .9rem;font-size:16px;line-height:1.35;border:1px solid #dbe3ee;border-radius:.8rem;background:#fff;color:#0f172a}
    .crm-public-form .crm-input::placeholder{color:#94a3b8}
    .crm-public-form .crm-input:focus{outline:none;border-color:var(--crm-accent,#00AB35);box-shadow:0 0 0 3px color-mix(in srgb,var(--crm-accent,#00AB35) 18%,transparent)}
    .crm-public-field__textarea{min-height:6.5rem;resize:vertical}
    .crm-public-section{margin:0;padding:0;border:0;min-width:0}
    .crm-public-section__title{margin:0 0 .85rem;padding:0 0 .55rem;font-size:1.2rem;font-weight:800;letter-spacing:-.03em;line-height:1.2;color:#0b1220;border-bottom:2px solid #e2e8f0}
    .crm-public-section--optional .crm-public-section__title{margin-top:.15rem}
    .crm-public-section__hint{margin:-.35rem 0 .85rem;font-size:.8rem;line-height:1.35;color:#64748b}
    .crm-public-section__body{display:flex;flex-direction:column;gap:.85rem}
    .crm-public-phone{display:flex;align-items:stretch;width:100%;min-width:0;border:1px solid #dbe3ee;border-radius:.8rem;background:#fff;overflow:hidden}
    .crm-public-phone__prefix{display:inline-flex;align-items:center;padding:0 .85rem;font-size:.95rem;font-weight:700;color:#475569;background:#f8fafc;border-right:1px solid #e2e8f0;flex-shrink:0}
    .crm-public-form .crm-public-phone__input.crm-input{border:0!important;border-radius:0!important;box-shadow:none!important;min-height:3rem}
    .crm-public-phone:focus-within{border-color:var(--crm-accent,#00AB35);box-shadow:0 0 0 3px color-mix(in srgb,var(--crm-accent,#00AB35) 18%,transparent)}
    .crm-public-req{color:#ef4444;font-weight:700}
    .crm-public-rodo{display:flex!important;align-items:flex-start;gap:.65rem;margin:.15rem 0 0;font-size:.75rem;line-height:1.5;color:#64748b}
    .crm-public-rodo input[type=checkbox]{flex-shrink:0;width:1.1rem;height:1.1rem;margin-top:.12rem;accent-color:var(--crm-accent,#00AB35)}
    .crm-public-rodo__link{font-weight:700;color:var(--crm-accent,#00AB35);text-decoration:underline}
    .crm-public-submit,.crm-public-form .crm-btn-primary{display:inline-flex!important;align-items:center;justify-content:center;width:100%!important;min-height:3rem;margin-top:.2rem;font-size:1rem;font-weight:700;border:0;border-radius:.8rem;color:#fff!important;background:var(--crm-accent,#00AB35)!important;background-image:none!important;box-shadow:none}
    .crm-public-submit:hover,.crm-public-form .crm-btn-primary:hover{filter:brightness(.94)}
    .crm-public-err{margin:0;border-radius:.75rem;background:#fef2f2;padding:.7rem .85rem;font-size:.8125rem;color:#b91c1c}
    .crm-public-ok{margin:0 0 1.5rem;border-radius:1rem;border:1px solid #a7f3d0;background:#ecfdf5;padding:1.25rem 1.1rem;text-align:center}
    .crm-public-ok:not(.hidden)+.crm-public-form{margin-top:.15rem}
    .crm-public-form.hidden{display:none!important}
    .crm-hp,.crm-hp input,.crm-hp label{position:absolute!important;left:-10000px!important;width:1px!important;height:1px!important;overflow:hidden!important;clip:rect(0,0,0,0)!important;opacity:0!important;border:0!important;padding:0!important;margin:0!important;pointer-events:none!important}
    @media (min-width:480px){.crm-public-form{padding:1.45rem 1.4rem 1.55rem;gap:1.25rem}.crm-public-form--biz{gap:1.5rem}.crm-public-section__title{font-size:1.3rem}.crm-public-section__body{gap:1rem}}
    @media (max-width:379px){.crm-public-form{padding:1rem .85rem 1.1rem;gap:1rem}.crm-public-section__title{font-size:1.1rem}}
  </style>
  <?php else: ?>
  <style>
    :root{--crm-accent:<?= e($accentColor) ?>}
    .crm-public-wrap{--crm-accent:<?= e($accentColor) ?>}
    .crm-public-form__brand,.crm-public-rodo__link{color:var(--crm-accent,#00AB35)!important}
    .crm-public-rodo input[type=checkbox]{accent-color:var(--crm-accent,#00AB35)}
    .crm-public-form .crm-input:focus,.crm-public-phone:focus-within{border-color:var(--crm-accent,#00AB35)!important;box-shadow:0 0 0 3px color-mix(in srgb,var(--crm-accent,#00AB35) 18%,transparent)!important}
    .crm-public-submit,.crm-public-form .crm-btn-primary{background:var(--crm-accent,#00AB35)!important;background-image:none!important;border-color:var(--crm-accent,#00AB35)!important;color:#fff!important}
  </style>
  <?php endif; ?>
</head>
<body class="font-sans<?= $embed ? ' crm-embed-body' : ' flex min-h-screen flex-col' ?>">
  <?php if (!$embed): ?>
  <header class="border-b border-slate-200/70 bg-white/80">
    <div class="crm-shell flex items-center justify-between gap-3 py-3">
      <a href="/login" class="flex items-center gap-3 no-underline">
        <span class="crm-brand-mark flex h-10 w-10 items-center justify-center rounded-full text-sm font-bold text-white">CRM</span>
        <span class="text-[15px] font-bold tracking-tight text-hub-ink">CzapskiCRM</span>
      </a>
      <nav class="flex gap-3 text-sm">
        <a class="text-hub underline" href="/login">Logowanie</a>
        <a class="text-slate-600 underline" href="/polityka-prywatnosci">Prywatność</a>
      </nav>
    </div>
  </header>
  <?php endif; ?>
  <main class="<?= $embed ? 'crm-embed-main' : 'crm-shell flex-1 py-10' ?>" id="main-content" tabindex="-1">
    <?= $contentHtml ?>
  </main>
</body>
</html>
