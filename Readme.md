## Readme BragaGrayLogger,  wrapper for GrayLog ##


Required Graylog configuration: 
TODO:

Konfiguracja opcjonalnego sidecara: [Vector jako sidecar](VectorSidecar.md).

## OpenTelemetry / Fluent Bit

Domyślna konfiguracja `GrayLoggerConfig` nadal wysyła GELF przez TCP.
Zależności OpenTelemetry są instalowane przez Composer razem z biblioteką.

Następnie przed pierwszym użyciem loggera należy wywołać:

```php
use braga\graylogger\Factory;
use braga\graylogger\OpenTelemetryConfig;
use Monolog\Level;

Factory::setStartupConfig(new OpenTelemetryConfig(
    'CB',
    'http://fluent-bit:4318/v1/logs',
    Level::Notice,
    null, // opcjonalna ścieżka dotychczasowego logu plikowego
    5.0   // timeout HTTP w sekundach
));
```

Adres to pełny endpoint logów OTLP/HTTP, a nie adres wejścia HTTP JSON Fluent Bit. Należy włączyć wejście `opentelemetry` i skonfigurować wyjście do Grayloga oraz bufor. Konfiguracja dotyczy loggerów tworzonych po jej ustawieniu; istniejące instancje pozostają w cache. `BaseLogger` i klasy pochodne nie wymagają zmian. Nadal działa dotychczasowy `FingersCrossedHandler` i opcjonalny handler plikowy.

Przed pierwszym pobraniem loggera trzeba wywołać `Factory::setStartupConfig()`; bez konfiguracji fabryka zgłasza `LogicException`. Fabryka przechowuje przekazany obiekt konfiguracji, dlatego jego późniejsze zmiany mogą wpłynąć na loggery utworzone później.

Handler OpenTelemetry przekazuje rekordy OTLP; nie tworzy automatycznie pól GELF `ctxt_*` ani `facility`. Odtworzenie tych pól, poziomu, czasu i hosta wymaga mapowania we Fluent Bit i testów z docelową wersją Grayloga. Nie jest ono częścią tej konfiguracji.

Eksport odbywa się przez procesor OpenTelemetry `SimpleLogRecordProcessor`, bez dodatkowego buforowania w bibliotece i z wyłączonymi ponowieniami transportu. OpenTelemetry może raportować błędy eksportu przez własny mechanizm diagnostyczny, a nie w taki sam sposób jak GELF TCP; nie należy traktować logu plikowego jako gwarantowanego fallbacku. Potwierdzenie OTLP nie gwarantuje trwałego zapisu ani dostarczenia do Grayloga. W produkcji należy monitorować błędy eksportu i skonfigurować trwały bufor oraz limity Fluent Bit.
