<?php
declare(strict_types=1);

namespace Talyvane\Http;

use PDO;
use Talyvane\Application\SEO\PublicSitemapService;
use Talyvane\Application\Content\EditorialContentService;
use Talyvane\Application\Globalization\PublicLocaleService;
use Talyvane\Domain\Globalization\LocaleTag;

/** Public CMS endpoints. Content is emitted as text, never trusted HTML. */
final class PublicSiteController
{
    public function __construct(
        private PDO $pdo,
        private ViewRenderer $views,
        private PublicSitemapService $sitemap,
        private EditorialContentService $editorial,
        private PublicLocaleService $locales
    ) {}

    public function sitemap(Request $request): Response
    {
        $xml = $this->sitemap->xml();
        return Response::html($xml)->withHeaders([
            'content-type'=>'application/xml; charset=utf-8',
            'cache-control'=>'public, max-age=3600',
        ]);
    }

    /** @param array<string,string> $params */
    public function faqs(Request $request,array $params=[]): Response
    {
        $locale=$this->resolveLocale($request,$params);
        if ($locale===null) return Response::html('Not Found',404);
        $fallbacks=$this->locales->fallbackLocales($locale);
        $contentLocale=$this->locales->defaultLocale();
        $faqs=$this->firstFaqs($fallbacks,$contentLocale);
        $brand=$this->publicBrand();
        $path='/faqs';
        $html=$this->views->render('public/faqs',[
            'brandName'=>$brand['brand_name'],
            'faqs'=>$faqs,
            'locale'=>$contentLocale,
            'requestedLocale'=>$locale,
            'homeUrl'=>$this->locales->localizedPath('/',$contentLocale),
            'localeOptions'=>$this->localeOptions($path),
            'alternateLinks'=>$this->alternateLinks($path,$this->availableFaqLocales()),
            'canonicalUrl'=>$this->sitemap->canonicalUrl($this->locales->localizedPath($path,$contentLocale)),
        ]);
        return $this->localizedResponse($html,$contentLocale,!isset($params['locale']));
    }

    /** @param array<string,string> $params */
    public function home(Request $request,array $params=[]): Response
    {
        $locale=$this->resolveLocale($request,$params);
        if ($locale===null) return Response::html('Not Found',404);
        $fallbacks=$this->locales->fallbackLocales($locale);
        $brand=$this->publicBrand();
        $sections=$this->homepageSections($fallbacks);
        $testimonialLocale=$this->locales->defaultLocale();
        $testimonials=$this->firstTestimonials($fallbacks,$testimonialLocale);
        $navigationLocale=$this->locales->defaultLocale();
        $navigation=$this->publicNavigationForFallback('header',$fallbacks,$navigationLocale);
        $footerNavigationLocale=$this->locales->defaultLocale();
        $footerNavigation=$this->publicNavigationForFallback('footer',$fallbacks,$footerNavigationLocale);
        $hasRequestedContent=false;
        foreach ($sections as $section) {
            if (($section['locale']??null)===$locale) {$hasRequestedContent=true;break;}
        }
        if (!$hasRequestedContent) {
            $hasRequestedContent=($testimonials[0]['locale']??null)===$locale ||
                ($navigation[0]['locale']??null)===$locale ||
                ($footerNavigation[0]['locale']??null)===$locale;
        }
        $canonicalLocale=$hasRequestedContent?$locale:$this->locales->defaultLocale();
        $html=$this->views->render('public/home',[
            'brand'=>$brand,
            'sections'=>$sections,
            'testimonials'=>$testimonials,
            'navigation'=>$navigation,
            'footerNavigation'=>$footerNavigation,
            'locale'=>$canonicalLocale,
            'requestedLocale'=>$locale,
            'homeUrl'=>$this->locales->localizedPath('/',$canonicalLocale),
            'faqsUrl'=>$this->locales->localizedPath('/faqs',$canonicalLocale),
            'localeOptions'=>$this->localeOptions('/'),
            'alternateLinks'=>$this->alternateLinks('/',$this->availableHomeLocales()),
            'requestId'=>$request->requestId,
            'canonicalUrl'=>$this->sitemap->canonicalUrl($this->locales->localizedPath('/',$canonicalLocale)),
        ]);
        return $this->localizedResponse($html,$canonicalLocale,!isset($params['locale']));
    }

