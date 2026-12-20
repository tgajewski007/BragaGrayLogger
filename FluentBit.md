# Fluent Bit: OpenTelemetry do Grayloga przez GELF

Poniższy przykład jest punktem wyjścia dla Fluent Bit **4.2.2**. Aplikacja
wysyła logi jako OTLP/HTTP, a osobny kontener Fluent Bit przekształca je i
wysyła do wejścia GELF TCP w Graylogu:

```text
braga/graylogger → OTLP/HTTP → Fluent Bit → GELF TCP → Graylog
                                  ↓
                            bufor dyskowy
```

**Status:** konfiguracja i mapowanie są oparte na dokumentacji oraz kodzie
Fluent Bit 4.2.2 i zainstalowanych zależności PHP, ale nie zostały uruchomione
w tym środowisku. Przed produkcyjnym użyciem wykonaj testy z końca dokumentu,
w tym porównanie pól z obecną ścieżką GELF TCP. Przykład nie gwarantuje pełnej
zgodności wszystkich wartości kontekstu.

## 1. Graylog

Uruchom w Graylogu wejście **GELF TCP**, dostępne z kontenera Fluent Bit.
Przykłady niżej używają hosta `graylog` i portu `12201` — zastąp je adresem i
portem rzeczywistego wejścia. `localhost` wewnątrz kontenera Fluent Bit oznacza
ten kontener, a nie serwer aplikacji ani Grayloga.

Na tym odcinku Fluent Bit wysyła JSON GELF z bajtem NUL na końcu każdej
wiadomości. Odbiorcą jest wejście **GELF TCP Grayloga**, nie wejście TCP JSON
Fluent Bit, które było przedmiotem wcześniejszej próby.

## 2. Aplikacja PHP

Przed pierwszym użyciem loggera skonfiguruj pełny URL kończący się na
`/v1/logs`:

```php
use braga\graylogger\Factory;
use braga\graylogger\OpenTelemetryConfig;
use Monolog\Level;

Factory::setStartupConfig(new OpenTelemetryConfig(
    'CB',
    'http://fluent-bit:4318/v1/logs',
    Level::Notice,
    null,
    5.0
));
```

Nazwa `fluent-bit` musi być rozwiązywana z kontenera aplikacji. Jeśli aplikacja
działa poza siecią Compose, użyj odpowiedniego adresu i wystaw port wejścia
Fluent Bit tylko tam, gdzie jest to potrzebne. Klas loggerów i wywołań
`BaseLogger` nie trzeba zmieniać.

Handler OpenTelemetry używa tu OTLP/HTTP z Protobuf, a nie wejścia Fluent Bit
`http` z ogólnym JSON. `FingersCrossedHandler` nadal buforuje wpisy do
osiągnięcia ustawionego poziomu; wpisy poniżej progu, które nie zostaną
aktywowane, mogą w ogóle nie dotrzeć do Fluent Bit.

## 3. Kontener Fluent Bit

Przykładowy fragment `docker-compose.yaml`. Aplikacja i Fluent Bit muszą być
w tej samej sieci Compose, a Graylog musi być osiągalny z Fluent Bit. Utwórz
pliki `fluent-bit.yaml` i `otel_to_gelf.lua` z kolejnych sekcji w katalogu
Compose.

```yaml
services:
  fluent-bit:
    image: fluent/fluent-bit:4.2.2
    restart: unless-stopped
    command: ["-c", "/fluent-bit/etc/fluent-bit.yaml"]
    environment:
      GRAYLOG_HOST: "graylog"
      GRAYLOG_PORT: "12201"
      GELF_SOURCE: "cobrador"
    volumes:
      - ./fluent-bit.yaml:/fluent-bit/etc/fluent-bit.yaml:ro
      - ./otel_to_gelf.lua:/fluent-bit/etc/otel_to_gelf.lua:ro
      - fluent-bit-data:/fluent-bit/storage

volumes:
  fluent-bit-data:
```

`GELF_SOURCE` jest zapasową, jawną nazwą źródła, gdy OTLP nie zawiera
`host.name`. Ustaw ją zgodnie ze środowiskiem. Nie musi być równa nazwie hosta
aplikacji — sprawdź to, jeśli istniejące wyszukiwania zależą od pola `source`.
Port `4318` nie musi być publikowany na hoście, jeśli aplikacja łączy się przez
wspólną sieć kontenerów.

