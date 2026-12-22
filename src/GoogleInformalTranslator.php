<?php

declare(strict_types=1);

namespace EugeneErg\GoogleInformalIcuI18nTranslator;

use DateInterval;
use EugeneErg\GoogleInformalIcuI18nTranslator\Client\Client;
use EugeneErg\GoogleInformalIcuI18nTranslator\Client\ValueObjects\GoogleTranslateResponse;
use EugeneErg\GoogleInformalIcuI18nTranslator\Client\ValueObjects\GoogleTranslateType;
use EugeneErg\GoogleInformalIcuI18nTranslator\Client\ValueObjects\SupportedLanguagesResponse;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\SourceText;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationRequest;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationResult;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\Variable;
use EugeneErg\IcuI18nTranslator\TranslatorInterface;
use EugeneErg\IcuI18nTranslator\ValueObjects\Translated;
use EugeneErg\ICUMessageFormatParser\Parser;
use Exception;
use Locale;
use MessageFormatter;
use Psr\SimpleCache\CacheInterface;
use Psr\SimpleCache\InvalidArgumentException;

use function count;
use function in_array;
use function sprintf;

use const PREG_SPLIT_DELIM_CAPTURE;

readonly class GoogleInformalTranslator implements TranslatorInterface
{
    /**
     * Old ISO 639 codes Google may still use => current ones.
     */
    private const LEGACY_CODES = ['iw' => 'he', 'jw' => 'jv', 'in' => 'id'];

    /**
     * Texts of one batch request are joined by numbered separators that Google keeps.
     */
    private const SEPARATOR = "\n{{_s%d_}}\n";

    /**
     * @param int<1, max> $maxBatchLength longest text (in characters) sent in one batch request; it goes in the
     *                                    body of a POST, and Google keeps every separator of 30 000 characters
     *                                    (a 60 000 one lost a separator, and its texts are asked again one by one)
     */
    public function __construct(
        private Client $client,
        private Parser $parser,
        private CacheInterface $cache,
        private int $maxBatchLength = 30000,
    ) {
    }

    /**
     * Google language code of a locale: the language ("en_US" → "en", "ru-RU" → "ru"),
     * Chinese by script or region ("zh_Hant", "zh_TW" → "zh-TW"; "zh", "zh_CN" → "zh-CN").
     */
    public static function localeToLanguage(string $locale): string
    {
        $language = strtolower(Locale::getPrimaryLanguage($locale) ?? $locale);

        if ($language !== 'zh') {
            return $language;
        }

        $traditional = Locale::getScript($locale) === 'Hant'
            || in_array(Locale::getRegion($locale), ['TW', 'HK', 'MO'], true);

        return $traditional ? 'zh-TW' : 'zh-CN';
    }

    /**
     * ICU locale of a Google language code ("zh-CN" → "zh_CN", legacy "iw" → "he").
     */
    private static function toLocale(string $language): string
    {
        $language = self::LEGACY_CODES[strtolower($language)] ?? $language;

        return Locale::canonicalize($language) ?? $language;
    }

    /**
     * All segments: Google splits a text into sentences and returns each one separately.
     */
    private static function translatedText(GoogleTranslateResponse $response): string
    {
        $text = '';

        foreach ($response->translates ?? [] as $segment) {
            $text .= $segment->translatedText ?? '';
        }

        return $text;
    }

    /**
     * @return list<string>|null null when the separators are not all back in order
     */
    private static function split(string $text, int $count): array|null
    {
        $parts = preg_split('/\\s*\\{\\{_s(\\d+)_\\}\\}\\s*/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);

        if ($parts === false || count($parts) !== $count * 2 - 1) {
            return null;
        }

        $result = [];

        foreach ($parts as $position => $part) {
            if ($position % 2 === 0) {
                $result[] = $part;
            } elseif ($part !== (string) intdiv($position - 1, 2)) {
                return null;
            }
        }

        return $result;
    }

    /**
     * Joins the texts into as few requests as the length limit allows. A request whose separators do not come back
     * intact is repeated text by text. When Google refuses midway, what it translated is kept: the rest are
     * failures and are not asked any more.
     *
     * @throws Exception Google translated nothing
     */
    public function translate(TranslationRequest $request): TranslationResult
    {
        $target = self::localeToLanguage($request->toLocale);
        $source = $request->fromLocale === null ? null : self::localeToLanguage($request->fromLocale);
        $texts = array_map(fn (SourceText $text): string => $this->patternToText($text->pattern), $request->texts);
        $translated = [];

        // a language is detected for a request as a whole, so for one text at a time
        foreach ($source === null ? array_chunk($texts, 1, true) : $this->chunks($texts) as $chunk) {
            try {
                foreach ($this->translateChunk($chunk, $source, $target) as $index => $text) {
                    $translated[$index] = $text;
                }
            } catch (Exception $exception) {
                if ($translated === []) {
                    throw $exception;
                }

                return new TranslationResult($translated, array_map(static fn (): Exception => $exception, array_diff_key($texts, $translated)));
            }
        }

        return new TranslationResult($translated);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function canTranslate(string $toLocale, string|null $fromLocale = null): bool
    {
        $fromLanguage = $fromLocale === null ? null : strtolower(self::localeToLanguage($fromLocale));
        $toLanguage = strtolower(self::localeToLanguage($toLocale));
        $fromCheck = $fromLanguage === null;
        $toCheck = false;

        foreach ($this->getSupportedLanguages()->languages as $language => $options) {
            $language = strtolower(self::LEGACY_CODES[strtolower($language)] ?? $language);
            $fromCheck = $fromCheck || ($language === $fromLanguage && $options->source);
            $toCheck = $toCheck || ($language === $toLanguage && $options->target);

            if ($fromCheck && $toCheck) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, string> $texts
     *
     * @return list<array<int, string>>
     */
    private function chunks(array $texts): array
    {
        $chunks = [];
        $chunk = [];
        $length = 0;

        foreach ($texts as $index => $text) {
            $size = mb_strlen($text) + 12;

            if ($chunk !== [] && $length + $size > $this->maxBatchLength) {
                $chunks[] = $chunk;
                $chunk = [];
                $length = 0;
            }

            $chunk[$index] = $text;
            $length += $size;
        }

        if ($chunk !== []) {
            $chunks[] = $chunk;
        }

        return $chunks;
    }

    /**
     * @param array<int, string> $texts
     *
     * @return iterable<int, Translated> as they come: those before a failure are translated
     */
    private function translateChunk(array $texts, string|null $source, string $target): iterable
    {
        if (count($texts) > 1) {
            $joined = '';

            foreach (array_values($texts) as $position => $text) {
                $joined .= ($position === 0 ? '' : sprintf(self::SEPARATOR, $position - 1)) . trim($text);
            }

            $parts = self::split(self::translatedText($this->ask($joined, $source, $target)), count($texts));

            if ($parts !== null) {
                foreach (array_keys($texts) as $position => $index) {
                    // the joined request loses the spaces around each text; give them back
                    preg_match('/\\A(\\s*).*?(\\s*)\\z/su', $texts[$index], $space);

                    yield $index => new Translated($this->parseString(($space[1] ?? '') . trim($parts[$position]) . ($space[2] ?? '')));
                }

                return;
            }
        }

        foreach ($texts as $index => $text) {
            $response = $this->ask($text, $source, $target);
            $detected = $response->detectedSourceLanguage ?? '';

            yield $index => new Translated(
                $this->parseString(self::translatedText($response)),
                // Google answers "zh-CN", the translator works with ICU spellings ("zh_CN")
                $detected === '' ? null : self::toLocale($detected),
            );
        }
    }

    private function ask(string $text, string|null $source, string $target): GoogleTranslateResponse
    {
        return $this->client->single(
            text: $text,
            targetLanguage: $target,
            types: [GoogleTranslateType::Translation],
            sourceLanguage: $source,
        );
    }

    /**
     * @return list<string|Variable>
     */
    private function parseString(string $text): array
    {
        /** @var list<string|Variable> $result */
        $result = [];
        $parts = preg_split('{(\\{\\{_\\d+_\\}\\})}', $text, -1, PREG_SPLIT_DELIM_CAPTURE);

        if ($parts === false) {
            return $result; // @codeCoverageIgnore
        }

        foreach ($parts as $part) {
            if ($part !== '') {
                $unquoted = preg_match('{^\\{\\{_(\\d+)_\\}\\}$}', $part, $matches) === 1
                    ? new Variable((int) $matches[1])
                    : MessageFormatter::formatMessage('EN', $part, []);
                $result[] = $unquoted === false ? $part : $unquoted;
            }
        }

        return $result;
    }

    /**
     * @param list<string|Variable> $pattern
     */
    private function patternToText(array $pattern): string
    {
        $result = '';

        foreach ($pattern as $value) {
            $result .= $value instanceof Variable ? "{{_{$value->value}_}}" : $this->parser->quote($value);
        }

        return $result;
    }

    /**
     * @throws InvalidArgumentException
     */
    private function getSupportedLanguages(): SupportedLanguagesResponse
    {
        if ($this->cache->has('GoogleInformalTranslator:getSupportedLanguages')) {
            $cached = $this->cache->get('GoogleInformalTranslator:getSupportedLanguages');

            if ($cached instanceof SupportedLanguagesResponse) {
                return $cached;
            }
        }

        $result = $this->client->getSupportedLanguages();
        $this->cache->set('GoogleInformalTranslator:getSupportedLanguages', $result, new DateInterval('P1D'));

        return $result;
    }
}
