<?php

declare(strict_types=1);

namespace Tests;

use Closure;
use EugeneErg\GoogleInformalIcuI18nTranslator\Client\Client;
use EugeneErg\GoogleInformalIcuI18nTranslator\Client\Exceptions\RefusedException;
use EugeneErg\GoogleInformalIcuI18nTranslator\Client\ValueObjects\GoogleTranslateResponse;
use EugeneErg\GoogleInformalIcuI18nTranslator\Client\ValueObjects\Language;
use EugeneErg\GoogleInformalIcuI18nTranslator\Client\ValueObjects\SupportedLanguagesResponse;
use EugeneErg\GoogleInformalIcuI18nTranslator\Client\ValueObjects\Translate;
use EugeneErg\GoogleInformalIcuI18nTranslator\GoogleInformalTranslator;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\SourceText;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationRequest;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationResult;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\Variable;
use EugeneErg\IcuI18nTranslator\ValueObjects\Translated;
use EugeneErg\ICUMessageFormatParser\Parser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;

/**
 * Sentences, locales and batches against a fake Google that "translates" by upper-casing.
 *
 * @internal
 */
final class GoogleBatchAndLocalesTest extends TestCase
{
    /**
     * @var list<array{text: string, targetLanguage: string, sourceLanguage: string|null}>
     */
    private array $requests = [];

    /**
     * Google keeps {{…}} tokens as they are and translates the rest.
     */
    private static function upper(string $text): string
    {
        return (string) preg_replace_callback('/(?:\\{\\{[^}]*\\}\\})|[^{]+|\\{/u', static fn (array $m): string => str_starts_with($m[0], '{{') ? $m[0] : mb_strtoupper($m[0]), $text);
    }

    /**
     * @param list<list<string|Variable>> $patterns
     */
    private static function request(array $patterns, string|null $fromLocale, string $toLocale): TranslationRequest
    {
        return new TranslationRequest(array_map(static fn (array $pattern): SourceText => new SourceText($pattern), $patterns), $toLocale, $fromLocale);
    }

    /**
     * @return array<int, list<string|Variable>>
     */
    private static function patterns(TranslationResult $result): array
    {
        return array_map(static fn (Translated $translated): array => $translated->pattern, $result->translated);
    }