## 4. Konfiguracja `fluent-bit.yaml`

```yaml
service:
  flush: 1
  log_level: info
  storage.path: /fluent-bit/storage
  storage.sync: normal
  storage.checksum: on

pipeline:
  inputs:
    - name: opentelemetry
      listen: 0.0.0.0
      port: 4318
      tag: braga.otel
      logs_metadata_key: otlp
      logs_body_key: log
      storage.type: filesystem

  filters:
    - name: lua
      match: braga.otel*
      script: /fluent-bit/etc/otel_to_gelf.lua
      call: otel_to_gelf
      time_as_table: true
      protected_mode: true

  outputs:
    - name: gelf
      match: braga.otel*
      host: ${GRAYLOG_HOST}
      port: ${GRAYLOG_PORT}
      mode: tcp
      gelf_host_key: host
      gelf_short_message_key: short_message
      gelf_level_key: level
      retry_limit: false
      storage.total_limit_size: 1G
```

Wyjście GELF korzysta z czasu zdarzenia Fluent Bit, jeśli w przekształconym
rekordzie nie ma osobnego pola `timestamp`. Wejście OTLP w wersji 4.2.2 ustawia
czas zdarzenia na podstawie czasu wpisu OTLP, a przy jego braku stosuje czas
obserwacji lub odbioru. Filtr poniżej zwraca kod `2`, zachowując ten czas.

`retry_limit: false` oznacza ponawianie bez limitu liczby prób, **nie bez limitu
miejsca**. Limit `1G` jest przykładowy; po jego osiągnięciu Fluent Bit może
usuwać najstarsze porcje danych wyjścia. Ustal limit, monitoring, retencję i
pojemność wolumenu dla własnego wdrożenia.

## 5. Mapowanie `otel_to_gelf.lua`

Wersja 4.2.2 umieszcza treść OTLP pod kluczem `log`, a atrybuty i poziom w
metadanych `otlp`. Handler OpenTelemetry z obecnego `composer.lock` przekazuje
oryginalny kontekst jako atrybut `context` oraz osobne atrybuty `context.*`.
Skrypt korzysta z mapy `context`, aby nie dublować pól.

```lua
local levels = {
    DEBUG = 7, INFO = 6, NOTICE = 5, WARNING = 4,
    ERROR = 3, CRITICAL = 2, ALERT = 1, EMERGENCY = 0
}

local function safe_key(key)
    -- Odpowiada zamianie niedozwolonych znaków na '-' w formatterze Monologa.
    return tostring(key):gsub("[^%w_.-]", "-")
end

local function scalar(value)
    local kind = type(value)
    if kind == "string" or kind == "number" then
        return value
    end
    if kind == "boolean" then
        return value and 1 or 0
    end
    return nil
end

function otel_to_gelf(tag, timestamp, group, metadata, record)
    local otlp = metadata.otlp or {}
    local attributes = otlp.attributes or {}
    local resource = (group.resource or {}).attributes or {}
    local scope = group.scope or {}
    local message = record.log
    local source = resource["host.name"]

    if type(source) ~= "string" or source == "" then
        source = os.getenv("GELF_SOURCE") or ""
    end
    if source == "" then
        error("Brak host.name i GELF_SOURCE")
    end
    if type(message) ~= "string" or message == "" then
        error("Brak niepustej tekstowej wiadomości OTLP")
    end

    local level = levels[string.upper(otlp.severity_text or "")]
    if level == nil then
        error("Nieznany poziom OTLP: " .. tostring(otlp.severity_text))
    end

    local result = {
        host = source,
        short_message = message,
        level = level
    }
    if type(scope.name) == "string" and scope.name ~= "" then
        result.facility = scope.name
    end

    -- Najpierw extra, następnie context, tak jak w formatterze GELF Monologa.
    if type(attributes.extra) == "table" then
        for key, value in pairs(attributes.extra) do
            local converted = scalar(value)
            if converted ~= nil then
                result[safe_key(key)] = converted
            end
        end
    end
    if type(attributes.context) == "table" then
        for key, value in pairs(attributes.context) do
            local converted = scalar(value)
            if converted ~= nil then
                result["ctxt_" .. safe_key(key)] = converted
            end
        end
    end

    return 2, timestamp, metadata, result
end
```