    /** Only published CMS pages are resolvable by the public router. @param array<string,string> $params */
    public function page(Request $request,array $params): Response
    {
        $slug=(string)($params['slug']??'');
        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D',$slug)||strlen($slug)>190) {
            return Response::html('Not Found',404);
        }
        $locale=$this->resolveLocale($request,$params);
        if ($locale===null) return Response::html('Not Found',404);
        $page=null;
        foreach ($this->locales->fallbackLocales($locale) as $candidateLocale) {
            $query=$this->pdo->prepare(
                'SELECT p.title,p.locale,p.published_version,v.title AS published_title,
                        v.content AS published_content,v.metadata_json
                 FROM site_pages p
                 INNER JOIN site_page_versions v ON v.page_id=p.id AND v.version=p.published_version
                 WHERE p.slug=:slug AND p.status="published" AND p.published_version IS NOT NULL
                   AND p.locale=:locale LIMIT 1'
            );
            $query->execute(['slug'=>$slug,'locale'=>$candidateLocale]);
            $row=$query->fetch();
            if (is_array($row)) {$page=$row;break;}
        }
        if (!is_array($page)) return Response::html('Not Found',404);

        $contentLocale=(string)$page['locale'];
        $metadata=json_decode((string)($page['metadata_json']??''),true);
        $metadata=is_array($metadata)?$metadata:[];
        $brand=$this->publicBrand();
        $seo=$brand['seo_defaults'];
        $publishedTitle=(string)$page['published_title'];
        $metaTitle=is_string($metadata['meta_title']??null)&&$metadata['meta_title']!==''?$metadata['meta_title']:$publishedTitle;
        $titleSuffix=is_string($seo['title_suffix']??null)?$seo['title_suffix']:'';
        if ($titleSuffix!==''&&!str_ends_with($metaTitle,$titleSuffix)) $metaTitle.=$titleSuffix;
        $metaDescription=is_string($metadata['meta_description']??null)&&$metadata['meta_description']!==''
            ?$metadata['meta_description']
            :(is_string($seo['description']??null)?$seo['description']:$brand['tagline']);
        $robots=in_array($seo['robots']??'index,follow',['index,follow','noindex,nofollow'],true)?$seo['robots']:'index,follow';
        $path='/pages/'.$slug;
        $availablePageLocales=$this->availablePageLocales($slug);
        $html=$this->views->render('public/page',[
            'brand'=>$brand,
            'title'=>$publishedTitle,
            'content'=>(string)$page['published_content'],
            'metaTitle'=>$metaTitle,
            'metaDescription'=>$metaDescription,
            'robots'=>$robots,
            'locale'=>$contentLocale,
            'requestedLocale'=>$locale,
            'localeOptions'=>$this->localeOptions($path),
            'alternateLinks'=>$this->alternateLinks($path,$availablePageLocales),
            'canonicalUrl'=>$this->sitemap->canonicalUrl($this->locales->localizedPath($path,$contentLocale)),
            'navigation'=>$this->publicNavigationForFallback('header',$this->locales->fallbackLocales($contentLocale),$contentLocale),
            'footerNavigation'=>$this->publicNavigationForFallback('footer',$this->locales->fallbackLocales($contentLocale),$contentLocale),
        ]);
        return $this->localizedResponse($html,$contentLocale,!isset($params['locale']));
    }

    /** @return array{brand_name:string,tagline:string,seo_defaults:array<string,mixed>} */
    private function publicBrand(): array
    {
        $row=$this->pdo->query('SELECT brand_name,tagline,seo_defaults_json FROM brand_settings WHERE singleton_id=1')->fetch();
        if (!is_array($row)) return ['brand_name'=>'Talyvane','tagline'=>'','seo_defaults'=>['robots'=>'index,follow']];
        $seo=json_decode((string)($row['seo_defaults_json']??''),true);
        return [
            'brand_name'=>(string)$row['brand_name'],
            'tagline'=>(string)($row['tagline']??''),
            'seo_defaults'=>is_array($seo)?$seo:['robots'=>'index,follow'],
        ];
    }

    private function resolveLocale(Request $request,array $params): ?string
    {
        try {
            $explicit=is_string($params['locale']??null)?$params['locale']:null;
            return $this->locales->resolve($explicit,$request->header('accept-language'));
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /** @param list<string> $fallbacks @return list<array<string,mixed>> */
    private function firstFaqs(array $fallbacks,string &$resolvedLocale): array
    {
        foreach ($fallbacks as $locale) {
            $rows=$this->editorial->publicFaqs($locale);
            if ($rows!==[]) {$resolvedLocale=$locale;return $rows;}
        }
        return [];
    }

    /** @param list<string> $fallbacks @return list<array<string,mixed>> */
    private function firstTestimonials(array $fallbacks,string &$resolvedLocale): array
    {
        foreach ($fallbacks as $locale) {
            $rows=$this->editorial->publicTestimonials($locale);
            if ($rows!==[]) {$resolvedLocale=$locale;return $rows;}
        }
        return [];
    }

    /** @param list<string> $fallbacks @return list<array<string,mixed>> */
    private function homepageSections(array $fallbacks): array
    {
        $items=[];
        foreach ($fallbacks as $locale) {
            $query=$this->pdo->prepare(
                'SELECT section_key,title,content_json,sort_order FROM homepage_sections
                 WHERE status="published" AND locale=:locale ORDER BY sort_order,section_key'
            );
            $query->execute(['locale'=>$locale]);
            foreach ($query->fetchAll() as $row) {
                $key=(string)$row['section_key'];
                if (isset($items[$key])) continue;
                $content=json_decode((string)$row['content_json'],true);
                $items[$key]=[
                    'title'=>is_string($row['title'])?$row['title']:'',
                    'content'=>is_array($content)?$this->flattenContent($content):'',
                    'locale'=>$locale,
                    'sort_order'=>(int)$row['sort_order'],
                ];
            }
        }
        $items=array_values($items);
        usort($items,static fn(array $a,array $b): int =>
            ($a['sort_order']<=>$b['sort_order']) ?: strcmp($a['title'],$b['title'])
        );
        return $items;
    }

    /** @param list<string> $fallbacks @return list<array<string,mixed>> */
    private function publicNavigationForFallback(string $location,array $fallbacks,string &$resolvedLocale): array
    {
        foreach ($fallbacks as $locale) {
            $rows=$this->publicNavigation($location,$locale);
            if ($rows!==[]) {$resolvedLocale=$locale;return $rows;}
        }
        return [];
    }

    /** @return list<array{id:string,label:string,target_type:string,target_value:string,sort_order:int,locale:string}> */
    private function publicNavigation(string $location,string $locale): array
    {
        $query=$this->pdo->prepare(
            'SELECT n.id,n.label,n.target_type,n.target_value,n.sort_order
             FROM navigation_items n
             LEFT JOIN site_pages p
               ON n.target_type="page" AND n.target_value=CONCAT("/pages/",p.slug)
              AND p.locale=n.locale AND p.status="published" AND p.published_version IS NOT NULL
             WHERE n.location_key=:location AND n.locale=:locale AND n.enabled=1
               AND (n.target_type<>"page" OR p.id IS NOT NULL)
             ORDER BY n.sort_order,n.label LIMIT 100'
        );
        $query->execute(['location'=>$location,'locale'=>$locale]);
        $safe=[];
        foreach ($query->fetchAll() as $item) {
            $type=(string)($item['target_type']??'');
            $target=(string)($item['target_value']??'');
            $valid=false;
            if ($type==='url') {
                $parts=parse_url($target);
                $valid=filter_var($target,FILTER_VALIDATE_URL)!==false&&is_array($parts)&&
                    strtolower((string)($parts['scheme']??''))==='https'&&isset($parts['host'])&&
                    !isset($parts['user'])&&!isset($parts['pass']);
            } elseif ($type==='page') {
                $valid=preg_match('/^\/pages\/([a-z0-9]+(?:-[a-z0-9]+)*)$/D',$target,$matches)===1;
                if ($valid) $target=$this->locales->localizedPath($target,$locale);
            } elseif ($type==='route') {
                $valid=str_starts_with($target,'/')&&!str_starts_with($target,'//')&&
                    !str_contains($target,'..')&&!str_contains($target,'\\')&&
                    preg_match('/[\r\n\x00-\x1F]/',$target)!==1;
                if ($valid && in_array($target,['/','/faqs'],true)) {
                    $target=$this->locales->localizedPath($target,$locale);
                }
            }
            if ($valid) {
                $safe[]=[
                    'id'=>(string)$item['id'],
                    'label'=>(string)$item['label'],
                    'target_type'=>$type,
                    'target_value'=>$target,
                    'sort_order'=>(int)$item['sort_order'],
                    'locale'=>$locale,
                ];
            }
        }
        return $safe;
    }

    /** @return list<array{locale:string,url:string}> */
    private function localeOptions(string $path): array
    {
        $options=[];
        foreach ($this->locales->availableLocales() as $locale) {
            $options[]=['locale'=>$locale,'url'=>$this->locales->localizedPath($path,$locale)];
        }
        return $options;
    }

    /** @param list<string> $locales @return list<array{locale:string,url:string}> */
    private function alternateLinks(string $path,array $locales): array
    {
        $links=[];
        foreach ($locales as $locale) {
            try {$canonical=LocaleTag::canonicalize($locale);} catch (\InvalidArgumentException) {continue;}
            $links[]=['locale'=>$canonical,'url'=>$this->sitemap->canonicalUrl($this->locales->localizedPath($path,$canonical))];
        }
        return $links;
    }

    /** @return list<string> */
    private function availableHomeLocales(): array
    {
        $locales=$this->pdo->query(
            'SELECT locale FROM homepage_sections WHERE status="published"
             UNION SELECT v.locale FROM testimonials t
               JOIN testimonial_versions v ON v.testimonial_id=t.id AND v.version=t.published_version
               WHERE t.status="published" AND t.published_version IS NOT NULL AND TRIM(v.consent_reference)<>""
             UNION SELECT locale FROM navigation_items WHERE enabled=1
             ORDER BY locale LIMIT 100'
        )->fetchAll(PDO::FETCH_COLUMN);
        $locales[]=$this->locales->defaultLocale();
        return array_values(array_unique($locales));
    }

    /** @return list<string> */
    private function availableFaqLocales(): array
    {
        return $this->pdo->query(
            'SELECT DISTINCT v.locale FROM site_faqs f
             JOIN site_faq_versions v ON v.faq_id=f.id AND v.version=f.published_version
             WHERE f.status="published" AND f.published_version IS NOT NULL ORDER BY v.locale LIMIT 100'
        )->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return list<string> */
    private function availablePageLocales(string $slug): array
    {
        $query=$this->pdo->prepare(
            'SELECT locale FROM site_pages WHERE slug=:slug AND status="published"
             AND published_version IS NOT NULL ORDER BY locale LIMIT 100'
        );
        $query->execute(['slug'=>$slug]);
        return $query->fetchAll(PDO::FETCH_COLUMN);
    }

    private function localizedResponse(string $html,string $contentLocale,bool $varyByAcceptLanguage): Response
    {
        $headers=['content-language'=>$contentLocale];
        if ($varyByAcceptLanguage) $headers['vary']='Accept-Language';
        return Response::html($html)->withHeaders($headers);
    }

    /** @param array<mixed> $value */
    private function flattenContent(array $value): string
    {
        $parts=[];
        $walk=static function(mixed $item) use (&$walk,&$parts): void {
            if (is_string($item)||is_int($item)||is_float($item)) $parts[]=(string)$item;
            elseif (is_array($item)) foreach ($item as $child) $walk($child);
        };
        $walk($value);
        return implode("\n",$parts);
    }
}
