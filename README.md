# Google Informal ICU i18n Translator

A translation provider for [eugene-erg/icu-i18n-translator](https://github.com/EugeneErg/ICU-i18n-translator)
backed by the free (informal) Google Translate endpoint. The translator hands the provider plain texts with
`{{_N_}}` placeholders, never ICU structure: plural and select forms are handled by the translator itself.

> The informal endpoint has no SLA and can change or rate-limit at any time. Use it for development and
> drafts, and put a reliable provider first in a `ProviderChain` for production.

## Installation

```bash
composer require eugene-erg/google-informal-icu-i18n-translator
```

Requires PHP 8.2+, `ext-intl` and `eugene-erg/icu-i18n-translator` 2.x, 3.x or 4.x.

Then a PSR-18 HTTP client with PSR-17 factories, for example `guzzlehttp/guzzle` with `guzzlehttp/psr7`, or
`symfony/http-client` with `nyholm/psr7`.

Up to 2.x the package was named `eugene-erg/google-informal-icu-i18n-translate`, unlike its repository; from 3.0 it
is `eugene-erg/google-informal-icu-i18n-translator`. The code is the same: replace the name in `composer.json`.

## Usage

```php
use EugeneErg\GoogleInformalIcuI18nTranslator\Client\Client;
use EugeneErg\GoogleInformalIcuI18nTranslator\Client\PsrClient;
use EugeneErg\GoogleInformalIcuI18nTranslator\GoogleInformalTranslator;
use EugeneErg\ICUMessageFormatParser\Parser;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\SourceText;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationRequest;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\Variable;

$google = new GoogleInformalTranslator(
    client: new Client(new PsrClient($httpClient, $requestFactory, $streamFactory), 'https://translate.googleapis.com'),
    parser: new Parser(),
    cache: $psr16Cache,          // caches the list of supported languages
    maxBatchLength: 30000,       // optional, characters per batch request
);

$text = new SourceText(['Hello, ', new Variable(0)]);
$google->translate(new TranslationRequest([$text], toLocale: 'ru', fromLocale: 'en'))->translated[0]->pattern;
// ['Привет, ', Variable(0)]
```

Pass it to the translator as a provider (alone or inside a `ProviderChain`).

Without `fromLocale` Google detects the source language and it is returned with the translation. When Google refuses
midway (too many requests), what it translated is kept and the rest goes to the next provider.
`canTranslate($to, $from)` says whether Google supports the languages. The list of languages is asked once and
cached for a day in the PSR-16 cache (key `GoogleInformalTranslator:getSupportedLanguages`).

## The client

`Client` is the endpoint itself, for what the translator does not need: alternative translations, the
dictionary, romanization.

```php
use EugeneErg\GoogleInformalIcuI18nTranslator\Client\ValueObjects\GoogleTranslateType;

$response = $client->single(
    text: 'Hello',
    targetLanguage: 'ru',
    types: [GoogleTranslateType::Translation, GoogleTranslateType::Dictionary],
    sourceLanguage: 'en', // null: detect
);

$response->translates[0]->translatedText; // 'Привет'
$response->detectedSourceLanguage;        // 'en'
$response->dictionary;                    // null unless asked for

$client->getSupportedLanguages()->languages; // code => Language(name, source, target)
```

`GoogleTranslateType` chooses what Google returns: `Translation` (`t`), `AlternativeTranslations` (`at`),
`Romanization` (`rm`), `Dictionary` (`bd`), `QualityCheck` (`qc`), `Examples` (`ex`), `Synonyms` (`ss`),
`RelatedWords` (`rw`), `Morphology` (`md`); fields of the types not asked for are `null`.

The second argument of `Client` is the base URL (`https://translate.googleapis.com`), for a proxy or a test
server. The transport is `ClientInterface::sendRequest($method, $uri, $body, $headers)`: `PsrClient` implements it
over PSR-18, and a decorator of it adds logging, retries or authentication.

Errors are under `EugeneErg\GoogleInformalIcuI18nTranslator\Client\Exceptions`, all extending `Exception`
(a `RuntimeException`):

| Exception | When |
|---|---|
| `ClientException` | a 4xx response or another PSR-18 error |
| `NetworkException` (a `ClientException`) | a 5xx response or a PSR-18 network error |
| `TimeoutException` (a `ClientException`) | a PSR-18 request error: timeout or abort |
| `RefusedException` (a `ClientException`) | a redirect instead of an answer — to google.com/sorry, a captcha: too many requests from the address, or an address of a data centre (GitHub's runners); its message says what to do |
| `ResponseJsonException` | a 2xx response whose body is not JSON |

## Locales

ICU locales are mapped to Google language codes:

| Locale                                | Google  |
|---------------------------------------|---------|
| `en`, `EN`, `en_US`, `en-GB`          | `en`    |
| `pt_BR`                               | `pt`    |
| `zh`, `zh_CN`, `zh_Hans`              | `zh-CN` |
| `zh_TW`, `zh_HK`, `zh_MO`, `zh_Hant…` | `zh-TW` |

Languages detected by Google come back as ICU locales (`zh-CN` → `zh_CN`), and Google's legacy codes are
understood both ways (`iw` = `he`, `jw` = `jv`, `in` = `id`).

## Batches

`GoogleInformalTranslator` implements `BatchTranslatorInterface`: the translator sends all texts of a message
in one call. They are joined with numbered separators into requests of at most `maxBatchLength` characters.
Texts are sent in a POST form body (Google rejects URLs longer than about 16 KB, which is only ~3 000
Cyrillic characters). If Google damages or reorders a separator, that request falls back to one request per text, so a batch never
mixes up translations. The default, 30 000 characters, is the largest Google was seen to keep whole: at 60 000 it
lost a separator, and the fallback would ask hundreds of requests instead of one.

## Development

```bash
composer check    # pint --test, phpstan (level max, strict rules) and phpunit
composer fix      # apply the code style
composer coverage
```

## Upgrading to 4.x

For `eugene-erg/icu-i18n-translator` 5. Creating the provider stays as it is; called directly, it has one method for
texts, `translate(TranslationRequest $request): TranslationResult`, instead of `translate()`, `translateBatch()` and
`translateWithDetect()`.

## Supported versions

| Version | Since | Bug fixes | Security fixes |
|---|---|---|---|
| 4.x — LTS | 2026-12-22 | until 5.0 | until 2028-12-22 |
| 3.x | 2026-12-02 | — | until 2027-12-02 |
| 2.x | 2026-11-30 | — | until 2027-06-02 |

What the rows promise, and how to report a vulnerability: the [support policy](https://github.com/EugeneErg/.github/blob/main/SUPPORT.md) and the [security policy](https://github.com/EugeneErg/.github/blob/main/SECURITY.md).

What changed in each version: [releases](https://github.com/EugeneErg/google-informal-icu-i18n-translator/releases).

## License

MIT
