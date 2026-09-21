<?php
/**
 * Publiczny formularz leadów (zastępuje Bitrix24 CRM form na stronach zewnętrznych).
 * @var string $slug
 * @var string $label
 * @var string $partnerEmail
 * @var bool $embed
 * @var string|null $flashOk
 * @var string|null $flashErr
 * @var array $values
 * @var string $pageUrl
 * @var string $accentColor
 */
$values = is_array($values ?? null) ? $values : [];
$v = static fn (string $k) => e((string) ($values[$k] ?? ''));
$embed = !empty($embed);
$slug = (string) ($slug ?? '');
$label = (string) ($label ?? 'Kontakt');
$partnerEmail = (string) ($partnerEmail ?? '');
$pageUrl = (string) ($pageUrl ?? '');
$accentColor = \Crm\PublicLeadCapture::normalizeAccentColor((string) ($accentColor ?? ''));

/** Rozszerzony formularz CzapskiCRM (Kontakt + Osoba polecająca) — /f/www i AI/Energetyka. */
$bizForm = in_array($slug, ['www', 'ai', 'energetyka'], true);

$brand = match ($slug) {
    'czyste-powietrze' => [
        'org' => 'Czyste Powietrze',
        'title' => 'Zgłoś się do programu',
        'lead' => 'Oddzwonimy w sprawie dofinansowania termomodernizacji.',
        'pageTitle' => 'Czyste Powietrze',
    ],
    'energetyka' => [
        'org' => 'CzapskiCRM · Energetyka',
        'title' => 'Zostaw kontakt',
        'lead' => 'Oddzwonimy w sprawie rozwiązań energetycznych.',
        'pageTitle' => 'Energetyka',
    ],
    'ai' => [
        'org' => 'CzapskiCRM · AI',
        'title' => 'Zostaw kontakt',
        'lead' => 'Oddzwonimy w sprawie technologii AI.',
        'pageTitle' => 'AI',
    ],
    default => [
        'org' => 'CzapskiCRM',
        'title' => 'Zostaw kontakt',
        'lead' => 'Oddzwonimy w sprawie oferty.',
        'pageTitle' => $label,
    ],
};

