<?php
declare(strict_types=1);

use Talyvane\Domain\Globalization\LocaleTag;

final class LocaleTagTest
{
    public static function run(callable $assert): void
    {
        $assert(LocaleTag::canonicalize('en-us') === 'en-US', 'language and region subtags use canonical BCP 47 casing');
        $assert(LocaleTag::canonicalize('zh-hant-tw') === 'zh-Hant-TW', 'script and region subtags use canonical casing');
        $assert(LocaleTag::canonicalize('sr-latn-rs') === 'sr-Latn-RS', 'script-bearing locale tags are accepted');
        $assert(LocaleTag::canonicalize('de-CH-1901') === 'de-CH-1901', 'valid variant subtags are accepted');
        $assert(LocaleTag::canonicalize('en-us-u-ca-gregory') === 'en-US-u-ca-gregory', 'Unicode locale extensions are preserved and normalized');
        $assert(LocaleTag::canonicalize('en-x-Private-Value') === 'en-x-private-value', 'private-use subtags are normalized');
        $assert(LocaleTag::canonicalize('x-internal') === 'x-internal', 'private-use-only BCP 47 tags are accepted');

        $assert(LocaleTag::fallbackChain('zh-hant-tw', 'en-us') === ['zh-Hant-TW','zh-Hant','zh','en-US','en'],
            'fallback truncates region then script and finally uses the configured default locale');
        $assert(LocaleTag::fallbackChain('en-US-u-ca-gregory', 'en') === ['en-US-u-ca-gregory','en-US-u-ca','en-US','en'],
            'fallback removes extensions and singleton boundaries without malformed intermediate tags');
        $assert(LocaleTag::fallbackChain('fr-CA', 'fr') === ['fr-CA','fr'],
            'requested and default fallback candidates are de-duplicated');

        foreach ([
            '',
            'en_US',
            'en--US',
            'e-US',
            'en-u',
            'en-x',
            'en-a-foo-a-bar',
            'de-CH-1901-1901',
            'en-US-123456789',
            'en-US-'.str_repeat('a',30),
            'en US',
            'en-US-!',
        ] as $invalid) {
            $assert(!LocaleTag::isValid($invalid), 'malformed locale tag is rejected: '.$invalid);
        }
    }
}
