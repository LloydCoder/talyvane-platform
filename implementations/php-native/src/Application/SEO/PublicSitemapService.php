<?php
declare(strict_types=1);

namespace Talyvane\Application\SEO;

use PDO;
use Talyvane\Application\Discovery\DiscoveryService;
use Talyvane\Application\Globalization\PublicLocaleService;

/** Builds a sitemap from the exact public discovery and CMS publication boundaries. */
final class PublicSitemapService
{
    public function __construct(
        private PDO $pdo,
        private DiscoveryService $discovery,
        private string $canonicalOrigin,
        private PublicLocaleService $locales
    ) {}

    public function canonicalUrl(string $path): string
    {
        return SitemapDocument::url($this->canonicalOrigin,$path);
    }

    public function xml(): string
    {
        $defaultLocale=$this->locales->defaultLocale();
        $availableLocales=$this->locales->availableLocales();
        $paths=['/','/destinations','/companions','/faqs','/contact'];
        $pageQuery=$this->pdo->query(
            'SELECT slug,locale FROM site_pages
             WHERE status="published" AND published_version IS NOT NULL
             ORDER BY locale,slug LIMIT 50000'
        );
        foreach ($pageQuery->fetchAll() as $page) {
            $slug=$page['slug']??null;
            $locale=$page['locale']??null;
            if (!is_string($slug)||!is_string($locale)||
                preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D',$slug)!==1) continue;
            try {$locale=\Talyvane\Domain\Globalization\LocaleTag::canonicalize($locale);} catch (\InvalidArgumentException) {continue;}
            $path='/pages/'.$slug;
            if (strcasecmp($locale,$defaultLocale)!==0) $path='/l/'.strtolower($locale).$path;
            $paths[]=$path;
        }

        foreach ($availableLocales as $locale) {
            if (strcasecmp($locale,$defaultLocale)===0) continue;
            $prefix='/l/'.strtolower($locale);
            $homeQuery=$this->pdo->prepare(
                'SELECT 1 FROM homepage_sections WHERE status="published" AND locale=:locale_home
                 UNION SELECT 1 FROM testimonial_versions v
                   JOIN testimonials t ON t.id=v.testimonial_id AND t.published_version=v.version
                   WHERE t.status="published" AND TRIM(v.consent_reference)<>"" AND v.locale=:locale_testimonial
                 UNION SELECT 1 FROM navigation_items WHERE enabled=1 AND locale=:locale_nav LIMIT 1'
            );
            $homeQuery->execute(['locale_home'=>$locale,'locale_testimonial'=>$locale,'locale_nav'=>$locale]);
            if ($homeQuery->fetchColumn()!==false) $paths[]=$prefix;
            $faqQuery=$this->pdo->prepare(
                'SELECT 1 FROM site_faqs f
                 JOIN site_faq_versions v ON v.faq_id=f.id AND v.version=f.published_version
                 WHERE f.status="published" AND f.published_version IS NOT NULL AND v.locale=:locale LIMIT 1'
            );
            $faqQuery->execute(['locale'=>$locale]);
            if ($faqQuery->fetchColumn()!==false) $paths[]=$prefix.'/faqs';
        }

        foreach ($this->discovery->destinations() as $destination) {
            $slug=$destination['slug']??null;
            if (is_string($slug)&&preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D',$slug)===1) {
                $paths[]='/destinations/'.$slug;
            }
        }

        $remaining=50000-count($paths);
        if ($remaining<0) throw new \LengthException('Published public content exceeds the sitemap URL limit.');
        if ($remaining>0) {
            foreach ($this->discovery->publicProfileSlugs($remaining) as $slug) {
                $paths[]='/profiles/'.$slug;
            }
        }

        return SitemapDocument::render($this->canonicalOrigin,$paths);
    }
}