$title = ($brand['pageTitle'] ?? $label) . ' · CzapskiCRM';
$action = '/f/' . rawurlencode($slug) . ($embed ? '?embed=1' : '');
$actionSep = $embed ? '&' : '?';
if ($partnerEmail !== '') {
    $action .= $actionSep . 'ref=' . rawurlencode($partnerEmail);
    $actionSep = '&';
}
if ($accentColor !== \Crm\PublicLeadCapture::DEFAULT_ACCENT) {
    $action .= $actionSep . 'accent=' . rawurlencode($accentColor);
}
$phoneValue = (string) ($values['client_phone'] ?? '');
if ($bizForm && str_starts_with(preg_replace('/\s+/', '', $phoneValue) ?? '', '+48')) {
    $phoneValue = ltrim(substr(preg_replace('/\s+/', '', $phoneValue) ?? '', 3));
}
?>
<section class="crm-public-wrap<?= $embed ? ' crm-public-wrap--embed' : '' ?><?= $bizForm ? ' crm-public-wrap--biz' : '' ?>" style="--crm-accent:<?= e($accentColor) ?>">
  <?php if (!$embed): ?>
  <p class="crm-eyebrow"><?= e((string) $brand['org']) ?></p>
  <h1 class="crm-display mt-1 text-2xl font-bold text-hub-ink"><?= e((string) $brand['pageTitle']) ?></h1>
  <p class="mt-2 text-sm text-slate-600">
    <?= e((string) $brand['lead']) ?>
  </p>
  <?php endif; ?>

  <div id="crm-form-ok" class="crm-public-ok<?= empty($flashOk) ? ' hidden' : '' ?>" role="status">
    <p class="crm-public-ok__title">Dziękujemy</p>
    <p class="crm-public-ok__text"><?= e((string) ($flashOk ?: 'Wiadomość została wysłana. Odezwiemy się wkrótce.')) ?></p>
  </div>

  <?php if (!empty($flashErr)): ?>
    <p id="crm-form-err-server" class="crm-public-err" role="alert"><?= e($flashErr) ?></p>
  <?php endif; ?>

  <form id="crm-public-form" method="post" action="<?= e($action) ?>" class="crm-public-form<?= $embed ? ' crm-public-form--embed' : ' crm-card' ?><?= $bizForm ? ' crm-public-form--biz' : '' ?>" data-biz-form="<?= $bizForm ? '1' : '0' ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="pipeline" value="<?= e($slug) ?>">
    <input type="hidden" name="partner" value="<?= e($partnerEmail) ?>">
    <input type="hidden" name="page_url" id="crm-page-url" value="<?= e($pageUrl) ?>">
    <?php if ($embed && !$bizForm): ?>
    <header class="crm-public-form__head">
      <p class="crm-public-form__brand"><?= e((string) $brand['org']) ?></p>
      <h1 class="crm-public-form__title"><?= e((string) $brand['title']) ?></h1>
      <p class="crm-public-form__lead"><?= e((string) $brand['lead']) ?></p>
    </header>
    <?php endif; ?>
    <div class="crm-hp" aria-hidden="true">
      <label for="crm-hp-website">Strona www</label>
      <input id="crm-hp-website" type="text" name="website" tabindex="-1" autocomplete="off" value="">
    </div>
    <p id="crm-form-err" class="crm-public-err hidden" role="alert"></p>

    <?php if ($bizForm): ?>
    <div class="crm-public-section">
      <h2 class="crm-public-section__title">Kontakt</h2>
      <div class="crm-public-section__body">
        <label class="crm-public-field crm-public-field--solo">
          <input class="crm-input" name="client_name" required maxlength="190" autocomplete="name" aria-label="Imię i nazwisko" placeholder="Imię i nazwisko *" value="<?= $v('client_name') ?>">
        </label>
        <label class="crm-public-field crm-public-field--solo">
          <span class="crm-public-phone">
            <span class="crm-public-phone__prefix" aria-hidden="true">+48</span>
            <input class="crm-input crm-public-phone__input" name="client_phone" type="tel" required maxlength="32" autocomplete="tel" inputmode="tel" aria-label="Telefon" placeholder="Telefon *" value="<?= e($phoneValue) ?>">
          </span>
        </label>
        <label class="crm-public-field crm-public-field--solo">
          <input class="crm-input" name="client_email" type="email" required maxlength="190" autocomplete="email" aria-label="E-mail" placeholder="E-mail *" value="<?= $v('client_email') ?>">
        </label>
        <label class="crm-public-field crm-public-field--solo">
          <input class="crm-input" name="company_nip" maxlength="20" inputmode="numeric" autocomplete="off" aria-label="Numer NIP" placeholder="Numer NIP" value="<?= $v('company_nip') ?>">
        </label>
        <label class="crm-public-field crm-public-field--solo">
          <input class="crm-input" name="company_name" maxlength="190" autocomplete="organization" aria-label="Pełna nazwa firmy" placeholder="Pełna nazwa firmy" value="<?= $v('company_name') ?>">
        </label>
        <label class="crm-public-field crm-public-field--solo">
          <input class="crm-input" name="company_industry" maxlength="120" autocomplete="organization-title" aria-label="Branża" placeholder="Branża" value="<?= $v('company_industry') ?>">
        </label>
        <label class="crm-public-field crm-public-field--solo">
          <textarea class="crm-input crm-public-field__textarea" name="message" required maxlength="4000" rows="4" aria-label="Cel biznesowy" placeholder="Twój cel biznesowy / Krótki opis potrzeby *"><?= $v('message') ?></textarea>
        </label>
      </div>
    </div>

    <div class="crm-public-section crm-public-section--optional">
      <h2 class="crm-public-section__title">Osoba polecająca</h2>
      <p class="crm-public-section__hint">Opcjonalnie</p>
      <div class="crm-public-section__body">
        <label class="crm-public-field crm-public-field--solo">
          <input class="crm-input" name="referrer_name" maxlength="190" autocomplete="off" aria-label="Imię i nazwisko osoby polecającej" placeholder="Imię i nazwisko" value="<?= $v('referrer_name') ?>">
        </label>
        <label class="crm-public-field crm-public-field--solo">
          <input class="crm-input" name="referrer_email" type="email" maxlength="190" autocomplete="off" aria-label="E-mail osoby polecającej" placeholder="Adres e-mail" value="<?= $v('referrer_email') ?>">
        </label>
      </div>
    </div>

    <label class="crm-public-rodo">
      <input type="checkbox" name="rodo" value="1" required>
      <span>
        Wysyłając formularz, wyrażasz zgodę na przetwarzanie danych osobowych przez CzapskiCRM w celu przygotowania oferty i kontaktu zwrotnego, zgodnie z RODO (Rozporządzenie UE 2016/679). Administratorem danych jest CzapskiCRM z siedzibą w Warszawie. Pełne zasady przetwarzania danych dostępne są w
        <a class="crm-public-rodo__link" href="https://example.com/regulamin/" target="_blank" rel="noopener">Polityce prywatności</a>.
        <span class="crm-public-req" aria-hidden="true">*</span>
      </span>
    </label>
    <?php else: ?>
    <label class="crm-public-field">
      <span class="crm-public-field__label">Imię i nazwisko *</span>
      <input class="crm-input" name="client_name" required maxlength="190" autocomplete="name" value="<?= $v('client_name') ?>">
    </label>
    <label class="crm-public-field">
      <span class="crm-public-field__label">Telefon *</span>
      <input class="crm-input" name="client_phone" type="tel" required maxlength="40" autocomplete="tel" inputmode="tel" value="<?= $v('client_phone') ?>">
    </label>
    <label class="crm-public-field">
      <span class="crm-public-field__label">E-mail</span>
      <input class="crm-input" name="client_email" type="email" maxlength="190" autocomplete="email" value="<?= $v('client_email') ?>">
    </label>
    <label class="crm-public-field">
      <span class="crm-public-field__label">Wiadomość</span>
      <textarea class="crm-input crm-public-field__textarea" name="message" maxlength="4000" placeholder="Opcjonalnie" rows="3"><?= $v('message') ?></textarea>
    </label>
    <label class="crm-public-rodo">
      <input type="checkbox" name="rodo" value="1" required>
      <span>
        Akceptuję
        <a class="crm-public-rodo__link" href="https://example.com/regulamin/" target="_blank" rel="noopener">politykę prywatności</a>.
      </span>
    </label>
    <?php endif; ?>

    <?php if (\Crm\Turnstile::enabled()): ?>
    <div class="cf-turnstile" data-sitekey="<?= e(\Crm\Turnstile::siteKey()) ?>" data-theme="light"></div>
    <?php endif; ?>
    <button type="submit" class="crm-btn-primary crm-public-submit<?= $bizForm ? ' crm-public-submit--biz' : '' ?>" id="crm-form-submit">Wyślij</button>
  </form>
