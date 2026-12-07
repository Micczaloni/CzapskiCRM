<?php
declare(strict_types=1);

namespace Crm;

/**
 * Przykładowe dane demo — programy Doradztwo i Szkolenia.
 * Wszystkie firmy, osoby, numery i adresy są zmyślone (e-maile w domenie example.com).
 */
final class ProgramInboxSeed
{
    /** @return array{ok:bool,created:list<array{slug:string,id:int,label:string}>,message:string} */
    public static function run(string $byEmail = 'office@example.com'): array
    {
        FeatureSchema::migrate();
        $by = strtolower(trim($byEmail));
        if ($by === '') {
            $by = 'office@example.com';
        }
        $created = [];
        $now = time();
        $day = 86400;

        // [program, tytuł, osoba, firma, miasto, kwota, etap, dni temu, wiadomość z formularza|null, komentarze, aktywności, powód odrzucenia]
        $specs = [
            ['consulting', 'Audyt procesu sprzedaży', 'Bartosz Zieliński', 'Zielony Ogród Sp. z o.o.', 'Poznań', 18500, 'PREPARATION', 12,
                'Szukamy firmy, która przeanalizuje nasz proces sprzedaży w 3 oddziałach.',
                ['Rozmowa wstępna: 3 oddziały, 14 handlowców. Klient chce ofertę do końca miesiąca.', 'Oferta wysłana — czekamy na decyzję zarządu.'],
                [['call', 11, 'Rozmowa wstępna — zebranie potrzeb'], ['meeting', 6, 'Spotkanie w siedzibie klienta'], ['email', 2, 'Wysłano ofertę PDF']], null],
            ['consulting', 'Wdrożenie CRM w sieci piekarni', 'Magdalena Wróbel', 'Piekarnia Złoty Kłos', 'Kraków', 7200, 'NEW', 1,
                'Prosimy o wycenę wdrożenia CRM dla 4 punktów sprzedaży.',
                [], [], null],
            ['consulting', 'Stała opieka doradcza — 12 miesięcy', 'Paweł Szymański', 'TechNova Solutions', 'Wrocław', 42000, 'WON', 26,
                null,
                ['Umowa podpisana na 12 miesięcy, start od przyszłego poniedziałku.'],
                [['call', 25, 'Pierwszy kontakt z polecenia'], ['meeting', 18, 'Prezentacja zakresu współpracy'], ['email', 4, 'Umowa odesłana z podpisem']], null],
            ['consulting', 'Analiza lejka sprzedaży B2B', 'Karolina Mazur', 'Mazur i Partnerzy Kancelaria', 'Gdańsk', 15600, 'IN_PROCESS', 7,
                'Chcemy uporządkować obsługę zapytań od klientów biznesowych.',
                ['Spotkanie wstępne odbyte — klient przygotowuje brief.'],
                [['call', 6, 'Rozmowa — omówienie potrzeb']], null],
            ['consulting', 'Optymalizacja obsługi klienta', 'Michał Pawlak', 'AutoSerwis Pawlak', 'Łódź', 9800, 'LOSE', 20,
                null,
                ['Klient wybrał tańszą ofertę konkurencji.'],
                [['call', 19, 'Rozmowa — przedstawienie oferty']], 'Wybrali tańszą ofertę'],
            ['consulting', 'Strategia pozyskiwania klientów', 'Natalia Krajewska', 'Studio Urody Bella', 'Lublin', 5400, 'NEW', 0,
                'Chciałabym porozmawiać o tym, jak pozyskiwać więcej stałych klientek.',
                [], [], null],
            ['consulting', 'Reorganizacja działu handlowego', 'Grzegorz Wojciechowski', 'Budimex-Pol Konstrukcje', 'Katowice', 67000, 'PREPARATION', 15,
                null,
                ['Duży projekt — 3 etapy, oferta w przygotowaniu.', 'Klient prosi o harmonogram prac.'],
                [['meeting', 14, 'Warsztat z zarządem'], ['call', 5, 'Doprecyzowanie zakresu']], null],
            ['consulting', 'Konsultacja cennika i rabatów', 'Anna Kowalska', 'Kowalska Design', 'Warszawa', 3200, 'IN_PROCESS', 4,
                'Potrzebuję pomocy w ułożeniu cennika usług projektowych.',
                ['Umówiony termin konsultacji online.'],
                [['email', 3, 'Potwierdzenie terminu']], null],
            ['consulting', 'Wdrożenie raportowania sprzedaży', 'Marek Nowak', 'Nowak Logistyka', 'Bydgoszcz', 12800, 'EXECUTING', 32,
                null,
                ['Projekt w realizacji — pierwszy raport gotowy.'],
                [['meeting', 30, 'Spotkanie startowe'], ['call', 9, 'Status projektu']], null],

            ['workshops', 'Techniki sprzedaży dla zespołu', 'Aleksandra Kubiak', 'EduSmart Akademia', 'Warszawa', 12400, 'IN_PROCESS', 8,
                'Szkolenie sprzedażowe dla 15 osób, najlepiej w przyszłym miesiącu.',
                ['Wysłano program szkolenia, klient konsultuje termin.'],
                [['call', 7, 'Rozmowa o programie'], ['email', 5, 'Wysłano agendę']], null],
            ['workshops', 'Obsługa gościa hotelowego', 'Rafał Jabłoński', 'Hotel Pod Jabłonią', 'Zakopane', 8900, 'WON', 18,
                null,
                ['Termin ustalony, zaliczka opłacona.'],
                [['call', 17, 'Pierwszy kontakt'], ['email', 3, 'Potwierdzenie terminu i faktura']], null],
            ['workshops', 'Warsztaty dla wolontariuszy', 'Dorota Michalska', 'Fundacja Zielone Jutro', 'Toruń', 4300, 'NEW', 2,
                'Czy prowadzicie warsztaty komunikacji dla wolontariuszy?',
                [], [], null],
            ['workshops', 'Cykl 4 szkoleń dla dyspozytorów', 'Łukasz Górski', 'LogiTrans Spedycja', 'Szczecin', 21000, 'PREPARATION', 10,
                null,
                ['Oferta na 4 spotkania po 6 godzin — do akceptacji.'],
                [['meeting', 9, 'Spotkanie z kierownikiem zmiany'], ['email', 1, 'Wysłano ofertę']], null],
            ['workshops', 'Szkolenie zespołu sprzedaży', 'Monika Sikora', 'Cukiernia Słodki Zakątek', 'Rzeszów', 3600, 'LOSE', 22,
                null,
                ['Klient przesunął szkolenie na przyszły rok.'],
                [['call', 21, 'Rozmowa o terminie']], 'Przesunięte na przyszły rok'],
            ['workshops', 'Warsztat: rozmowy handlowe przez telefon', 'Adam Baran', 'GreenTech Energia', 'Opole', 16800, 'IN_PROCESS', 5,
                'Potrzebujemy warsztatu dla nowych handlowców (8 osób).',
                ['Rozmowa telefoniczna, wysłano program.'],
                [['call', 4, 'Rozmowa — ustalenie liczby osób']], null],
            ['workshops', 'Negocjacje handlowe', 'Tomasz Lewandowski', 'Lewandowski Meble', 'Kielce', 9400, 'WON', 9,
                null,
                ['Szkolenie zamówione na 2 dni.'],
                [['meeting', 8, 'Spotkanie i podpisanie zamówienia']], null],
            ['workshops', 'Szkolenie otwarte — 2 miejsca', 'Ewa Kamińska', 'Kamińska Biuro Rachunkowe', 'Olsztyn', 2400, 'NEW', 0,
                'Chcę zarezerwować 2 miejsca na najbliższe szkolenie otwarte.',
                [], [], null],
            ['workshops', 'Obsługa reklamacji', 'Krzysztof Dąbrowski', 'Dąbrowski Elektro', 'Gorzów Wielkopolski', 5800, 'PREPARATION', 6,
                null,
                ['Klient prosi o dwa warianty terminu.'],
                [['call', 5, 'Rozmowa — zakres szkolenia']], null],
        ];

        $pdo = Db::pdo();
        $i = 0;
        foreach ($specs as [$slug, $label, $name, $company, $city, $value, $stage, $daysAgo, $message, $comments, $activities, $loseReason]) {
            $i++;
            $prefix = $slug === 'workshops' ? 'Szkolenia' : 'Doradztwo';
            $fields = [];
            if ($message !== null) {
                $fields['PUBLIC_FORM'] = '1';
                $fields['PUBLIC_FORM_MESSAGE'] = $message;
            }
            $deal = LocalCrm::createDeal([
                'pipeline' => $slug,
                'title' => $prefix . ' · ' . $label,
                'partner_email' => $by,
                'client_name' => $name . ' (' . $company . ')',
                'client_email' => self::emailFor($name),
                'client_phone' => sprintf('+486%02d%06d', 10 + $i, (123457 * $i) % 1000000),
                'client_address' => $city,
                'opportunity' => (float) $value,
                'fields' => $fields,
            ]);
            $id = (int) ($deal['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }

            if ($stage === 'LOSE') {
                Db::setDealLose($id, 'LOSE', $loseReason ?? 'Brak decyzji');
            } elseif ($stage !== 'NEW') {
                Db::setDealStage($id, $stage);
                try {
                    $fresh = Db::getDeal($id);
                    if ($fresh) {
                        StageAutomations::onStageChanged($fresh, 'NEW', $stage, $by);
                    }
                } catch (\Throwable) {
                    /* automatyzacje są opcjonalne w seedzie */
                }
            }

            foreach ($activities as [$kind, $ago, $note]) {
                DealTimeline::add($id, $kind, $by, date('c', $now - $ago * $day - 3600 * (($i % 5) + 1)), $note);
            }
            foreach ($comments as $text) {
                LocalCrm::addComment($id, ['email' => $by, 'name' => 'Konto Demo'], $text, 0);
            }
            if (in_array($stage, ['NEW', 'IN_PROCESS', 'PREPARATION'], true)) {
                Db::setNextContactAt($id, date('c', $now + (($i % 4) + 1) * $day));
            }

            // Rozłóż daty w czasie, żeby wykresy i prognoza wyglądały realistycznie.
            $createdAt = date('c', $now - $daysAgo * $day - 3600 * (($i % 7) + 1));
            $modified = date('c', $now - (int) floor($daysAgo / 3) * $day - 1800 * ($i % 4));
            $st = $pdo->prepare('UPDATE deals SET date_create = ?, date_modify = ? WHERE id = ?');
            $st->execute([$createdAt, $modified, $id]);

            Db::addAudit($by, 'deal_create', $id, 'seed_program_inbox', null, (string) (Pipelines::get($slug)['label'] ?? $slug));
            $created[] = ['slug' => $slug, 'id' => $id, 'label' => $label];
        }

        Cache::bustDeals();

        return [
            'ok' => true,
            'created' => $created,
            'message' => 'Utworzono ' . count($created) . ' przykładowych leadów (Doradztwo i Szkolenia).',
        ];
    }

    private static function emailFor(string $name): string
    {
        $ascii = strtr(mb_strtolower($name), [
            'ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z',
        ]);
        $ascii = trim((string) preg_replace('/[^a-z]+/', '.', $ascii), '.');
        return $ascii . '@example.com';
    }
}
