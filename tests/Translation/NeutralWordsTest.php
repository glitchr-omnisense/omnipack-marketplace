<?php

namespace Tests\Base\Marketplace\Translation;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/** The package's own words fit any shop: a trade's (a wine merchant's "cotation", "départ chai", cases and lots) are its site's to write. */
final class NeutralWordsTest extends TestCase
{
    private const TRADE = [
        'fr' => '/cotation|chai\b|\bvins?\b|bordeaux|caisse|carton|\blots?\b/iu',
        'en' => '/\bwines?\b|bordeaux|\bcases?\b|\blots?\b/iu',
        'ja' => '/ワイン|ボルドー|ケース|ロット|本数/u',
    ];

    /** @return iterable<string, array{string}> */
    public static function languages(): iterable
    {
        foreach (array_keys(self::TRADE) as $language) {
            yield $language => [$language];
        }
    }

    /** @dataProvider languages */
    public function testNoTradesWordIsTheDefault(string $language): void
    {
        $words = [];
        foreach (['marketplace', 'entities'] as $domain) {
            $catalogue = Yaml::parseFile(\dirname(__DIR__, 2).'/translations/'.$domain.'+intl-icu.'.$language.'.yaml');
            array_walk_recursive($catalogue, static function (mixed $text, string|int $key) use (&$words, $language): void {
                if (\is_string($text) && preg_match(self::TRADE[$language], $text)) {
                    $words[] = $key.': '.$text;
                }
            });
        }

        self::assertSame([], $words);
    }
}
