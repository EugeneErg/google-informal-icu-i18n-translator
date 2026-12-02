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

Up to 2.x the package was named `eugene-erg/google-informal-icu-i18n-translate`, unlike its repository; from 3.0 it
is `eugene-erg/google-informal-icu-i18n-translator`. The code is the same: replace the name in `composer.json`.

## Usage

```php
use EugeneErg\GoogleInformalIcuI18nTranslator\Client\Client;
use EugeneErg\GoogleInformalIcuI18nTranslator\Client\PsrClient;
use EugeneErg\GoogleInformalIcuI18nTranslator\GoogleInformalTranslator;
use EugeneErg\ICUMessageFormatParser\Parser;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\Variable;

$google = new GoogleInformalTranslator(
    client: new Client(new PsrClient($httpClient, $requestFactory, $streamFactory), 'https://translate.googleapis.com'),
    parser: new Parser(),
    cache: $psr16Cache,          // caches the list of supported languages
    maxBatchLength: 4000,        // optional, characters per batch request
);

$google->translate(['Hello, ', new Variable(0)], 'en', 'ru'); // ['Привет, ', Variable(0)]
```

Pass it to the translator as a provider (alone or inside a `ProviderChain`).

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
mixes up translations.

## Development

```bash
composer check    # pint --test, phpstan (level max, strict rules) and phpunit
composer fix      # apply the code style
composer coverage
```

## License

MIT