    #[DataProvider('provideLocaleToLanguageCases')]
    #[Test]
    public function localeToLanguage(string $locale, string $language): void
    {
        $this->assertSame($language, GoogleInformalTranslator::localeToLanguage($locale));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideLocaleToLanguageCases(): iterable
    {
        yield 'language' => ['en', 'en'];

        yield 'upper case' => ['EN', 'en'];

        yield 'with region' => ['en_US', 'en'];

        yield 'bcp 47' => ['pt-BR', 'pt'];

        yield 'chinese' => ['zh', 'zh-CN'];

        yield 'simplified' => ['zh_CN', 'zh-CN'];

        yield 'traditional script' => ['zh_Hant', 'zh-TW'];

        yield 'traditional region' => ['zh_HK', 'zh-TW'];

        yield 'full' => ['zh_Hant_TW', 'zh-TW'];
    }

    #[Test]
    public function everySentenceIsKept(): void
    {
        $translator = $this->translator(static fn (string $text): array => ['Привет. ', 'Как дела?', null]);

        $this->assertSame([['Привет. Как дела?']], self::patterns($translator->translate(self::request([['Hello. How are you?']], 'en', 'ru'))));
    }

    #[Test]
    public function detectedLanguageIsAnIcuLocale(): void
    {
        $this->assertSame('zh_CN', $this->translator(null, 'zh-CN')->translate(self::request([['你好']], null, 'en'))->translated[0]->locale);
        $this->assertSame('he', $this->translator(null, 'iw')->translate(self::request([['שלום']], null, 'en'))->translated[0]->locale);
        $this->assertNull($this->translator(null, null)->translate(self::request([['?']], null, 'en'))->translated[0]->locale);
    }

    #[Test]
    public function legacyCodesOfTheLanguageListAreUnderstood(): void
    {
        $this->assertTrue($this->translator(null, null, ['iw' => true, 'en' => true])->canTranslate('he', 'en'));
        $this->assertTrue($this->translator(null, null, ['zh-CN' => true])->canTranslate('zh_Hans_CN'));
        $this->assertFalse($this->translator(null, null, ['zh-CN' => true])->canTranslate('zh_TW'));
    }

    #[Test]
    public function batchIsOneRequest(): void
    {
        $translator = $this->translator();

        $result = self::patterns($translator->translate(self::request([['Hello'], [new Variable(0), ' items'], ['Bye ', new Variable(0)]], 'en', 'ru')));

        $this->assertEquals([['HELLO'], [new Variable(0), ' ITEMS'], ['BYE ', new Variable(0)]], $result);
        $this->assertCount(1, $this->requests);
        $this->assertSame("Hello\n{{_s0_}}\n{{_0_}} items\n{{_s1_}}\nBye {{_0_}}", $this->requests[0]['text']);
        $this->assertSame('ru', $this->requests[0]['targetLanguage']);
        $this->assertSame('en', $this->requests[0]['sourceLanguage']);
    }

    #[Test]
    public function brokenSeparatorsFallBackToSingleRequests(): void
    {
        $translator = $this->translator(static fn (string $text): array => [str_replace('{{_s0_}}', '{{_s 0_}}', self::upper($text))]);

        $result = self::patterns($translator->translate(self::request([['Hello'], ['Bye']], 'en', 'ru')));

        $this->assertSame([['HELLO'], ['BYE']], $result);
        $this->assertCount(3, $this->requests, 'the batch and then each text');
    }

    #[Test]
    public function reorderedSeparatorsFallBackToSingleRequests(): void
    {
        $translator = $this->translator(static fn (string $text): array => [str_contains($text, '{{_s')
            ? "C\n{{_s1_}}\nB\n{{_s0_}}\nA"
            : self::upper($text)]);

        $this->assertSame([['A'], ['B'], ['C']], self::patterns($translator->translate(self::request([['a'], ['b'], ['c']], 'en', 'ru'))));
    }

    #[Test]
    public function longBatchesAreSplit(): void
    {
        $translator = $this->translator(maxBatchLength: 50); // the first two texts fit, the third does not

        $result = self::patterns($translator->translate(self::request([['first text'], ['second text'], ['third text']], 'en', 'ru')));

        $this->assertSame([['FIRST TEXT'], ['SECOND TEXT'], ['THIRD TEXT']], $result);
        $this->assertCount(2, $this->requests);
    }

    #[Test]
    public function singleTextBatchIsAPlainRequest(): void
    {
        $this->assertSame([['HELLO']], self::patterns($this->translator()->translate(self::request([['Hello']], 'en', 'ru'))));
        $this->assertSame('Hello', $this->requests[0]['text']);
    }

    #[Test]
    public function whatIsTranslatedBeforeGoogleRefusesIsKept(): void
    {
        $translator = $this->translator(static fn (string $text): array => match (true) {
            str_contains($text, '{{_s') => ['broken'],
            $text === 'a' => ['A'],
            default => throw new RefusedException('too many requests'),
        });

        $result = $translator->translate(self::request([['a'], ['b'], ['c']], 'en', 'ru'));

        $this->assertSame([['A']], self::patterns($result));
        $this->assertSame([1, 2], array_keys($result->failures));
        $this->assertCount(3, $this->requests, 'the joined texts, "a" and "b": "c" is not asked');

        $this->expectException(RefusedException::class);
        $translator->translate(self::request([['b'], ['c']], 'en', 'ru'));
    }

    #[Test]
    public function languagesAreDetectedTextByText(): void
    {
        $result = $this->translator()->translate(self::request([['a'], ['b']], null, 'ru'));

        $this->assertSame([['A'], ['B']], self::patterns($result));
        $this->assertSame([null, null], array_column($this->requests, 'sourceLanguage'));
        $this->assertCount(2, $this->requests);
    }

    /**
     * @param (Closure(string): list<string|null>)|null $google translated segments of a text
     * @param array<string, bool> $languages
     * @param int<1, max> $maxBatchLength
     */
    private function translator(
        Closure|null $google = null,
        string|null $detected = 'en',
        array $languages = [],
        int $maxBatchLength = 30000,
    ): GoogleInformalTranslator {
        $google ??= static fn (string $text): array => [self::upper($text)];
        $client = self::createStub(Client::class);
        $client->method('single')->willReturnCallback(
            function (string $text, string $targetLanguage, array $types = [], string|null $sourceLanguage = null) use ($google, $detected): GoogleTranslateResponse {
                $this->requests[] = ['text' => $text, 'targetLanguage' => $targetLanguage, 'sourceLanguage' => $sourceLanguage];

                return new GoogleTranslateResponse(
                    additional: [],
                    translates: array_map(
                        static fn (string|null $segment): Translate => new Translate($segment, null, null, null, []),
                        $google($text),
                    ),
                    detectedSourceLanguage: $detected,
                );
            },
        );
        $client->method('getSupportedLanguages')->willReturn(new SupportedLanguagesResponse(
            languages: array_map(static fn (bool $target): Language => new Language('name', source: true, target: $target), $languages),
            al: [],
        ));
        $cache = self::createStub(CacheInterface::class);
        $cache->method('has')->willReturn(false);

        return new GoogleInformalTranslator($client, new Parser(), $cache, $maxBatchLength);
    }
}
