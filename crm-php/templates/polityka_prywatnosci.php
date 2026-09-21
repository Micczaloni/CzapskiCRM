<?php
$title = 'Polityka prywatności · CzapskiCRM';
$version = \Crm\Rodo::POLICY_VERSION;
$updated = '3 września 2026';
$contact = 'office@example.com';
$itContact = 'admin@example.com';
?>
<article class="mx-auto max-w-3xl space-y-8 pb-10 text-sm leading-relaxed text-slate-700">
  <header class="space-y-3 border-b border-slate-200 pb-6">
    <p class="crm-eyebrow">Dokument RODO</p>
    <h1 class="text-2xl font-bold tracking-tight text-hub-ink sm:text-3xl">Polityka prywatności CzapskiCRM</h1>
    <p class="text-slate-600">
      Niniejszy dokument opisuje zasady przetwarzania danych osobowych w serwisie
      <strong>CzapskiCRM</strong> dostępnym pod adresem
      <a class="font-semibold text-hub underline decoration-hub/30" href="https://crm.example.com/">crm.example.com</a>,
      w tym w publicznych formularzach kontaktowych osadzonych na stronach CzapskiCRM i powiązanych landingach.
    </p>
    <p class="text-xs text-slate-500">Wersja: <strong><?= e($version) ?></strong> · Obowiązuje od: <?= e($updated) ?></p>
  </header>

  <section class="space-y-2">
    <h2 class="text-lg font-bold text-hub-ink">1. Administrator danych</h2>
    <p>
      Administratorem danych osobowych przetwarzanych w CzapskiCRM jest operator marki
      <strong>CzapskiCRM</strong>, prowadzący portal partnerski dla handlowców i współpracowników.
    </p>
    <ul class="list-disc space-y-1 pl-5">
      <li>Serwis: <strong>CzapskiCRM</strong> (<span class="font-mono text-xs">crm.example.com</span>)</li>
      <li>Kontakt w sprawach współpracy i operacyjnych: <a class="font-semibold text-hub underline" href="mailto:<?= e($contact) ?>"><?= e($contact) ?></a></li>
      <li>Kontakt techniczny / IT: <a class="font-semibold text-hub underline" href="mailto:<?= e($itContact) ?>"><?= e($itContact) ?></a></li>
    </ul>
    <p class="text-xs text-slate-500">
      Pełne dane rejestrowe spółki (NIP, adres siedziby) uzupełnia Administrator w konfiguracji systemu
      oraz w komunikacji z użytkownikami konta.
    </p>
  </section>

  <section class="space-y-2">
    <h2 class="text-lg font-bold text-hub-ink">2. Zakres serwisu (funkcje)</h2>
    <p>CzapskiCRM to system CRM do obsługi leadów i procesów sprzedażowych. Aktualnie obejmuje m.in.:</p>
    <ul class="list-disc space-y-1 pl-5">
      <li><strong>Konta użytkowników</strong> - logowanie (e-mail + hasło), role: handlowiec, koordynator, administrator</li>
      <li><strong>Leady (dawniej „deale”)</strong> - lista, filtry, etapy lejka, checklisty, ankieta techniczna, komentarze, załączniki zdjęć/plików</li>
      <li><strong>Kontakty</strong> - dane klientów powiązane z leadami</li>
      <li><strong>Programy</strong> - formularze programów (m.in. Czyste Powietrze, Mój Prąd i inne skonfigurowane w systemie)</li>
      <li><strong>Panel biura</strong> - kolejka nieprzypisanych leadów, przypisywanie, round-robin</li>
      <li><strong>Montaże</strong> - harmonogram instalacji</li>
      <li><strong>Prowizje kWp</strong>, raport aktywności, cele sprzedaży, analityka, eksport CSV</li>
      <li><strong>Import CSV</strong>, szablony odpowiedzi, generowanie oferty PDF (wybrane pola)</li>
      <li><strong>Powiadomienia</strong> w aplikacji; opcjonalnie e-mail (SMTP) przy komentarzach biura i resecie hasła</li>
      <li><strong>Lookup firmy po NIP</strong> - zapytanie do publicznych rejestrów (wykaz VAT MF; opcjonalnie CEiDG)</li>
      <li><strong>Publiczny formularz audytu PV</strong> (<span class="font-mono text-xs">/f/audyt-pv</span>) - zgłoszenia bez logowania</li>
      <li><strong>Publiczne formularze leadów</strong> (<span class="font-mono text-xs">/f/www</span> oraz <span class="font-mono text-xs">/f/{program}</span>) - osadzone na stronach CzapskiCRM, Example Energy i powiązanych landingach (iframe / widget)</li>
      <li><strong>Dokumenty współpracy</strong> - strona publiczna z plikami PDF do pobrania</li>
      <li><strong>Dysk / Wiedza / Umowy / Kalkulator</strong> - linki i materiały robocze</li>
      <li><strong>Bezpieczeństwo</strong> - opcjonalne 2FA (TOTP), wymuszona zmiana hasła, audyt zmian, logi serwera (admin)</li>
      <li><strong>RODO w aplikacji</strong> - zgoda użytkowników, rejestr dostępu do kontaktów, retencja logów</li>
      <li><strong>PWA</strong> - możliwość instalacji na urządzeniu, cache przeglądarki i kolejka zapisów checklisty offline</li>
    </ul>
    <p class="text-xs text-slate-500">
      Opcjonalne integracje (gdy włączone): Google Drive, Google Calendar, SMS, Autenti.
      Jeśli zakres się zmieni, polityka zostanie zaktualizowana.
    </p>
  </section>

  <section class="space-y-2">
    <h2 class="text-lg font-bold text-hub-ink">3. Kategorie osób, których dane dotyczą</h2>
    <ol class="list-decimal space-y-2 pl-5">
      <li><strong>Użytkownicy systemu</strong> - handlowcy, koordynatorzy, administratorzy (partnerzy i pracownicy).</li>
      <li><strong>Klienci / leady</strong> - osoby fizyczne lub reprezentanci firm, których dane trafiają do CRM w toku sprzedaży i realizacji programów.</li>
      <li><strong>Osoby wypełniające formularze publiczne</strong> - audyt PV oraz formularze kontaktowe / leadów na stronach zewnętrznych (bez konta w CRM).</li>
      <li><strong>Osoby kontaktujące się w sprawie współpracy</strong> - dane przesyłane e-mailem poza CRM (na adres biura).</li>
    </ol>
  </section>

  <section class="space-y-3">
    <h2 class="text-lg font-bold text-hub-ink">4. Jakie dane przetwarzamy</h2>

    <h3 class="font-semibold text-hub-ink">4.1. Użytkownicy CRM</h3>
    <ul class="list-disc space-y-1 pl-5">
      <li>adres e-mail (login), nazwa wyświetlana, rola, status aktywności</li>
      <li>hash hasła (nie przechowujemy hasła w postaci jawnej)</li>
      <li>opcjonalnie sekret 2FA / hashe kodów zapasowych</li>
      <li>wersja sesji, wymuszenie zmiany hasła</li>
      <li>adres IP i user-agent przy logowaniu, zgodach RODO i zdarzeniach bezpieczeństwa</li>
      <li>historia audytu działań w systemie</li>
    </ul>

    <h3 class="font-semibold text-hub-ink">4.2. Klienci i leady</h3>
    <ul class="list-disc space-y-1 pl-5">
      <li>dane identyfikacyjne i kontaktowe (imię i nazwisko / nazwa, telefon, e-mail, adres)</li>
      <li>dane sprawy: program, etap, pola formularzy, checklisty, ankieta, notatki, komentarze</li>
      <li>dane firmowe (np. NIP, REGON, nazwa, adres) - także pobrane z rejestrów publicznych przy lookup</li>
      <li>załączniki (zdjęcia, dokumenty) powiązane z leadem</li>
      <li>przypisanie do partnera (e-mail handlowca), daty utworzenia/modyfikacji</li>
      <li>dane montażu / prowizji / raportów aktywności - o ile zostały wprowadzone</li>
      <li>wybrane pola w generowanej ofercie PDF</li>
    </ul>

    <h3 class="font-semibold text-hub-ink">4.3. Formularze publiczne (audyt PV i leady ze stron WWW)</h3>
    <p class="text-slate-600">
      Dotyczy m.in. <span class="font-mono text-xs">/f/audyt-pv</span>, uniwersalnego formularza
      <span class="font-mono text-xs">/f/www</span> oraz formularzy programów
      (<span class="font-mono text-xs">/f/czyste-powietrze</span>, <span class="font-mono text-xs">/f/ai</span>,
      <span class="font-mono text-xs">/f/energetyka</span> i innych skonfigurowanych w systemie),
      także gdy są osadzone na stronach trzecich (embed / widget).
    </p>
    <ul class="list-disc space-y-1 pl-5">
      <li>imię i nazwisko (lub nazwa), telefon, e-mail</li>
      <li>dane firmowe z formularza CzapskiCRM: NIP, pełna nazwa firmy, branża</li>
      <li>treść wiadomości / cel biznesowy / uwagi (jeśli podane)</li>
      <li>opcjonalnie dane osoby polecającej (imię i nazwisko, e-mail)</li>
      <li>zaznaczenie zgody na politykę prywatności (checkbox RODO)</li>
      <li>adres strony źródłowej (URL / host / ścieżka), z której wysłano formularz — do atrybucji leada</li>
      <li>opcjonalnie parametry kampanii (UTM, gclid, fbclid), jeśli obecne w adresie strony</li>
      <li>dane techniczne ochrony formularza: adres IP (rate limit), wynik weryfikacji Cloudflare Turnstile (gdy włączona)</li>
      <li>przypisanie do biura / partnera i zapis jako lead w CRM</li>
    </ul>

    <h3 class="font-semibold text-hub-ink">4.4. Dane techniczne</h3>
    <ul class="list-disc space-y-1 pl-5">
      <li>logi serwera, logi błędów, statusy synchronizacji/backup (jeśli włączone)</li>
      <li>rejestr dostępu do kart kontaktów (RODO access log)</li>
      <li>pliki cookie sesji / CSRF oraz storage przeglądarki (PWA, kolejka offline, preferencje UI)</li>
    </ul>
  </section>

  <section class="space-y-2">
    <h2 class="text-lg font-bold text-hub-ink">5. Cele i podstawy prawne</h2>
    <div class="overflow-x-auto rounded-xl border border-slate-200">
      <table class="w-full min-w-[36rem] text-left text-xs sm:text-sm">
        <thead class="bg-slate-50 text-[11px] uppercase tracking-wide text-slate-500">
          <tr>
            <th class="px-3 py-2">Cel</th>
            <th class="px-3 py-2">Podstawa (RODO)</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr>
            <td class="px-3 py-2">Prowadzenie procesów sprzedaży i obsługi leadów / programów</td>
            <td class="px-3 py-2">art. 6 ust. 1 lit. b (umowa / działania przedumowne) lub lit. f (prawnie uzasadniony interes Administratora i partnerów)</td>
          </tr>
          <tr>
            <td class="px-3 py-2">Konto użytkownika, autoryzacja, 2FA, bezpieczeństwo dostępu</td>
            <td class="px-3 py-2">art. 6 ust. 1 lit. f (bezpieczeństwo systemów) oraz lit. b (umowa współpracy)</td>
          </tr>
          <tr>
            <td class="px-3 py-2">Komunikacja biuro ↔ handlowiec (komentarze, powiadomienia, e-mail SMTP)</td>
            <td class="px-3 py-2">art. 6 ust. 1 lit. f / b</td>
          </tr>
          <tr>
            <td class="px-3 py-2">Audyt, logi, rejestr dostępu, retencja</td>
            <td class="px-3 py-2">art. 6 ust. 1 lit. c (obowiązki prawne, o ile dotyczą) oraz lit. f (rozliczalność, bezpieczeństwo)</td>
          </tr>
          <tr>
            <td class="px-3 py-2">Zgoda użytkownika CRM na zasady przetwarzania danych klientów w pracy</td>
            <td class="px-3 py-2">art. 6 ust. 1 lit. a (zgoda) - w zakresie potwierdzenia w aplikacji</td>
          </tr>
          <tr>
            <td class="px-3 py-2">Lookup NIP w rejestrach publicznych</td>
            <td class="px-3 py-2">art. 6 ust. 1 lit. f (weryfikacja kontrahenta) - dane z rejestrów publicznych</td>
          </tr>
          <tr>
            <td class="px-3 py-2">Formularze publiczne (audyt PV, /f/www i programy) oraz współpraca partnerska</td>
            <td class="px-3 py-2">art. 6 ust. 1 lit. b / f; w razie marketingu poza CRM - osobna zgoda</td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>

  <section class="space-y-2">
    <h2 class="text-lg font-bold text-hub-ink">6. Odbiorcy i powierzenie</h2>
    <ul class="list-disc space-y-1 pl-5">
      <li><strong>Użytkownicy CRM</strong> - w zakresie uprawnień roli (handlowiec widzi zwykle własne leady; koordynator/admin - szerszy wgląd).</li>
      <li><strong>Hosting / infrastruktura</strong> - serwer, na którym działa CRM (baza SQLite, pliki w katalogu danych niedostępnym publicznie przez WWW).</li>
      <li><strong>Dostawca poczty SMTP</strong> - gdy włączono wysyłkę (np. Google Workspace / Gmail) - treść resetu hasła lub powiadomienia.</li>
      <li><strong>Cloudflare Turnstile</strong> - gdy włączona ochrona botów na formularzach publicznych (weryfikacja tokenu, bez treści wiadomości formularza).</li>
      <li><strong>Rejestry publiczne</strong> - przy lookup NIP (MF VAT; opcjonalnie CEiDG) - zapytanie identyfikatora NIP.</li>
      <li>Dane nie są sprzedawane. Udostępnienie organom następuje wyłącznie gdy wymaga tego prawo.</li>
    </ul>
  </section>

  <section class="space-y-2">
    <h2 class="text-lg font-bold text-hub-ink">7. Przekazywanie poza EOG</h2>
    <p>
      Domyślnie dane są przetwarzane na infrastrukturze Administratora w EOG.
      Jeżeli dostawca SMTP lub inna usługa chmurowa przetwarza dane poza EOG (np. USA),
      przekazywanie odbywa się na podstawie standardowych klauzul umownych / mechanizmów przewidzianych w RODO
      stosowanych przez danego dostawcę. Szczegóły zależą od skonfigurowanego SMTP / hostingu.
    </p>
  </section>

  <section class="space-y-2">
    <h2 class="text-lg font-bold text-hub-ink">8. Okres przechowywania</h2>
    <ul class="list-disc space-y-1 pl-5">
      <li><strong>Konta użytkowników</strong> - przez okres współpracy, potem do usunięcia/dezaktywacji przez admina.</li>
      <li><strong>Leady, kontakty, komentarze, załączniki, montaże, raporty</strong> - przez okres obsługi sprawy i rozliczeń, nie dłużej niż wymagają przepisy i uzasadniony interes (chyba że Administrator ustali krótszą retencję).</li>
      <li><strong>Rejestr dostępu RODO</strong> - domyślnie 365 dni (konfigurowalne w panelu admina, min. 30).</li>
      <li><strong>Logi bezpieczeństwa / audyt</strong> - przez okres niezbędny do kontroli i rozliczalności.</li>
      <li><strong>Tokeny resetu hasła</strong> - krótkotrwałe (ok. 1 godziny).</li>
      <li><strong>Sesje</strong> - do wylogowania lub wygaśnięcia / unieważnienia (np. po zmianie hasła).</li>
      <li><strong>Cache PWA / kolejka offline</strong> - w przeglądarce użytkownika, do wyczyszczenia danych witryny.</li>
    </ul>
  </section>

  <section class="space-y-2">
    <h2 class="text-lg font-bold text-hub-ink">9. Prawa osób, których dane dotyczą</h2>
    <p>Zgodnie z RODO przysługuje m.in. prawo do: dostępu, sprostowania, usunięcia, ograniczenia przetwarzania, przenoszenia, sprzeciwu oraz skargi do Prezesa UODO (uodo.gov.pl).</p>
    <p>
      Wnioski można kierować na
      <a class="font-semibold text-hub underline" href="mailto:<?= e($contact) ?>"><?= e($contact) ?></a>
      lub
      <a class="font-semibold text-hub underline" href="mailto:<?= e($itContact) ?>"><?= e($itContact) ?></a>.
      Użytkownicy CRM mogą też aktualizować część danych w profilu (np. nazwę wyświetlaną, hasło, 2FA).
    </p>
  </section>

  <section class="space-y-2">
    <h2 class="text-lg font-bold text-hub-ink">10. Obowiązki użytkowników CRM</h2>
    <p>Użytkownicy (handlowcy i personel) przetwarzają dane klientów wyłącznie w celach służbowych CzapskiCRM. Zobowiązują się m.in. do:</p>
    <ul class="list-disc space-y-1 pl-5">
      <li>nieudostępniania danych osobom nieupoważnionym i nieeksportowania ich poza uzasadniony proces</li>
      <li>ochrony haseł i urządzeń; zalecane włączenie 2FA</li>
      <li>korzystania z CRM zgodnie z rolą i instrukcjami Administratora</li>
      <li>potwierdzenia zgody w aplikacji (<span class="font-mono text-xs">/rodo/zgoda</span>) przed dalszą pracą</li>
    </ul>
  </section>

  <section class="space-y-2">
    <h2 class="text-lg font-bold text-hub-ink">11. Bezpieczeństwo</h2>
    <ul class="list-disc space-y-1 pl-5">
      <li>hasła hashowane; sesje podpisane kryptograficznie; ochrona CSRF; nagłówki bezpieczeństwa (CSP)</li>
      <li>opcjonalne 2FA TOTP; unieważnianie sesji po zmianie hasła</li>
      <li>kontrola dostępu do leadów (partner / koordynator / admin)</li>
      <li>audyt zmian i rejestr dostępu do kontaktów</li>
      <li>katalog danych aplikacji niedostępny bezpośrednio z WWW</li>
      <li>limity prób logowania (rate limiting)</li>
    </ul>
  </section>

  <section class="space-y-2">
    <h2 class="text-lg font-bold text-hub-ink">12. Pliki cookie, storage i PWA</h2>
    <ul class="list-disc space-y-1 pl-5">
      <li><strong>Niezbędne</strong>: cookie sesji logowania, token CSRF - wymagane do działania serwisu.</li>
      <li><strong>Lokalne</strong>: preferencje UI, kolejka offline checklisty, status instalacji PWA - w pamięci przeglądarki.</li>
      <li><strong>Service Worker</strong>: cache zasobów statycznych i awaryjny podgląd offline.</li>
      <li>Nie używamy reklamowych trackerów stron trzecich w domyślnej konfiguracji CRM.</li>
    </ul>
  </section>

  <section class="space-y-2">
    <h2 class="text-lg font-bold text-hub-ink">13. Zautomatyzowane decyzje</h2>
    <p>
      System nie podejmuje wobec klientów decyzji wyłącznie zautomatyzowanych wywołujących skutki prawne w rozumieniu art. 22 RODO.
      Funkcje typu round-robin przypisania leadów służą organizacji pracy biura i mogą być nadpisane przez uprawnionych użytkowników.
    </p>
  </section>

  <section class="space-y-2">
    <h2 class="text-lg font-bold text-hub-ink">14. Zmiany polityki</h2>
    <p>
      Aktualną wersję publikujemy pod adresem
      <a class="font-semibold text-hub underline" href="/polityka-prywatnosci">/polityka-prywatnosci</a>
      oraz oznaczamy numerem wersji (<strong><?= e($version) ?></strong>).
      Przy istotnej zmianie użytkownicy CRM mogą zostać poproszeni o ponowne potwierdzenie zgody w aplikacji.
    </p>
  </section>

  <section class="space-y-2">
    <h2 class="text-lg font-bold text-hub-ink">15. Kontakt</h2>
    <p>
      Pytania o prywatność i RODO:
      <a class="font-semibold text-hub underline" href="mailto:<?= e($contact) ?>"><?= e($contact) ?></a>,
      IT: <a class="font-semibold text-hub underline" href="mailto:<?= e($itContact) ?>"><?= e($itContact) ?></a>.
    </p>
  </section>

  <p class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-xs text-slate-500">
    Dokument odzwierciedla funkcje obecne w CzapskiCRM na dzień <?= e($updated) ?>.
    Nie stanowi porady prawnej - w razie potrzeby Administrator może go uzupełnić o pełne dane rejestrowe i opinię IOD / prawnika.
  </p>
</article>
