# Platforma Zjazdów PROM

Program to [Antragsgrün](https://github.com/CatoTH/antragsgruen) w wydaniu wskazanym w `.github/workflows/prom-image.yml` (`UPSTREAM_VERSION`), z dodatkami PROM:

| Co | Gdzie |
| --- | --- |
| Panel PROM: uczestnicy, obecność, typy głosowań, obieg, protokoły, reguły Izb | `plugins/prom` |
| Szyfrowane połączenie z bazą, tabela wyników Izb, migracje po aktualizacji, sprawdzanie terminów co minutę | `prom/patches` |
| Test reguł głosowania | `prom/tests` |

GitHub Actions buduje z tego obraz `ghcr.io/biuroprom/prom-zjazd`. Głównej gałęzi `main` nie zmieniamy.

## Obsługa

Wszystko, co dotyczy głosowań, robi się w **Panelu PROM** (link w menu). Strony „Votings” programu nie używamy do zakładania ani zamykania głosowań.

1. **Rada i Zjazdy**: Rada Reprezentantów to główna, stała przestrzeń. Każdy Zjazd dodaje się w zakładce „Rada i Zjazdy” (nazwa i daty). Otwiera się sam dwa miesiące przed pierwszym dniem i zamyka dzień po ostatnim o 23:59. Dwa tygodnie później jest usuwany na stałe, ale tylko wtedy, gdy ktoś z administracji pobrał jego archiwum (projekt protokołu, protokoły głosowań, dokumenty z poprawkami). Platforma przypomina o tym e-mailem. Uczestnicy przechodzą z Rady, prawo głosu zatwierdza się osobno.
2. **Uczestnicy**: przypisz kategorię i zatwierdź prawo głosu. Najwyżej jedna osoba z organizacji. Prawo głosu nie przechodzi na kopię przestrzeni, trzeba je zatwierdzić od nowa.
3. **Sprawdź obecność**: na początku, po każdej przerwie i przed głosowaniem. Delegaci potwierdzają obecność jednym przyciskiem na stronie głównej.
4. **Dodaj głosowanie**: wybierz rodzaj i zaznacz jeden lub kilka dokumentów. Większość, podział na Izby i kworum ustawiają się same. Przy kilku pozycjach można głosować osobno albo jednym głosem na wszystkie razem.
5. **Protokół**: do pobrania po każdym głosowaniu, a na końcu projekt protokołu całego posiedzenia lub Zjazdu.
6. **Dokumenty** (tylko Rada): przyjętych dokumentów nie trzymamy na platformie. Zaznacz je, pobierz protokół i usuń na stałe. Usunięcie odblokowuje się dopiero po pobraniu protokołu. Usuniętych danych nie da się przywrócić, poza kopią całej bazy w Azure (14 dni).

| Kategoria | Głosuje | Obecność liczona do kworum | Projekty i poprawki |
| --- | --- | --- | --- |
| Izba Pierwsza, Izba Druga | po zatwierdzeniu | tak | tak |
| Członkowie stowarzyszeni i wspierający | nie | nie | tak |
| Przedstawiciele grup młodzieży | nie | nie | uwagi |
| Organy PROM i goście | nie | nie | według ustawień |

Głosowanie obiegowe ma cztery terminy: poprawki, głosowanie nad poprawkami, tekst końcowy, głosowanie nad stanowiskiem. Raz na minutę polecenie `yii prom/tick` sprawdza terminy, przełącza etapy i wysyła e-maile. Uruchamia je sam kontener, dlatego w Azure trzeba włączyć „Always On”.

## Język i wygląd

- Polskie tłumaczenie: `plugins/prom/messages/pl`. Pojedyncze teksty można zmienić na platformie: Ustawienia → Edytuj teksty.
- Wygląd według nowej strony PROM (prototyp 6): `plugins/prom/assets/prom.css`. Fonty Inter i Schibsted Grotesk (licencja SIL OFL 1.1) trafiają do obrazu przy budowie, strona nie pobiera ich z Google.
- Nagłówek, menu i kafle „Co chcesz zrobić?”: `plugins/prom/LayoutHooks.php`.
- Zieleń #00B300 jest za jasna na biały tekst i na linki, dlatego napisy na zielonych przyciskach są ciemne, a linki mają kolor #0A7A37.
- Nowa strona musi mieć `BASE_LANGUAGE=pl`.

## Zasady liczenia (decyzje Zarządu z 23 grudnia 2026)

- Kworum liczy się z obecności potwierdzonej w sprawdzeniu obecności.
- Zwykła większość: więcej głosów za niż przeciw.
- Większość 2/3: co najmniej 2/3 wszystkich oddanych głosów w każdej Izbie, razem ze wstrzymującymi się. Dokumenty PROM traktują „wstrzymuję się” jako oddany, ważny głos.
- Po zakończeniu głosowania zalogowani uczestnicy widzą, kto jak głosował.
- Głosowania w systemie **nie są tajne**. Wybory i głosowania tajne odbywają się na kartach.

## Ustawienia w Azure (App Service, zmienne środowiskowe)

Haseł nigdy nie zapisujemy w repozytorium.

| Zmienna | Wartość |
| --- | --- |
| `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | dane bazy MySQL |
| `DB_SSL_CA` | `/etc/ssl/certs/ca-certificates.crt` |
| `APP_DOMAIN` | adres strony bez `https://` |
| `RANDOM_SEED` | długi losowy ciąg, ustawiany raz i nigdy niezmieniany |
| `PLUGINS` | `prom` |
| `SITE_SUBDOMAIN` | `std` |
| `AUTO_INIT` | `true` |
| `SITE_ADMIN_EMAIL`, `SITE_TITLE`, `SITE_CONTACT` | pierwsze konto i dane strony |
| `SITE_FUNCTIONALITY` | `1,4,5,6,7,8` |
| `MAILER_DSN`, `MAIL_FROM_EMAIL`, `MAIL_FROM_NAME` | skrzynka do wysyłki powiadomień; bez niej głosowanie obiegowe nikogo nie zawiadomi |
| `TRUSTED_PROXIES` | do ustalenia przy pierwszym uruchomieniu |

## Aktualizacja programu

1. Zrób kopię bazy.
2. Zmień `UPSTREAM_VERSION` i poczekaj na budowę obrazu. Jeśli poprawka nie pasuje do nowego wydania, budowa się zatrzyma.
3. Na wersji testowej ustaw `AUTO_MIGRATE=true`, uruchom ponownie i sprawdź głosowania.
4. Powtórz na wersji właściwej, a potem usuń `AUTO_MIGRATE`.
5. Nie aktualizuj w miesiącu przed Zjazdem.
