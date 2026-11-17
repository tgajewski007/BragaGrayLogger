# Vector jako sidecar dla BragaGrayLogger

Przykładowa konfiguracja przekierowuje istniejące logi GELF TCP przez Vectora,
który buforuje je na dysku podczas niedostępności Grayloga. Biblioteka nie
wymaga zmian, a Graylog korzysta z dotychczasowego inputu GELF TCP:

```text
aplikacja → GELF TCP → Vector → GELF TCP → Graylog
```

**Status: przetestowana w izolowanym środowisku, z ograniczeniami opisanymi
poniżej.** Wyniki nie stanowią gwarancji dostarczenia każdego wpisu.

## Zmiany w aplikacji

Zakładamy, że plik `.env` zawiera `GELF_HOST` i `GELF_PORT` wskazujące na
rzeczywisty serwer Graylog. W konfiguracji istniejącego serwisu aplikacji
zmień tylko dwie wartości `environment`:

```yaml
environment:
  GELF_HOST: vector
  GELF_PORT: 12201
  LOG_LEVEL: ${LOG_LEVEL}
  LOG_FILE: ${LOG_FILE}
```

Resztę konfiguracji aplikacji pozostaw bez zmian. Aplikacja i Vector muszą
należeć do wspólnej sieci Compose. Host wskazany w `.env` musi być osiągalny
z kontenera Vectora; `localhost` oznacza sam kontener Vectora.

## Docker Compose

Do sekcji `services` dopisz:

```yaml
  vector:
    image: timberio/vector:0.61.0-debian
    restart: unless-stopped
    environment:
      GELF_HOST: ${GELF_HOST}
      GELF_PORT: ${GELF_PORT}
      VECTOR_BUFFER_SIZE: ${VECTOR_BUFFER_SIZE:-10737418240}
      VECTOR_DANGEROUSLY_ALLOW_ENV_VAR_INTERPOLATION: "true"
    volumes:
      - ./vector.yaml:/etc/vector/vector.yaml:ro
      - vector-data:/var/lib/vector
```

Do głównej sekcji `volumes` dopisz:

```yaml
volumes:
  vector-data:
```

Jeśli sekcja `volumes` już istnieje, dodaj do niej tylko `vector-data`.
Port Vectora nie wymaga publikowania na hoście. Od wersji 0.57 Vector
domyślnie wyłącza podstawianie zmiennych środowiskowych w swojej konfiguracji,
dlatego przykład jawnie je włącza.

## Konfiguracja Vectora

Utwórz `vector.yaml` obok `docker-compose.yaml`:

```yaml
data_dir: /var/lib/vector

sources:
  braga_logger:
    type: socket
    mode: tcp
    address: "0.0.0.0:12201"
    framing:
      method: character_delimited
      character_delimited:
        delimiter: "\0"
    decoding:
      codec: bytes

sinks:
  graylog:
    type: socket
    mode: tcp
    inputs:
      - braga_logger
    address: "${GELF_HOST}:${GELF_PORT}"
    encoding:
      codec: text
    framing:
      method: character_delimited
      character_delimited:
        delimiter: "\0"
    buffer:
      type: disk
      max_size: ${VECTOR_BUFFER_SIZE}
      when_full: block
```

Przykład rozdziela komunikaty bajtem NUL wymaganym przez GELF TCP i przekazuje
ich treść bez celowego przebudowywania pól GELF. Katalog danych Vectora musi
być zapisywalny przez jego proces.

## Rozmiar bufora

Domyślny limit to 10 GiB. W `.env` można go ustawić w bajtach, np.:

```dotenv
# 1 GiB
VECTOR_BUFFER_SIZE=1073741824

# 10 GiB: 10737418240
# 100 GiB: 107374182400
```

Przy `when_full: block` Vector wstrzymuje przepływ danych, gdy bufor jest
pełny. Nie oznacza to natychmiastowego wyjątku w aplikacji: połączenie TCP i
bufory systemowe mogą przez pewien czas przyjmować dane, a zapis aplikacji
może się zablokować. Dostępną pojemność wolumenu i limit trzeba dobrać do
tempa logowania i przewidywanego czasu niedostępności Grayloga.

## Ograniczenia i testy

- Żaden z odcinków TCP nie potwierdza przyjęcia konkretnego logu przez drugą
  aplikację. Udany zapis do socketu nie dowodzi utrwalenia go w Vectorze ani
  przetworzenia w Graylogu. Możliwe są utrata lub duplikaty.
- Vector synchronizuje bufor dyskowy okresowo; dane oczekujące na synchronizację
  mogą zostać utracone przy awarii. Usunięcie wolumenu usuwa kolejkę.
- Istniejący `FingersCrossedHandler` wysyła bufor aplikacji dopiero po
  osiągnięciu skonfigurowanego poziomu aktywacji.
- Przed wdrożeniem sprawdź `docker compose config` oraz walidację Vectora,
  wysłanie kilku komunikatów i zgodność ich pól w Graylogu. Następnie zatrzymaj
  Grayloga, wyślij logi, zrestartuj Vectora i sprawdź dostarczenie po powrocie
  Grayloga. Przetestuj też niedostępny Vector i zapełniony bufor.

## Wyniki testu z 17 listopada 2026

W WSL 2 uruchomiono izolowany stack z Vector 0.61.0, Graylog 5.2, MongoDB 5.0,
Elasticsearch 7.10.2 oraz niezmodyfikowanym BragaGrayLogger na PHP 8.2.

- Konfiguracje Compose i Vectora przeszły walidację. Wpisy kontrolne dotarły do
  Grayloga z zachowaniem wiadomości, poziomu, czasu oraz pól kontekstu.
- Podczas wyłączenia Grayloga wysłano 30 ponumerowanych wpisów. Po wymuszonym
  zatrzymaniu Vectora i jego ponownym uruchomieniu odczytano 30 wpisów z bufora;
  po przywróceniu Grayloga wszystkie 30 znalazło się w jego indeksie.
- Przy wyłączonym Vectorze wywołanie loggera zgłosiło wyjątek połączenia.
- W próbie obciążeniowej przy wyłączonym Graylogu i limicie bufora 256 MiB
  aplikacja zakończyła pierwszą serię 15 000 dużych wpisów, ale następna seria
  nie zakończyła się w ciągu 20 sekund. Po wymuszonym restarcie Vector zgłosił
  4401 wpisów w buforze dyskowym. Nie porównano kompletności wszystkich wpisów
  tej próby; wynik pokazuje jednak, że zakończenie wysyłki przez TCP nie jest
  potwierdzeniem utrwalenia każdego logu w buforze.

Powyższe testy nie potwierdzają zachowania przy awarii hosta, wszystkich
scenariuszy zapełnienia dysku ani niezawodnego dostarczenia przez TCP.

Dokumentacja: [input socket Vectora](https://vector.dev/docs/reference/configuration/sources/socket/),
[output socket i bufor](https://vector.dev/docs/reference/configuration/sinks/socket/),
[gwarancje potwierdzeń](https://vector.dev/docs/architecture/end-to-end-acknowledgements/).
