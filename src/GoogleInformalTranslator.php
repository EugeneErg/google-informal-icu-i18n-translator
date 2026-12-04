<?php

declare(strict_types=1);

namespace EugeneErg\GoogleInformalIcuI18nTranslator;

use DateInterval;
use EugeneErg\GoogleInformalIcuI18nTranslator\Client\Client;
use EugeneErg\GoogleInformalIcuI18nTranslator\Client\ValueObjects\GoogleTranslateResponse;
use EugeneErg\GoogleInformalIcuI18nTranslator\Client\ValueObjects\GoogleTranslateType;
use EugeneErg\GoogleInformalIcuI18nTranslator\Client\ValueObjects\SupportedLanguagesResponse;
use EugeneErg\IcuI18nTranslator\BatchTranslatorInterface;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\Variable;
use EugeneErg\IcuI18nTranslator\ValueObjects\Translated;
use EugeneErg\ICUMessageFormatParser\Parser;
use Locale;
use MessageFormatter;
use Psr\SimpleCache\CacheInterface;
use Psr\SimpleCache\InvalidArgumentException;

use function count;
use function in_array;
use function sprintf;

use const PREG_SPLIT_DELIM_CAPTURE;

readonly class GoogleInformalTranslator implements BatchTranslatorInterface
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
     * @param array<string|Variable> $pattern
     *
     * @return array<string|Variable>
     */
    public function translate(
        array $pattern,
        string $fromLocale,
        string $toLocale,
        string|null $context = null,
    ): array {
        $result = $this->client->single(
            text: $this->patternToText($pattern),
            targetLanguage: self::localeToLanguage($toLocale),
            types: [GoogleTranslateType::Translation],
            sourceLanguage: self::localeToLanguage($fromLocale),
        );

        return $this->parseString(self::translatedText($result));
    }

    /**
     * Joins the texts into as few requests as the length limit allows. A request whose
     * separators do not come back intact is repeated text by text.
     */
    public function translateBatch(
        array $patterns,
        string $fromLocale,
        string $toLocale,
        string|null $context = null,
    ): array {
        $result = [];

        foreach ($this->chunks($patterns) as $chunk) {
            array_push($result, ...$this->translateChunk($chunk, $fromLocale, $toLocale, $context));
        }

        return $result;
    }

    public function translateWithDetect(
        array $pattern,
        string $toLocale,
        string|null $context = null,
    ): Translated {
        $result = $this->client->single(
            text: $this->patternToText($pattern),
            targetLanguage: self::localeToLanguage($toLocale),
            types: [GoogleTranslateType::Translation],
        );
        $detected = $result->detectedSourceLanguage ?? '';

        return new Translated(
            // Google answers "zh-CN", the translator works with ICU spellings ("zh_CN")
            locale: $detected === '' ? '' : self::toLocale($detected),
            pattern: $this->parseString(self::translatedText($result)),
        );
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
     * @param list<array<string|Variable>> $patterns
     *
     * @return list<list<array<string|Variable>>>
     */
    private function chunks(array $patterns): array
    {
        $chunks = [];
        $chunk = [];
        $length = 0;

        foreach ($patterns as $pattern) {
            $size = mb_strlen($this->patternToText($pattern)) + 12;

            if ($chunk !== [] && $length + $size > $this->maxBatchLength) {
                $chunks[] = $chunk;
                $chunk = [];
                $length = 0;
            }

            $chunk[] = $pattern;
            $length += $size;
        }

        if ($chunk !== []) {
            $chunks[] = $chunk;
        }

        return $chunks;
    }

    /**
     * @param list<array<string|Variable>> $chunk
     *
     * @return list<array<string|Variable>>
     */
    private function translateChunk(array $chunk, string $fromLocale, string $toLocale, string|null $context): array
    {
        if (count($chunk) === 1) {
            return [$this->translate($chunk[0], $fromLocale, $toLocale, $context)];
        }

        $texts = array_map($this->patternToText(...), $chunk);
        $joined = '';

        foreach ($texts as $index => $text) {
            $joined .= ($index === 0 ? '' : sprintf(self::SEPARATOR, $index - 1)) . trim($text);
        }

        $response = $this->client->single(
            text: $joined,
            targetLanguage: self::localeToLanguage($toLocale),
            types: [GoogleTranslateType::Translation],
            sourceLanguage: self::localeToLanguage($fromLocale),
        );
        $parts = self::split(self::translatedText($response), count($chunk));

        if ($parts === null) {
            // the separators were changed: fall back to one request per text
            return array_map(fn (array $pattern): array => $this->translate($pattern, $fromLocale, $toLocale, $context), $chunk);
        }

        $result = [];

        foreach ($parts as $index => $part) {
            // the joined request loses the spaces around each text; give them back
            preg_match('/\\A(\\s*).*?(\\s*)\\z/su', $texts[$index], $space);
            $result[] = $this->parseString(($space[1] ?? '') . trim($part) . ($space[2] ?? ''));
        }

        return $result;
    }

    /**
     * @return array<string|Variable>
     */
    private function parseString(string $text): array
    {
        /** @var array<string|Variable> $result */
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
     * @param array<string|Variable> $pattern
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