</section>
<?php if (\Crm\Turnstile::enabled()): ?>
<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer <?= script_nonce_attr() ?>></script>
<?php endif; ?>
<script <?= script_nonce_attr() ?>>
(function () {
  var form = document.getElementById('crm-public-form');
  var pageInput = document.getElementById('crm-page-url');
  var okBox = document.getElementById('crm-form-ok');
  var errBox = document.getElementById('crm-form-err');
  var btn = document.getElementById('crm-form-submit');
  var bizForm = !!(form && form.getAttribute('data-biz-form') === '1');
  if (pageInput && !pageInput.value) {
    var params = new URLSearchParams(window.location.search);
    pageInput.value = params.get('src') || document.referrer || '';
  }
  function sendHeight() {
    var root = document.documentElement;
    var body = document.body;
    var formEl = document.getElementById('crm-public-form') || document.getElementById('crm-form-ok');
    var h = Math.max(
      root ? root.scrollHeight : 0,
      body ? body.scrollHeight : 0,
      formEl ? (formEl.getBoundingClientRect().bottom + 16) : 0
    );
    if (window.parent !== window) {
      window.parent.postMessage({ type: 'crm-form-height', h: Math.ceil(h) }, '*');
    }
  }
  window.addEventListener('message', function (ev) {
    if (ev.data && ev.data.type === 'crm-form-request-height') sendHeight();
  });
  function showOk(msg) {
    if (okBox) {
      okBox.classList.remove('hidden');
      var p = okBox.querySelector('.crm-public-ok__text');
      if (p && msg) p.textContent = msg;
    }
    if (form) form.classList.add('hidden');
    if (window.parent !== window) {
      window.parent.postMessage({ type: 'crm-form-success' }, '*');
    }
    window.setTimeout(sendHeight, 40);
    if (okBox && typeof okBox.scrollIntoView === 'function') {
      try { okBox.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); } catch (e) {}
    }
  }
  function showErr(msg) {
    if (!errBox) return;
    errBox.textContent = msg || 'Nie udało się wysłać formularza.';
    errBox.classList.remove('hidden');
    sendHeight();
  }
  sendHeight();
  window.addEventListener('load', sendHeight);
  window.addEventListener('resize', sendHeight);
  if (window.ResizeObserver) {
    try {
      new ResizeObserver(sendHeight).observe(document.body);
    } catch (e) {}
  }
  if (!form) return;
  var formStarted = Math.floor(Date.now() / 1000);
  form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    if (errBox) errBox.classList.add('hidden');
    var fd = new FormData(form);
    if (btn) btn.disabled = true;
    var payload = {
      pipeline: String(fd.get('pipeline') || ''),
      ref: String(fd.get('partner') || ''),
      client_name: String(fd.get('client_name') || '').trim(),
      client_phone: String(fd.get('client_phone') || '').trim(),
      client_email: String(fd.get('client_email') || '').trim(),
      message: String(fd.get('message') || '').trim(),
      website: String(fd.get('website') || ''),
      rodo: fd.get('rodo') === '1',
      page_url: String(fd.get('page_url') || pageInput && pageInput.value || ''),
      _t: formStarted
    };
    if (bizForm) {
      var phoneRaw = payload.client_phone.replace(/\s+/g, '');
      if (phoneRaw && phoneRaw.charAt(0) !== '+') {
        payload.client_phone = '+48' + phoneRaw.replace(/^48/, '');
      }
      payload.company_nip = String(fd.get('company_nip') || '').trim();
      payload.company_name = String(fd.get('company_name') || '').trim();
      payload.company_industry = String(fd.get('company_industry') || '').trim();
      payload.referrer_name = String(fd.get('referrer_name') || '').trim();
      payload.referrer_email = String(fd.get('referrer_email') || '').trim();
    }
    var ts = fd.get('cf-turnstile-response');
    if (ts) payload['cf-turnstile-response'] = String(ts);
    fetch('/api/public/leads', {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    }).then(function (r) {
      return r.json().then(function (data) { return { ok: r.ok, data: data }; });
    }).then(function (res) {
      if (res.data && res.data.ok) {
        showOk(res.data.message || 'Wiadomość została wysłana. Odezwiemy się wkrótce.');
        form.reset();
        if (window.turnstile && form.querySelector('.cf-turnstile')) {
          try { window.turnstile.reset(); } catch (e) {}
        }
      } else {
        var err = (res.data && res.data.error) || '';
        if (err === 'rate_limited' || (res.data && res.data.code === 'rate_limited')) {
          var sec = Number((res.data && res.data.retry_after) || 0);
          var mins = Math.max(1, Math.ceil(sec / 60));
          err = mins <= 1
            ? 'Zbyt wiele zgłoszeń. Spróbuj ponownie za minutę.'
            : ('Zbyt wiele zgłoszeń z tej sieci. Spróbuj ponownie za ok. ' + mins + ' min.');
        } else if (err === 'origin_denied') {
          err = 'Nie można wysłać formularza z tej strony.';
        }
        showErr(err || 'Nie udało się wysłać formularza.');
        if (window.turnstile && form.querySelector('.cf-turnstile')) {
          try { window.turnstile.reset(); } catch (e) {}
        }
      }
    }).catch(function () {
      showErr('Brak połączenia. Spróbuj ponownie.');
    }).finally(function () {
      if (btn) btn.disabled = false;
    });
  });
})();
</script>
