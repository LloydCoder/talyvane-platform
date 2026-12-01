<?php
declare(strict_types=1);

namespace Talyvane\Application\Globalization;

use PDO;
use Talyvane\Domain\Globalization\LocaleNegotiator;
use Talyvane\Domain\Globalization\LocaleTag;

/** Resolves public display-language preferences without using locale as market or identity evidence. */
final class PublicLocaleService
{
    public function __construct(private PDO $pdo) {}

    public function defaultLocale(): string
    {
        $value=$this->pdo->query('SELECT default_locale FROM deployment_globalization_settings WHERE id=1')->fetchColumn();
        if (!is_string($value) || $value==='') return 'en';
        try {
            return LocaleTag::canonicalize($value);
        } catch (\InvalidArgumentException) {
            return 'en';
        }
    }

    /** @return list<string> */
    public function availableLocales(): array
    {
        $locales=[];
        $queries=[
            'SELECT DISTINCT locale FROM site_pages WHERE status="published" AND published_version IS NOT NULL LIMIT 1000',
            'SELECT DISTINCT v.locale FROM site_faqs f JOIN site_faq_versions v ON v.faq_id=f.id AND v.version=f.published_version WHERE f.status="published" AND f.published_version IS NOT NULL LIMIT 1000',
            'SELECT DISTINCT v.locale FROM destination_guides g JOIN destination_guide_versions v ON v.guide_id=g.id AND v.version=g.published_version WHERE g.status="published" AND g.published_version IS NOT NULL LIMIT 1000',
            'SELECT DISTINCT v.locale FROM testimonials t JOIN testimonial_versions v ON v.testimonial_id=t.id AND v.version=t.published_version WHERE t.status="published" AND t.published_version IS NOT NULL AND TRIM(v.consent_reference)<>"" LIMIT 1000',
            'SELECT DISTINCT locale FROM homepage_sections WHERE status="published" LIMIT 1000',
            'SELECT DISTINCT locale FROM navigation_items WHERE enabled=1 LIMIT 1000',
        ];
        foreach ($queries as $sql) {
            foreach ($this->pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN) as $value) {
                if (!is_string($value)) continue;
                try {
                    $locale=LocaleTag::canonicalize($value);
                    $locales[strtolower($locale)]=$locale;
                } catch (\InvalidArgumentException) {
                    continue;
                }
            }
        }
        $default=$this->defaultLocale();
        unset($locales[strtolower($default)]);
        asort($locales,SORT_STRING);
        $bounded=[strtolower($default)=>$default];
        foreach ($locales as $key=>$locale) {
            if (count($bounded)>=100) break;
            $bounded[$key]=$locale;
        }
        return array_values($bounded);
    }

    public function resolve(?string $explicitLocale,?string $acceptLanguage): string
    {
        if ($explicitLocale!==null) {
            return LocaleTag::canonicalize($explicitLocale);
        }
        return LocaleNegotiator::negotiate($acceptLanguage??'', $this->availableLocales(), $this->defaultLocale());
    }

    /** @return list<string> */
    public function fallbackLocales(string $requestedLocale): array
    {
        return LocaleTag::fallbackChain($requestedLocale,$this->defaultLocale());
    }

    public function localizedPath(string $path,string $locale): string
    {
        $locale=LocaleTag::canonicalize($locale);
        if (strcasecmp($locale,$this->defaultLocale())===0) return $path;
        $prefix='/l/'.strtolower($locale);
        return $path==='/'?$prefix:$prefix.$path;
    }
}
