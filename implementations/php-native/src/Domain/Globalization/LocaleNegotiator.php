<?php
declare(strict_types=1);

namespace Talyvane\Domain\Globalization;

/**
 * Bounded Accept-Language parsing with RFC 4647 lookup candidates and basic
 * prefix matching against the finite set of locales actually published.
 */
final class LocaleNegotiator
{
    /**
     * @param list<string> $availableLocales
     */
    public static function negotiate(string $acceptLanguage,array $availableLocales,string $defaultLocale): string
    {
        $default=LocaleTag::canonicalize($defaultLocale);
        $available=[];
        foreach ($availableLocales as $locale) {
            if (!is_string($locale)) continue;
            try {
                $canonical=LocaleTag::canonicalize($locale);
                $available[strtolower($canonical)]=$canonical;
            } catch (\InvalidArgumentException) {
                continue;
            }
        }
        asort($available,SORT_STRING);

        if ($acceptLanguage==='' || strlen($acceptLanguage)>1024 || $available===[]) {
            return $default;
        }

        $preferences=[];
        foreach (array_slice(explode(',',$acceptLanguage),0,20) as $index=>$entry) {
            $segments=explode(';',trim($entry));
            $range=trim((string)($segments[0]??''));
            if ($range==='') continue;
            if (count($segments)>2) continue;
            $quality=1.0;
            if (isset($segments[1])) {
                if (preg_match('/^q\s*=\s*(0(?:\.\d{0,3})?|1(?:\.0{0,3})?)$/iD',trim($segments[1]),$match)!==1) {
                    continue;
                }
                $quality=(float)$match[1];
            }
            if ($quality<=0.0) continue;
            if ($range!=='*' && preg_match('/^[A-Za-z]{1,8}(?:-[A-Za-z0-9]{1,8})*$/D',$range)!==1) {
                continue;
            }
            $preferences[]=['range'=>$range,'quality'=>$quality,'index'=>$index];
        }

        usort($preferences,static fn(array $a,array $b): int =>
            ($b['quality']<=>$a['quality']) ?: ($a['index']<=>$b['index'])
        );

        foreach ($preferences as $preference) {
            $range=(string)$preference['range'];
            if ($range==='*') {
                return $available[strtolower($default)]??$default;
            }

            try {
                $canonical=LocaleTag::canonicalize($range);
                $candidates=LocaleTag::fallbackChain($canonical,$default);
            } catch (\InvalidArgumentException) {
                $candidates=[strtolower($range),strtolower($default)];
            }

            foreach ($candidates as $candidate) {
                $key=strtolower($candidate);
                if (isset($available[$key])) {
                    return $available[$key];
                }

                $prefix=$key.'-';
                foreach ($available as $availableKey=>$availableTag) {
                    if (str_starts_with($availableKey,$prefix)) {
                        return $availableTag;
                    }
                }
            }
        }

        return $default;
    }
}
