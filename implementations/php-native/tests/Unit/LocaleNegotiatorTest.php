<?php
declare(strict_types=1);

use Talyvane\Domain\Globalization\LocaleNegotiator;

final class LocaleNegotiatorTest
{
    public static function run(callable $assert): void
    {
        $available=['en','fr-FR','de-DE','zh-Hant-TW'];
        $assert(LocaleNegotiator::negotiate('fr-CA, en-GB;q=0.8, en;q=0.7',$available,'en')==='fr-FR',
            'Accept-Language falls back to the best available language family');
        $assert(LocaleNegotiator::negotiate('de;q=0.4, fr;q=0.9',$available,'en')==='fr-FR',
            'quality weights outrank header order');
        $assert(LocaleNegotiator::negotiate('fr;q=0, en;q=0.5',$available,'en')==='en',
            'zero-quality language ranges are not selected');
        $assert(LocaleNegotiator::negotiate('zh-Hant-HK',$available,'en')==='zh-Hant-TW',
            'script-specific ranges match an available locale with the same language and script');
        $assert(LocaleNegotiator::negotiate('*',$available,'de-DE')==='de-DE',
            'wildcard preference resolves to the configured deployment default');
        $assert(LocaleNegotiator::negotiate('fr;q=invalid, en-US;q=0.8',$available,'en')==='en',
            'invalid quality parameters are ignored');
        $assert(LocaleNegotiator::negotiate('fr;q=0.8, bad_range!;q=1',$available,'en')==='fr-FR',
            'malformed language ranges are ignored without breaking valid preferences');
        $assert(LocaleNegotiator::negotiate(str_repeat('en,',400),$available,'en')==='en',
            'oversized Accept-Language headers fail safely to the deployment default');
        $assert(LocaleNegotiator::negotiate('de-DE',$available,'en')==='de-DE',
            'exact available language tags are preferred');
        $assert(LocaleNegotiator::negotiate('es-MX',$available,'en')==='en',
            'no matching available language falls back to deployment default');
    }
}
