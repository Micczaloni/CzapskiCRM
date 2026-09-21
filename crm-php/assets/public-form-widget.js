/**
 * CzapskiCRM CRM — widget formularza leadów na strony zewnętrzne.
 * Zastępuje skrypt Bitrix24 CRM form.
 *
 * Uniwersalny iframe (zalecane, bez tematu w kodzie):
 *   <script src="https://CRM/forms/widget.js"></script>
 * albo ręcznie:
 *   <iframe src="https://CRM/f/www?embed=1" ...>
 *
 * Program CzapskiCRM (opcjonalnie):
 *   <script src="https://CRM/forms/widget.js" data-form="czyste-powietrze" data-ref="sales@example.com"></script>
 */
(function () {
  var script = document.currentScript;
  if (!script) return;
  var origin;
  try {
    origin = new URL(script.src, window.location.href).origin;
  } catch (e) {
    return;
  }
  var hasForm = !!(script.getAttribute('data-form') || script.getAttribute('data-pipeline'));
  var slug = (script.getAttribute('data-form') || script.getAttribute('data-pipeline') || 'www')
    .toLowerCase()
    .replace(/[^a-z0-9\-]/g, '') || 'www';
  var ref = (script.getAttribute('data-ref') || '').trim();
  var title = script.getAttribute('data-title') || 'Zostaw kontakt';
  var button = script.getAttribute('data-button') || 'Wyślij';
  var accent = (script.getAttribute('data-accent') || '').trim();
  var mode = (script.getAttribute('data-mode') || (hasForm ? 'inline' : 'iframe')).toLowerCase();
  var pageUrl = '';
  try {
    pageUrl = window.location.href;
  } catch (e) {
    pageUrl = '';
  }
  var formStarted = Math.floor(Date.now() / 1000);

  function normalizeAccent(raw) {
    var c = String(raw || '').trim();
    if (!c) return '';
    if (c.charAt(0) !== '#') c = '#' + c;
    return /^#[0-9A-Fa-f]{6}$/.test(c) ? c.toUpperCase() : '';
  }
  accent = normalizeAccent(accent);

  if (mode === 'iframe') {
    var iframe = document.createElement('iframe');
    iframe.title = title;
    iframe.setAttribute('loading', 'lazy');
    iframe.style.cssText = 'width:100%;border:0;min-height:920px;display:block;background:transparent';
    var qs = '?embed=1';
    if (ref) qs += '&ref=' + encodeURIComponent(ref);
    if (pageUrl) qs += '&src=' + encodeURIComponent(pageUrl);
    if (accent) qs += '&accent=' + encodeURIComponent(accent);
    iframe.src = origin + '/f/' + encodeURIComponent(slug) + qs;
    window.addEventListener('message', function (ev) {
      if (ev.origin !== origin || !ev.data) return;
      if (ev.data.type === 'crm-form-height') {
        var h = Number(ev.data.h);
        if (h > 200 && h < 3200) iframe.style.height = h + 'px';
      }
    });
    script.parentNode.insertBefore(iframe, script);
    return;
  }

  function mountInline(turnstileSiteKey) {
    var biz = slug === 'www' || slug === 'ai' || slug === 'energetyka';
    var accentCss = accent || '#00AB35';
    var wrap = document.createElement('div');
    wrap.className = 'forge-crm-form';
    wrap.style.setProperty('--crm-accent', accentCss);
    wrap.innerHTML =
      '<style>' +
      '.forge-crm-form{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;max-width:32rem;color:#0f172a;--crm-accent:#00AB35}' +
      '.forge-crm-form form{display:flex;flex-direction:column;gap:.85rem}' +
      '.forge-crm-form h3{margin:0 0 .25rem;font-size:1.15rem;font-weight:700}' +
      '.forge-crm-form h4{margin:.4rem 0 .1rem;font-size:1.05rem;font-weight:800}' +
      '.forge-crm-form label{display:block;font-size:.85rem;font-weight:600}' +
      '.forge-crm-form input,.forge-crm-form textarea{width:100%;box-sizing:border-box;margin-top:.35rem;min-height:2.75rem;padding:.6rem .75rem;border:1px solid #cbd5e1;border-radius:.7rem;font:inherit}' +
      '.forge-crm-form input:focus,.forge-crm-form textarea:focus{outline:none;border-color:var(--crm-accent);box-shadow:0 0 0 3px color-mix(in srgb,var(--crm-accent) 18%,transparent)}' +
      '.forge-crm-form textarea{min-height:5rem;resize:vertical}' +
      '.forge-crm-form .phone{display:flex;align-items:stretch;border:1px solid #cbd5e1;border-radius:.7rem;overflow:hidden;margin-top:.35rem}' +
      '.forge-crm-form .phone:focus-within{border-color:var(--crm-accent);box-shadow:0 0 0 3px color-mix(in srgb,var(--crm-accent) 18%,transparent)}' +
      '.forge-crm-form .phone span{display:flex;align-items:center;padding:0 .75rem;background:#f8fafc;border-right:1px solid #cbd5e1;color:#64748b;font-weight:600}' +
      '.forge-crm-form .phone input{margin:0;border:0;border-radius:0}' +
      '.forge-crm-form button{min-height:2.85rem;border:0;border-radius:.75rem;background:var(--crm-accent,#00AB35);color:#fff;font:inherit;font-weight:700;cursor:pointer}' +
      '.forge-crm-form button:disabled{opacity:.6;cursor:wait}' +
      '.forge-crm-form .hp{position:absolute;left:-9999px;height:0;overflow:hidden}' +
      '.forge-crm-form .msg{font-size:.9rem;padding:.7rem .85rem;border-radius:.7rem;margin:0 0 1.25rem}' +
      '.forge-crm-form .ok{background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0}' +
      '.forge-crm-form .err{background:#fef2f2;color:#991b1b}' +
      '.forge-crm-form .consent{display:flex;gap:.55rem;align-items:flex-start;font-weight:500;font-size:.75rem;color:#64748b;line-height:1.45}' +
      '.forge-crm-form .consent input{width:auto;min-height:0;margin-top:.2rem;accent-color:var(--crm-accent,#00AB35)}' +
      '.forge-crm-form a{color:var(--crm-accent,#00AB35)}' +
      '</style>' +
      '<div class="status" hidden></div>' +
      '<form novalidate>' +
      (biz ? '' : '<h3></h3>') +
      (biz
        ? '<h4>Kontakt</h4>' +
          '<label><input name="client_name" required maxlength="190" autocomplete="name" placeholder="Imię i nazwisko *"></label>' +
          '<label><div class="phone"><span>+48</span><input name="client_phone" type="tel" required maxlength="32" autocomplete="tel" placeholder="Telefon *"></div></label>' +
          '<label><input name="client_email" type="email" required maxlength="190" autocomplete="email" placeholder="E-mail *"></label>' +
          '<label><input name="company_nip" maxlength="20" inputmode="numeric" placeholder="Numer NIP"></label>' +
          '<label><input name="company_name" maxlength="190" autocomplete="organization" placeholder="Pełna nazwa firmy"></label>' +
          '<label><input name="company_industry" maxlength="120" placeholder="Branża"></label>' +
          '<label><input type="text" class="hp" name="website" tabindex="-1" autocomplete="off">' +
          '<textarea name="message" required maxlength="4000" placeholder="Twój cel biznesowy / Krótki opis potrzeby *"></textarea></label>' +
          '<h4>Osoba polecająca</h4>' +
          '<label><input name="referrer_name" maxlength="190" placeholder="Imię i nazwisko"></label>' +
          '<label><input name="referrer_email" type="email" maxlength="190" placeholder="Adres e-mail"></label>' +
          '<label class="consent"><input type="checkbox" name="rodo" value="1" required>' +
          '<span>Wysyłając formularz, wyrażasz zgodę na przetwarzanie danych osobowych przez CzapskiCRM w celu przygotowania oferty i kontaktu zwrotnego, zgodnie z RODO. Pełne zasady w <a href="https://example.com/regulamin/" target="_blank" rel="noopener">Polityce prywatności</a>. *</span></label>'
        : '<label>Imię i nazwisko *<input name="client_name" required maxlength="190" autocomplete="name"></label>' +
          '<label>Telefon *<input name="client_phone" type="tel" required maxlength="40" autocomplete="tel"></label>' +
          '<label>E-mail<input name="client_email" type="email" maxlength="190" autocomplete="email"></label>' +
          '<label>Wiadomość<input type="text" class="hp" name="website" tabindex="-1" autocomplete="off">' +
          '<textarea name="message" maxlength="4000" placeholder="Opcjonalnie"></textarea></label>' +
          '<label class="consent"><input type="checkbox" name="rodo" value="1" required>' +
          '<span>Akceptuję <a href="https://example.com/regulamin/" target="_blank" rel="noopener">politykę prywatności</a>.</span></label>') +
      (turnstileSiteKey
        ? '<div class="cf-turnstile" data-sitekey="' + turnstileSiteKey.replace(/"/g, '') + '" data-theme="light"></div>'
        : '') +
      '<button type="submit"></button>' +
      '</form>';
    var h3 = wrap.querySelector('h3');
    if (h3) h3.textContent = title;
    wrap.querySelector('button').textContent = button;

    wrap.querySelector('form').addEventListener('submit', function (ev) {
      ev.preventDefault();
      var form = ev.currentTarget;
      var status = wrap.querySelector('.status');
      var btn = form.querySelector('button');
      var fd = new FormData(form);
      status.hidden = true;
      btn.disabled = true;
      var phone = String(fd.get('client_phone') || '').trim().replace(/\s+/g, '');
      if (biz && phone && phone.charAt(0) !== '+') {
        phone = '+48' + phone.replace(/^48/, '');
      }
      var body = {
        pipeline: slug,
        ref: ref,
        client_name: String(fd.get('client_name') || '').trim(),
        client_phone: phone,
        client_email: String(fd.get('client_email') || '').trim(),
        message: String(fd.get('message') || '').trim(),
        website: String(fd.get('website') || ''),
        rodo: fd.get('rodo') === '1',
        page_url: pageUrl,
        _t: formStarted,
      };
      if (biz) {
        body.company_nip = String(fd.get('company_nip') || '').trim();
        body.company_name = String(fd.get('company_name') || '').trim();
        body.company_industry = String(fd.get('company_industry') || '').trim();
        body.referrer_name = String(fd.get('referrer_name') || '').trim();
        body.referrer_email = String(fd.get('referrer_email') || '').trim();
      }
      var ts = fd.get('cf-turnstile-response');
      if (ts) body['cf-turnstile-response'] = String(ts);
      fetch(origin + '/api/public/leads', {
        method: 'POST',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
        body: JSON.stringify(body),
      })
        .then(function (r) {
          return r.json().then(function (data) {
            return { ok: r.ok, data: data };
          });
        })
        .then(function (res) {
          status.hidden = false;
          if (res.data && res.data.ok) {
            status.className = 'msg ok';
            status.innerHTML = '<strong>Dziękujemy</strong><br>' + (res.data.message || 'Wiadomość została wysłana. Odezwiemy się wkrótce.');
            form.reset();
          } else {
            status.className = 'msg err';
            status.textContent = (res.data && res.data.error) || 'Nie udało się wysłać formularza.';
          }
          if (window.turnstile && wrap.querySelector('.cf-turnstile')) {
            try {
              window.turnstile.reset();
            } catch (e) {}
          }
        })
        .catch(function () {
          status.hidden = false;
          status.className = 'msg err';
          status.textContent = 'Brak połączenia. Spróbuj ponownie.';
        })
        .finally(function () {
          btn.disabled = false;
        });
    });

    script.parentNode.insertBefore(wrap, script);

    if (turnstileSiteKey) {
      var s = document.createElement('script');
      s.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js';
      s.async = true;
      s.defer = true;
      document.head.appendChild(s);
    }
  }

  fetch(origin + '/api/public/forms', { headers: { Accept: 'application/json' } })
    .then(function (r) {
      return r.json();
    })
    .then(function (cfg) {
      var key =
        cfg && cfg.turnstile && cfg.turnstile.enabled && cfg.turnstile.site_key
          ? String(cfg.turnstile.site_key)
          : '';
      mountInline(key);
    })
    .catch(function () {
      mountInline('');
    });
})();
