<?php
/**
 * Publiczny audyt PV - bez logowania (layout public).
 * @var string|null $flashOk
 * @var string|null $flashErr
 * @var string $partnerEmail
 * @var array $values
 */
$title = 'Audyt PV · CzapskiCRM';
$values = is_array($values ?? null) ? $values : [];
$v = static fn (string $k) => e((string) ($values[$k] ?? ''));
?>
<section class="mx-auto max-w-xl min-w-0">
  <p class="crm-eyebrow">CzapskiCRM · Mój Prąd</p>
  <h1 class="crm-display mt-1 text-2xl font-bold text-hub-ink">Audyt fotowoltaiki</h1>
  <p class="mt-2 text-sm text-slate-600">
    Podaj dane nieruchomości - zapiszą się w CRM
    <?php if (!empty($partnerEmail)): ?>u partnera <code class="text-slate-800"><?= e($partnerEmail) ?></code><?php endif; ?>.
  </p>

  <?php if (!empty($flashOk)): ?>
    <p class="mt-5 rounded-xl bg-emerald-50 px-4 py-3 text-sm text-emerald-800" role="status"><?= e($flashOk) ?></p>
    <p class="mt-4 text-sm"><a class="text-hub underline" href="/f/audyt-pv<?= $partnerEmail ? ('?ref=' . rawurlencode($partnerEmail)) : '' ?>">Wyślij kolejne zgłoszenie</a></p>
  <?php endif; ?>
  <?php if (!empty($flashErr)): ?>
    <p class="mt-5 rounded-xl bg-red-50 px-4 py-3 text-sm text-red-700" role="alert"><?= e($flashErr) ?></p>
  <?php endif; ?>

  <?php if (empty($flashOk)): ?>
  <form method="post" enctype="multipart/form-data" class="crm-card mt-6 space-y-4 p-5 sm:p-6">
    <?= csrf_field() ?>
    <input type="hidden" name="partner" value="<?= e($partnerEmail) ?>">

    <div class="program-form-section"><h2 class="program-form-section-title">Dane kontaktowe</h2></div>
    <label class="block text-sm">
      <span class="mb-1.5 block font-semibold text-slate-700">Imię i nazwisko *</span>
      <input class="crm-input !min-h-12" name="client_name" required maxlength="190" value="<?= $v('client_name') ?>">
    </label>
    <label class="block text-sm">
      <span class="mb-1.5 block font-semibold text-slate-700">Telefon *</span>
      <input class="crm-input !min-h-12" name="client_phone" type="tel" required maxlength="40" value="<?= $v('client_phone') ?>">
    </label>
    <label class="block text-sm">
      <span class="mb-1.5 block font-semibold text-slate-700">E-mail</span>
      <input class="crm-input !min-h-12" name="client_email" type="email" maxlength="190" value="<?= $v('client_email') ?>">
    </label>

    <div class="program-form-section"><h2 class="program-form-section-title">Nieruchomość</h2></div>
    <label class="block text-sm">
      <span class="mb-1.5 block font-semibold text-slate-700">Adres instalacji *</span>
      <input class="crm-input !min-h-12" name="address" required maxlength="300" value="<?= $v('address') ?>">
    </label>
    <label class="block text-sm">
      <span class="mb-1.5 block font-semibold text-slate-700">Rodzaj dachu</span>
      <select name="roof_type" class="crm-input !min-h-12">
        <?php
        $roofs = ['' => '- wybierz -', 'plaski' => 'Płaski', 'jednospadowy' => 'Jednospadowy', 'dwuspadowy' => 'Dwuspadowy', 'inne' => 'Inne'];
        $cur = (string) ($values['roof_type'] ?? '');
        foreach ($roofs as $rv => $rl):
        ?>
          <option value="<?= e($rv) ?>" <?= $cur === $rv ? 'selected' : '' ?>><?= e($rl) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label class="block text-sm">
      <span class="mb-1.5 block font-semibold text-slate-700">Roczne zużycie (kWh)</span>
      <input class="crm-input !min-h-12" name="usage_kwh" inputmode="numeric" maxlength="20" value="<?= $v('usage_kwh') ?>">
    </label>
    <label class="block text-sm">
      <span class="mb-1.5 block font-semibold text-slate-700">Szacowana moc (kWp)</span>
      <input class="crm-input !min-h-12" name="kwp" inputmode="decimal" maxlength="12" placeholder="np. 8.5" value="<?= $v('kwp') ?>">
    </label>
    <label class="block text-sm">
      <span class="mb-1.5 block font-semibold text-slate-700">Uwagi</span>
      <textarea class="crm-input min-h-[5rem]" name="notes" maxlength="4000"><?= $v('notes') ?></textarea>
    </label>

    <div class="program-form-section"><h2 class="program-form-section-title">Zdjęcia z telefonu</h2></div>
    <p class="text-xs text-slate-500">Opcjonalnie - dach, licznik, otoczenie (max 3&nbsp;MB / plik).</p>
    <label class="block text-sm">
      <span class="mb-1.5 block font-semibold text-slate-700">Dach</span>
      <input class="crm-input !min-h-12 py-2" type="file" name="photo_dach" accept="image/*,.heic,.heif" capture="environment">
    </label>
    <label class="block text-sm">
      <span class="mb-1.5 block font-semibold text-slate-700">Licznik</span>
      <input class="crm-input !min-h-12 py-2" type="file" name="photo_licznik" accept="image/*,.heic,.heif" capture="environment">
    </label>
    <label class="block text-sm">
      <span class="mb-1.5 block font-semibold text-slate-700">Otoczenie</span>
      <input class="crm-input !min-h-12 py-2" type="file" name="photo_otoczenie" accept="image/*,.heic,.heif" capture="environment">
    </label>

    <?php if (\Crm\Turnstile::enabled()): ?>
    <div class="cf-turnstile" data-sitekey="<?= e(\Crm\Turnstile::siteKey()) ?>" data-theme="light"></div>
    <?php endif; ?>

    <button type="submit" class="crm-btn-primary w-full !min-h-12">Wyślij audyt</button>
  </form>
  <?php if (\Crm\Turnstile::enabled()): ?>
  <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer <?= script_nonce_attr() ?>></script>
  <?php endif; ?>
  <?php endif; ?>
</section>
