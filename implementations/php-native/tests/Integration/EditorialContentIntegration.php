<?php
declare(strict_types=1);

use Talyvane\Application\Content\EditorialContentService;
use Talyvane\Application\Globalization\PublicLocaleService;
use Talyvane\Http\ViewRenderer;
use Talyvane\Http\Router;
use Talyvane\Http\Request;
use Talyvane\Http\PublicSiteController;
use Talyvane\Application\Discovery\DiscoveryService;
use Talyvane\Application\SEO\PublicSitemapService;
use Talyvane\Infrastructure\Audit\AuditLogger;
use Talyvane\Security\Principal;

function runEditorialContentIntegration(PDO $pdo): int
{
    $assertions = 0;
    $assert = static function (bool $ok,string $message) use (&$assertions): void {
        $assertions++;
        if (!$ok) {
            throw new RuntimeException('Editorial content integration failed: ' . $message);
        }
    };
    $adminId = (string) $pdo->query('SELECT id FROM users WHERE email = "native-admin@example.test"')->fetchColumn();
    $admin = new Principal($adminId,['super_admin'],true);
    $service = new EditorialContentService($pdo,new AuditLogger($pdo));

    $faqId = $service->saveFaq(
        $admin,null,'How are enquiries handled?','Enquiries are reviewed by an authorised team member.',
        'en','general',10,'Create reviewed FAQ',bin2hex(random_bytes(16))
    );
    $assert($service->publicFaqs('en') === [],'unpublished FAQs are never exposed publicly');
    $service->publishFaq($admin,$faqId,'Approve initial FAQ publication',bin2hex(random_bytes(16)));
    $published = $service->publicFaqs('en');
    $assert(count($published) === 1 && $published[0]['question'] === 'How are enquiries handled?' &&
        $published[0]['answer'] === 'Enquiries are reviewed by an authorised team member.',
        'publication exposes an immutable, locale-scoped FAQ snapshot');

    $service->saveFaq(
        $admin,$faqId,'How are enquiries handled?','Enquiries are reviewed by a designated, authorised team member.',
        'en','general',10,'Clarify enquiry handling',bin2hex(random_bytes(16))
    );
    $stillPublished = $service->publicFaqs('en');
    $assert(count($stillPublished) === 1 &&
        $stillPublished[0]['answer'] === 'Enquiries are reviewed by an authorised team member.',
        'editing an FAQ creates a draft version without changing the current public snapshot');
    $service->publishFaq($admin,$faqId,'Approve clarified FAQ wording',bin2hex(random_bytes(16)));
    $revised = $service->publicFaqs('en');
    $assert(count($revised) === 1 &&
        $revised[0]['answer'] === 'Enquiries are reviewed by a designated, authorised team member.',
        'a reviewed FAQ revision becomes public only after explicit publication');

    try {
        $service->saveFaq($admin,null,'','Answer','en','general',0,'Invalid FAQ',bin2hex(random_bytes(16)));
        $assert(false,'FAQ questions cannot be empty');
    } catch (InvalidArgumentException) {
        $assert(true,'FAQ questions cannot be empty');
    }

    $clientId = (string) $pdo->query('SELECT id FROM users WHERE email = "native-client@example.test"')->fetchColumn();
    $client = new Principal($clientId,['client'],false);
    try {
        $service->saveFaq($client,null,'Client write','Not allowed','en','general',0,'Unauthorized FAQ write',bin2hex(random_bytes(16)));
        $assert(false,'clients cannot create or edit FAQs');
    } catch (DomainException) {
        $assert(true,'clients cannot create or edit FAQs');
    }

    $assert($service->publicFaqs('fr') === [],'FAQ publication is isolated by locale');

    $destinationId = sprintf('%08x-%04x-4%03x-8%03x-%012x', random_int(1,0xffffffff),random_int(0,0xffff),random_int(0,0xfff),random_int(0,0xfff),random_int(0,0xffffffffffff));
    $pdo->prepare(
        'INSERT INTO destinations (id,slug,country_code,city_name,display_name,currency_code,locale,time_zone,status,created_at,updated_at)
         VALUES (:id,:slug,"NG","Lagos","Editorial Test Destination","NGN","en","Africa/Lagos","draft",UTC_TIMESTAMP(),UTC_TIMESTAMP())'
    )->execute(['id'=>$destinationId,'slug'=>'editorial-test-'.bin2hex(random_bytes(4))]);
    $guideId=$service->saveDestinationGuide(
        $admin,null,$destinationId,'A considered guide to Lagos','Reviewed destination information.','en',
        'Lagos guide','A concise Lagos guide.','Create destination guide',bin2hex(random_bytes(16))
    );
    $assert($service->publicDestinationGuide($destinationId,'en')===null,'draft destination guides are not public');
    $service->publishDestinationGuide($admin,$guideId,'Approve destination guide',bin2hex(random_bytes(16)));
    $publicGuide=$service->publicDestinationGuide($destinationId,'en');
    $assert(is_array($publicGuide) && $publicGuide['title']==='A considered guide to Lagos' &&
        $publicGuide['content']==='Reviewed destination information.' && $publicGuide['meta_title']==='Lagos guide',
        'published destination guides expose only the approved locale snapshot and SEO metadata');
    $service->saveDestinationGuide(
        $admin,$guideId,$destinationId,'A considered guide to Lagos','Updated destination information.','en',
        'Lagos guide','Updated concise Lagos guide.','Update destination guide',bin2hex(random_bytes(16))
    );
    $assert($service->publicDestinationGuide($destinationId,'en')['content']==='Reviewed destination information.',
        'destination guide draft edits do not replace the published snapshot');
    $service->publishDestinationGuide($admin,$guideId,'Approve revised destination guide',bin2hex(random_bytes(16)));
    $assert($service->publicDestinationGuide($destinationId,'en')['content']==='Updated destination information.',
        'destination guide changes become public only after explicit publication');

    $testimonialId=$service->saveTestimonial(
        $admin,null,'A verified client','The team handled our enquiry with care.','en',
        'consent-record-2026-001',10,'Record documented testimonial consent',bin2hex(random_bytes(16))
    );
    $assert($service->publicTestimonials('en')===[],'draft testimonials are not public');
    $service->publishTestimonial($admin,$testimonialId,'Approve consented testimonial',bin2hex(random_bytes(16)));
    $legacyNoConsentId=sprintf('%08x-%04x-4%03x-8%03x-%012x',random_int(1,0xffffffff),random_int(0,0xffff),random_int(0,0xfff),random_int(0,0xfff),random_int(0,0xffffffffffff));
    $legacyNoConsentVersion=sprintf('%08x-%04x-4%03x-8%03x-%012x',random_int(1,0xffffffff),random_int(0,0xffff),random_int(0,0xfff),random_int(0,0xfff),random_int(0,0xffffffffffff));
    $pdo->prepare(
        'INSERT INTO testimonials (id,display_name,quote_text,locale,status,consent_reference,sort_order,created_by,created_at,updated_at,version,published_version,updated_by)
         VALUES (:id,"Legacy no-consent","Must not be public","en","published","",0,:actor,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1,1,:updated_by)'
    )->execute(['id'=>$legacyNoConsentId,'actor'=>$adminId,'updated_by'=>$adminId]);
    $pdo->prepare(
        'INSERT INTO testimonial_versions (id,testimonial_id,version,display_name,quote_text,locale,consent_reference,sort_order,changed_by,change_reason,created_at)
         VALUES (:id,:testimonial,1,"Legacy no-consent","Must not be public","en","",0,:actor,"Legacy test row",UTC_TIMESTAMP())'
    )->execute(['id'=>$legacyNoConsentVersion,'testimonial'=>$legacyNoConsentId,'actor'=>$adminId]);
    $publicTestimonials=$service->publicTestimonials('en');
    $assert(count($publicTestimonials)===1 && $publicTestimonials[0]['display_name']==='A verified client' &&
        !array_key_exists('consent_reference',$publicTestimonials[0]),
        'published testimonials expose the approved quote but never the private consent reference');
    $service->saveTestimonial(
        $admin,$testimonialId,'A verified client','The team responded carefully and promptly.','en',
        'consent-record-2026-002',10,'Update quote under renewed consent',bin2hex(random_bytes(16))
    );
    $assert($service->publicTestimonials('en')[0]['quote_text']==='The team handled our enquiry with care.',
        'testimonial draft edits preserve the prior published snapshot');
    $service->publishTestimonial($admin,$testimonialId,'Approve updated testimonial consent',bin2hex(random_bytes(16)));
    $assert($service->publicTestimonials('en')[0]['quote_text']==='The team responded carefully and promptly.',
        'a testimonial revision is public only after explicit publication');

    try {
        $service->saveTestimonial($admin,null,'No consent','Unapproved quote','en','',0,'Missing consent reference',bin2hex(random_bytes(16)));
        $assert(false,'testimonial publication records require a consent reference');
    } catch (InvalidArgumentException) {
        $assert(true,'testimonial publication records require a consent reference');
    }

    $localizedFaqId=$service->saveFaq(
        $admin,null,'使用哪種方式聯絡？','請使用已驗證的聯絡表單。','zh-hant-tw',
        'general',20,'Create script-specific localized FAQ',bin2hex(random_bytes(16))
    );
    $localizedFaq=$service->faq($localizedFaqId);
    $assert(is_array($localizedFaq) && $localizedFaq['locale']==='zh-Hant-TW',
        'CMS editorial records persist canonical BCP 47 script and region casing');
    $service->publishFaq($admin,$localizedFaqId,'Publish Traditional Chinese FAQ',bin2hex(random_bytes(16)));
    $publicLocalizedFaqs=$service->publicFaqs('zh-hant-tw');
    $assert(count($publicLocalizedFaqs)===1 && $publicLocalizedFaqs[0]['locale']==='zh-Hant-TW',
        'public editorial projections accept and normalize full BCP 47 script-region tags');

    $localizedGuideId=$service->saveDestinationGuide(
        $admin,null,$destinationId,'拉各斯指南','經審核的目的地資訊。','zh-hant-tw',
        '拉各斯指南','拉各斯旅遊指南。','Create Traditional Chinese destination guide',bin2hex(random_bytes(16))
    );
    $service->publishDestinationGuide($admin,$localizedGuideId,'Publish localized destination guide',bin2hex(random_bytes(16)));
    $localizedGuide=$service->publicDestinationGuide($destinationId,'zh-hant-tw');
    $assert(is_array($localizedGuide) && $localizedGuide['locale']==='zh-Hant-TW',
        'destination guide publication preserves a canonical script-specific locale');

    $localizedTestimonialId=$service->saveTestimonial(
        $admin,null,'客戶','服務過程清晰而專業。','zh-hant-tw',
        'consent-record-zh-2026-001',20,'Record localized testimonial consent',bin2hex(random_bytes(16))
    );
    $service->publishTestimonial($admin,$localizedTestimonialId,'Publish localized testimonial',bin2hex(random_bytes(16)));
    $localizedTestimonials=$service->publicTestimonials('zh-hant-tw');
    $assert(count($localizedTestimonials)===1 && $localizedTestimonials[0]['locale']==='zh-Hant-TW',
        'consented testimonials support canonical script-specific BCP 47 locale tags');

    try {
        $service->saveFaq($admin,null,'Malformed locale','No publication','en--US','general',0,
            'Reject malformed BCP 47 tag',bin2hex(random_bytes(16)));
        $assert(false,'malformed BCP 47 locale tags cannot be stored');
    } catch (InvalidArgumentException) {
        $assert(true,'malformed BCP 47 locale tags cannot be stored');
    }


    $publicLocales=new PublicLocaleService($pdo);
    $availableLocales=$publicLocales->availableLocales();
    $assert($publicLocales->defaultLocale()==='en' && in_array('zh-Hant-TW',$availableLocales,true),
        'public locale catalog combines the deployment default with currently published locale content');
    $assert($publicLocales->resolve(null,'zh-Hant-TW, en;q=0.5')==='zh-Hant-TW' &&
        $publicLocales->resolve('fr-FR','en')==='fr-FR',
        'explicit localized routes take precedence while root routes negotiate Accept-Language');
    $assert($publicLocales->fallbackLocales('zh-Hant-TW')===['zh-Hant-TW','zh-Hant','zh','en'] &&
        $publicLocales->localizedPath('/pages/privacy','zh-Hant-TW')==='/l/zh-hant-tw/pages/privacy',
        'public locale context exposes deterministic fallback and stable lowercase URL prefixes');


    $views=new ViewRenderer(dirname(__DIR__,2).'/views');
    $sitemap=new PublicSitemapService($pdo,new DiscoveryService($pdo),'https://example.test',$publicLocales);
    $publicController=new PublicSiteController($pdo,$views,$sitemap,$service,$publicLocales);
    $localizedSitemap=$sitemap->xml();
    $assert(str_contains($localizedSitemap,'https://example.test/l/zh-hant-tw') &&
        str_contains($localizedSitemap,'https://example.test/l/zh-hant-tw/pages/welcome') &&
        str_contains($localizedSitemap,'https://example.test/l/zh-hant-tw/faqs'),
        'XML sitemap exposes published localized homepage, CMS page and FAQ routes');
    $localizedPageResponse=$publicController->page(
        new Request('GET','/l/zh-hant-tw/pages/welcome',['accept-language'=>'en']),
        ['locale'=>'zh-hant-tw','slug'=>'welcome']
    );
    $assert($localizedPageResponse->status===200 &&
        str_contains($localizedPageResponse->body,'<html lang="zh-Hant-TW">') &&
        str_contains($localizedPageResponse->body,'https://example.test/l/zh-hant-tw/pages/welcome') &&
        ($localizedPageResponse->headers['content-language']??null)==='zh-Hant-TW',
        'localized CMS routes render the selected language, canonical URL and Content-Language metadata');
    $localizedRouter=new Router();
    $localizedRouter->add('GET','/l/{locale}/pages/{slug}',static fn(Request $request,array $params): \Talyvane\Http\Response =>
        $publicController->page($request,$params)
    );
    $routedPageResponse=$localizedRouter->dispatch(
        new Request('GET','/l/zh-hant-tw/pages/welcome',['accept-language'=>'en'])
    );
    $assert($routedPageResponse->status===200 && str_contains($routedPageResponse->body,'歡迎來到我們的服務。'),
        'locale-prefixed route parameters reach the localized CMS page handler');

    $fallbackPageResponse=$publicController->page(
        new Request('GET','/l/fr-fr/pages/privacy',['accept-language'=>'fr-FR']),
        ['locale'=>'fr-fr','slug'=>'privacy']
    );
    $assert($fallbackPageResponse->status===200 &&
        str_contains($fallbackPageResponse->body,'<html lang="en">') &&
        str_contains($fallbackPageResponse->body,'https://example.test/pages/privacy') &&
        ($fallbackPageResponse->headers['content-language']??null)==='en',
        'localized CMS pages fall back to the deployment default and canonicalize to the actual published language');
    $invalidLocaleResponse=$publicController->page(
        new Request('GET','/l/en--US/pages/privacy'),
        ['locale'=>'en--US','slug'=>'privacy']
    );
    $assert($invalidLocaleResponse->status===404,'malformed locale path segments are rejected');

    $negotiatedFaqResponse=$publicController->faqs(new Request('GET','/faqs',['accept-language'=>'zh-Hant-TW, en;q=0.5']));
    $assert($negotiatedFaqResponse->status===200 &&
        str_contains($negotiatedFaqResponse->body,'<html lang="zh-Hant-TW">') &&
        str_contains($negotiatedFaqResponse->body,'使用哪種方式聯絡？') &&
        ($negotiatedFaqResponse->headers['vary']??null)==='Accept-Language',
        'root FAQ routes negotiate Accept-Language and advertise cache variance');
    $negotiatedHomeResponse=$publicController->home(new Request('GET','/',['accept-language'=>'zh-Hant-TW, en;q=0.5']));
    $assert($negotiatedHomeResponse->status===200 &&
        str_contains($negotiatedHomeResponse->body,'<html lang="zh-Hant-TW">') &&
        str_contains($negotiatedHomeResponse->body,'https://example.test/l/zh-hant-tw') &&
        ($negotiatedHomeResponse->headers['vary']??null)==='Accept-Language',
        'root homepage negotiates the visitor language and exposes a canonical localized URL');

    return $assertions;
}