Wyjście GELF dodaje `_` do pól dodatkowych: np. `ctxt_logID` staje się w
przesyłanym GELF `_ctxt_logID`. Graylog przetwarza je jako pole dodatkowe
`ctxt_logID`. `_` jest częścią zapisu GELF, a `ctxt_` jest naszym mapowaniem
kontekstu. Kanał Monologa jest pobierany z nazwy scope OTLP i wysyłany jako
pole dodatkowe `facility`.

Skrypt jest celowo ograniczony do pól skalarnych. Zagnieżdżone tablice i
obiekty w `context` lub `extra` są pomijane, zamiast udawać zgodność z
serializacją `GelfMessageFormatter`. Jeśli aplikacja ich używa, należy dobrać
sprawdzoną serializację i obsługę długości, zanim ten wariant zastąpi TCP.
Również kolizje kluczy po normalizacji, puste komunikaty, wartości `null`, długie
pola i inne tryby atrybutów handlera wymagają osobnego sprawdzenia. Błąd Lua w
trybie chronionym jest raportowany przez Fluent Bit; nie zakładaj, że taki
rekord zostanie skutecznie przekazany do Grayloga.

## 6. Bufor, błędy i bezpieczeństwo

* Wolumen `fluent-bit-data` przechowuje bufor poza kontenerem, ale nie chroni
  przed usunięciem wolumenu, awarią hosta ani wyczerpaniem miejsca. Skonfiguruj
  monitoring pojemności, kolejki i błędów wyjścia.
* Sukces OTLP oznacza odpowiedź wejścia Fluent Bit, a nie potwierdzenie
  trwałego zapisu czy indeksacji w Graylogu. GELF TCP również nie jest
  potwierdzeniem zapisu po stronie Grayloga. Przy awariach lub ponowieniach
  możliwe są straty i duplikaty.
* Gdy Fluent Bit nie działa, jego bufor nie przyjmie nowych wpisów. Aktualny
  eksporter PHP nie zapewnia trwałej kolejki; błędy raportuje przez mechanizm
  diagnostyczny OpenTelemetry. Przetestuj wpływ na aplikację i handler plikowy.
* Przykład korzysta z niezaszyfrowanej sieci wewnętrznej. W sieciach, którym
  nie ufasz, skonfiguruj TLS, uwierzytelnianie i ograniczenia dostępu dla obu
  odcinków. Nie wystawiaj wejścia OTLP publicznie bez zabezpieczeń.

## 7. Sprawdzenie przed wdrożeniem

1. Sprawdź konfigurację: `docker compose run --rm fluent-bit --dry-run -c /fluent-bit/etc/fluent-bit.yaml`.
2. Uruchom Fluent Bit i wyślij z aplikacji kilka wpisów jednym żądaniem, w tym
   `debug`, a następnie `notice`, aby aktywować bufor. Sprawdź logi Fluent Bit
   oraz liczbę rekordów w Graylogu.
3. Porównaj z dotychczasowym GELF TCP: `message`, `source`, `timestamp`,
   `level`, `facility`, `ctxt_logID`, `ctxt_IP` i własne `ctxt_*`. Sprawdź
   także wyjątek, polskie znaki, długie teksty, tablice oraz kolizje nazw.
4. Zatrzymaj Grayloga, wyślij wpisy, sprawdź wzrost bufora, uruchom Grayloga i
   sprawdź dostarczenie. Powtórz z restartem Fluent Bit i z pełnym wolumenem.
5. Zatrzymaj Fluent Bit i sprawdź czas odpowiedzi aplikacji, diagnostykę OTLP
   oraz zapis plikowy. Sprawdź dostęp do wejścia z nieuprawnionych sieci.

## Źródła

* [Wejście OpenTelemetry Fluent Bit 4.2](https://docs.fluentbit.io/manual/4.2/data-pipeline/inputs/opentelemetry)
* [Filtr Lua i dostęp do metadanych OTLP](https://docs.fluentbit.io/manual/data-pipeline/filters/lua)
* [Wyjście GELF Fluent Bit](https://docs.fluentbit.io/manual/3.2/pipeline/outputs/gelf)
* [Buforowanie Fluent Bit](https://docs.fluentbit.io/manual/data-pipeline/buffering)
* [Format GELF i pola dodatkowe Grayloga](https://go2docs.graylog.org/current/getting_in_log_data/gelf_format.html)
