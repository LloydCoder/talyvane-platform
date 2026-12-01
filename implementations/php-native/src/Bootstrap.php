<?php
declare(strict_types=1);

namespace Talyvane;

use Talyvane\Application\Companions\CompanionProfilePublicationService;
use Talyvane\Application\Destinations\DestinationManagementService;
use Talyvane\Application\Destinations\DestinationCoverService;
use Talyvane\Application\Globalization\MarketPolicyManagementService;
use Talyvane\Application\Globalization\GlobalizationSettingsService;
use Talyvane\Application\Payments\PaymentSettingsService;
use Talyvane\Application\Payments\PaymentMethodManagementService;
use Talyvane\Application\Clients\ClientFavoriteService;
use Talyvane\Application\Safeguarding\SafeguardingCaseService;
use Talyvane\Application\Safeguarding\SafeguardingCryptoService;
use Talyvane\Application\Safeguarding\LocalSafeguardingCaseKeyProvider;
use Talyvane\Application\Safeguarding\VaultTransitSafeguardingCaseKeyProvider;
use Talyvane\Application\Safeguarding\SafeguardingNotificationOutbox;
use Talyvane\Application\Safeguarding\SafeguardingBackupPolicyService;
use Talyvane\Application\Safeguarding\SafeguardingRetentionPolicyService;
use Talyvane\Application\Safeguarding\SafeguardingRestoreVerificationService;
use Talyvane\Security\SecretBox;
use Talyvane\Http\AdminSafeguardingController;
use Talyvane\Application\Clients\ClientMembershipService;
use Talyvane\Application\Clients\MembershipEntitlementService;
use Talyvane\Application\Clients\MembershipGalleryPolicyReadiness;
use Talyvane\Features\FeatureAvailability;
use Talyvane\Infrastructure\Database\FeatureStateRepository;
use Talyvane\Http\AdminClientController;
use Talyvane\Application\Companions\CompanionAvailabilityService;
use Talyvane\Application\Features\FeatureManagementService;
use Talyvane\Application\Bookings\BookingCommandService;
use Talyvane\Application\Bookings\BookingSettingsService;
use Talyvane\Application\Bookings\BookingQuoteService;
use Talyvane\Application\Bookings\BookingQueryService;
use Talyvane\Application\Bookings\BookingService;
use Talyvane\Application\Content\ContentManagementService;
use Talyvane\Application\Content\EditorialContentService;
use Talyvane\Application\Discovery\DiscoveryService;
use Talyvane\Application\SEO\PublicSitemapService;
use Talyvane\Application\Globalization\PublicLocaleService;
use Talyvane\Application\Media\ProfileMediaService;
use Talyvane\Application\ModelAgency\ModelAgencyApplicationService;
use Talyvane\Application\ModelAgency\ClientModelAgencyDistributionService;
use Talyvane\Application\ModelAgency\ModelCastingWorkflowService;
use Talyvane\Application\ModelAgency\ModelPortfolioService;
use Talyvane\Application\ModelAgency\ModelImageLicenceService;
use Talyvane\Application\ModelAgency\ModelAssignmentService;
use Talyvane\Application\ModelAgency\ModelAvailabilityService;
use Talyvane\Application\ModelAgency\ModelSettlementService;
use Talyvane\Application\ModelAgency\ModelApplicantRightsService;
use Talyvane\Application\CRM\EnquiryService;
use Talyvane\Application\Identity\AccountRecoveryService;
use Talyvane\Application\Identity\AuthenticationService;
use Talyvane\Application\Identity\EmailVerificationService;
use Talyvane\Application\Identity\MfaService;
use Talyvane\Application\Identity\PasswordChangeService;
use Talyvane\Application\Identity\PortalPrivacyExportService;
use Talyvane\Application\Identity\UserRegistrationService;
use Talyvane\Http\AdminCompanionController;
use Talyvane\Http\AdminDestinationController;
use Talyvane\Http\PublicDestinationCoverController;
use Talyvane\Http\AdminMarketController;
use Talyvane\Http\AdminGlobalizationController;
use Talyvane\Http\AdminPaymentSettingsController;
use Talyvane\Http\AdminPaymentMethodController;
use Talyvane\Http\AdminBookingSettingsController;
use Talyvane\Http\ClientFavoriteController;
use Talyvane\Http\ClientPrivateGalleryController;
use Talyvane\Http\CompanionMediaController;
use Talyvane\Http\CompanionAvailabilityController;
use Talyvane\Http\AdminFeatureController;
use Talyvane\Http\AdminAuthController;
use Talyvane\Http\AdminBookingQuoteController;
use Talyvane\Http\AdminBrandController;
use Talyvane\Http\AdminAuditController;
use Talyvane\Http\AdminModelAgencyController;
use Talyvane\Http\AdminModelCastingController;
use Talyvane\Http\AdminModelClientDistributionController;
use Talyvane\Http\ClientModelAgencyController;
use Talyvane\Http\AdminModelAssignmentController;
use Talyvane\Http\AdminModelSettlementController;
use Talyvane\Http\AdminModelPortfolioController;
use Talyvane\Http\AdminProfileMediaController;
use Talyvane\Http\AdminNavigationController;
use Talyvane\Http\AdminEnquiryController;
use Talyvane\Http\PortalAuthController;
use Talyvane\Http\PortalSecurityController;
use Talyvane\Http\PortalPrivacyController;
use Talyvane\Http\PublicModelAgencyController;
use Talyvane\Http\PublicProfileMediaController;
use Talyvane\Http\PublicModelAgencyRightsController;
use Talyvane\Http\PublicDiscoveryController;
use Talyvane\Http\PublicEnquiryController;
use Talyvane\Http\AdminContentController;
use Talyvane\Http\AdminFaqController;
use Talyvane\Http\AdminDestinationGuideController;
use Talyvane\Http\AdminTestimonialController;
use Talyvane\Http\PortalBookingController;
use Talyvane\Http\PublicSiteController;
use Talyvane\Http\Request;
use Talyvane\Http\Response;
use Talyvane\Http\Router;
use Talyvane\Http\ViewRenderer;
use Talyvane\Infrastructure\Audit\AuditLogger;
use Talyvane\Infrastructure\Audit\AuditQueryService;
use Talyvane\Infrastructure\Database\BookingPolicyRepository;
use Talyvane\Infrastructure\Database\ConnectionFactory;
use Talyvane\Infrastructure\Database\ReferenceDataImporter;
use Talyvane\Infrastructure\Mail\SmtpMailer;
use Talyvane\Infrastructure\Security\RateLimiter;
use Talyvane\Infrastructure\Storage\PrivateMediaStorage;


final class Bootstrap
{
    public static function kernel(string $root): object
    {
        $configPath = getenv('TALYVANE_CONFIG');
        if (!is_string($configPath) || $configPath === '' || !is_file($configPath) || !is_readable($configPath)) {
            throw new \RuntimeException('Private configuration is not available. Run the secure installer.');
        }
        $config = require $configPath;
        if (!is_array($config) || !isset($config['app_key']) || !is_string($config['app_key']) || strlen($config['app_key']) < 32) {
            throw new \RuntimeException('Private application configuration is invalid.');
        }
        if (!isset($config['database']) || !is_array($config['database'])) {
            throw new \RuntimeException('Database configuration is missing.');
        }

        $pdo = ConnectionFactory::mysql($config['database']);
        $referenceData = new ReferenceDataImporter($pdo);
        $referenceData->importIfNeeded(
            $root . '/database/reference-data/countries.json',
            $root . '/database/reference-data/currencies.json'
        );
        $views = new ViewRenderer($root . DIRECTORY_SEPARATOR . 'views');

        $audit = new AuditLogger($pdo);
        $rateLimiter = new RateLimiter(
            $pdo,
            hash_hmac('sha256', 'talyvane-rate-limiter-v1', $config['app_key'])
        );
        $mfa = new MfaService($pdo, new SecretBox($config['app_key']), $audit);
        $authentication = new AuthenticationService($pdo, $rateLimiter, $mfa);
        $passwords = new PasswordChangeService($pdo, $rateLimiter, $audit);

        $emailVerification = null;
        $registration = null;
        $recovery = null;
        $initialAdminRecovery = null;
        $modelApplicantRights = null;
        $portalPrivacyRights = null;
        $portalEmailChanges = null;
        $mailConfig = is_array($config['mail']['smtp'] ?? null)
            ? $config['mail']['smtp']
            : (is_array($config['mail'] ?? null) ? $config['mail'] : null);
        if (is_array($mailConfig)) {
            try {
                $mailer = new SmtpMailer($mailConfig);
                $emailVerification = new EmailVerificationService(
                    $pdo,
                    $mailer,
                    $rateLimiter,
                    $audit,
                    hash_hmac('sha256', 'talyvane-email-verification-v1', $config['app_key'])
                );
                $portalEmailChanges = new \Talyvane\Application\Identity\PortalEmailChangeService(
                    $pdo,$mailer,$rateLimiter,$audit,hash_hmac('sha256','talyvane-portal-email-change-v1',$config['app_key'])
                );
                $registration = new UserRegistrationService($pdo, $emailVerification, $rateLimiter, $audit);
                $recovery = new AccountRecoveryService($pdo, $emailVerification, $rateLimiter, $audit);
                $initialAdminRecovery = new \Talyvane\Application\Identity\InitialSuperAdminPasswordRecoveryService($pdo,$emailVerification,$mailer,$rateLimiter,$audit);
                $modelApplicantRights = new ModelApplicantRightsService($pdo, $mailer, $rateLimiter, $audit, hash_hmac('sha256', 'talyvane-model-applicant-rights-v1', $config['app_key']));
                $portalPrivacyRights = new \Talyvane\Application\Identity\PortalPrivacyRightsService($pdo,$mailer,$rateLimiter,$audit,new SecretBox($config['app_key']),hash_hmac('sha256','talyvane-portal-privacy-rights-v1',$config['app_key']));
            } catch (\InvalidArgumentException) {
                // Mail-dependent account creation stays unavailable; the public site and existing accounts remain usable.
            }
        }

        $discovery = new DiscoveryService($pdo);
        $sitemap = new PublicSitemapService($pdo,$discovery,(string) ($config['app_url'] ?? ''));
        $editorialContent = new EditorialContentService($pdo,$audit);
        $publicLocales = new PublicLocaleService($pdo);
        $public = new PublicSiteController($pdo,$views,$sitemap,$editorialContent,$publicLocales);
        $contentManagement = new ContentManagementService($pdo, $audit);
        $brandName = (string) ($contentManagement->publicBrand()['brand_name'] ?? 'Talyvane');
        $membershipEligibility = static function(string $dependency) use ($pdo,$brandName): bool {
            if ($dependency==='market.policy') {
                return MembershipGalleryPolicyReadiness::marketApproved($pdo);
            }
            if ($dependency==='consent.current') {
                return MembershipGalleryPolicyReadiness::approved($pdo,$brandName);
            }
            // Provider, legal and safeguarding readiness require independent external evidence.
            return false;
        };
        $membershipAvailability = new FeatureAvailability((new FeatureStateRepository($pdo))->enabledStates(),$membershipEligibility);
        $castingEligibility = static function(string $dependency) use ($pdo,$brandName): bool {
            if ($dependency==='market.policy') return MembershipGalleryPolicyReadiness::marketApproved($pdo);
            if ($dependency==='consent.current') return MembershipGalleryPolicyReadiness::approved($pdo,$brandName);
            // Legal, provider and independent safeguarding approvals are never inferred.
            return false;
        };
        $castingAvailability = new FeatureAvailability((new FeatureStateRepository($pdo))->enabledStates(),$castingEligibility);
        $membershipEntitlements = new MembershipEntitlementService($pdo,$membershipAvailability);
        $publicRoot = (string) ($config['paths']['document_root'] ?? ($_SERVER['DOCUMENT_ROOT'] ?? ''));
        $mediaStorage = new PrivateMediaStorage((string) ($config['paths']['storage'] ?? ''),$publicRoot);
        $profileMedia = new ProfileMediaService($pdo,$mediaStorage,$discovery,$audit,$membershipEntitlements);
        $publicDiscovery = new PublicDiscoveryController($discovery,$views,$authentication,$sitemap,$editorialContent,$publicLocales);
        $adminAuth = new AdminAuthController($authentication, $passwords, $contentManagement, $views);
        $adminInitialRecovery = new \Talyvane\Http\AdminInitialPasswordRecoveryController($initialAdminRecovery,$views,$brandName);
        $adminAudit = new AdminAuditController($authentication, new AuditQueryService($pdo), $views, (string) ($contentManagement->publicBrand()['brand_name'] ?? 'Talyvane'));
        $adminContent = new AdminContentController($pdo, $authentication, $contentManagement, $views);
        $adminFaqs = new AdminFaqController($authentication,$editorialContent,$views,$brandName);
        $adminDestinationGuides = new AdminDestinationGuideController($pdo,$authentication,$editorialContent,$views,$brandName);
        $adminTestimonials = new AdminTestimonialController($authentication,$editorialContent,$views,$brandName);
        $adminBrand = new AdminBrandController($authentication, $contentManagement, $views);
        $adminNavigation = new AdminNavigationController($pdo, $authentication, $contentManagement, $views);
        $enquiries = new EnquiryService($pdo, $rateLimiter, $audit, new SecretBox($config['app_key']));
        $companionMedia = new CompanionMediaController($authentication,$profileMedia,$views,$brandName);
        $adminProfileMedia = new AdminProfileMediaController($authentication,$profileMedia,$views,$brandName);
        $publicProfileMedia = new PublicProfileMediaController($profileMedia);
        $publicEnquiries = new PublicEnquiryController($enquiries,$contentManagement,$views,$brandName,$sitemap);
        $adminEnquiries = new AdminEnquiryController($enquiries, $authentication, $views, $brandName);
        $companionPublication = new CompanionProfilePublicationService($pdo, $audit);
        $adminCompanions = new AdminCompanionController($authentication, $companionPublication, $views, $brandName);
        $destinationCovers = new DestinationCoverService($pdo,$mediaStorage,$audit);
        $adminDestinations = new AdminDestinationController($authentication,new DestinationManagementService($pdo,$audit),$destinationCovers,$views,$brandName);
        $publicDestinationCovers = new PublicDestinationCoverController($destinationCovers);
        $adminMarkets = new AdminMarketController($authentication, new MarketPolicyManagementService($pdo, $audit), $views, $brandName);
        $globalizationSettings = new GlobalizationSettingsService($pdo,$audit);
        $adminGlobalization = new AdminGlobalizationController($authentication,$globalizationSettings,$views,$brandName);
        $paymentSettings = new PaymentSettingsService($pdo,$audit);
        $adminPaymentSettings = new AdminPaymentSettingsController($authentication,$paymentSettings,$membershipAvailability,$views,$brandName);
        $paymentMethods = new PaymentMethodManagementService($pdo,$audit,$membershipAvailability);
        $adminPaymentMethods = new AdminPaymentMethodController($authentication,$paymentMethods,$membershipAvailability,$views,$brandName);
        $bookingSettings = new BookingSettingsService($pdo,$audit,$membershipAvailability);
        $adminBookingSettings = new AdminBookingSettingsController($authentication,$bookingSettings,$views,$brandName);
        $featureManagement = new FeatureManagementService($pdo,new FeatureStateRepository($pdo),$audit,new SecretBox($config['app_key']),$membershipEligibility);
        $adminFeatures = new AdminFeatureController($authentication,$featureManagement,$views,$brandName);
        $modelApplications = new ModelAgencyApplicationService($pdo, $audit);
        $modelAgencyCipher = new SecretBox($config['app_key']);
        $modelCasting = new ModelCastingWorkflowService($pdo,$audit,$mediaStorage,$modelAgencyCipher,static fn():bool=>$castingAvailability->enabled('model-agency.casting'));
        $modelPortfolio = new ModelPortfolioService($pdo,$mediaStorage,$audit,$modelAgencyCipher,static fn():bool=>$castingAvailability->enabled('model-agency.usage-rights'));
        $modelImageLicences = new ModelImageLicenceService($pdo,$audit,$modelAgencyCipher,$mediaStorage,static fn():bool=>$castingAvailability->enabled('model-agency.usage-rights'));
        $publicModelAgency = new PublicModelAgencyController($pdo, $modelApplications, $contentManagement, $rateLimiter, $modelApplicantRights, $views);
        $adminModelAgency = new AdminModelAgencyController($authentication, $modelApplications, $views, $brandName);
        $adminModelCasting = new AdminModelCastingController($authentication,$modelCasting,$views,$brandName);
        $clientModelDistribution = new ClientModelAgencyDistributionService($pdo,$mediaStorage,$audit,$modelAgencyCipher);
        $adminModelClientDistribution = new AdminModelClientDistributionController($authentication,$clientModelDistribution,$views,$brandName);
        $clientModelAgency = new ClientModelAgencyController($authentication,$clientModelDistribution,$views,$brandName);
        $modelAssignments = new ModelAssignmentService($pdo,$audit,$modelAgencyCipher,$mediaStorage,static fn():bool=>$castingAvailability->enabled('model-agency.assignments'));
        $modelAvailability = new ModelAvailabilityService($pdo,$audit);
        $adminModelAssignments = new AdminModelAssignmentController($authentication,$modelAssignments,$views,$brandName);
        $modelSettlements = new ModelSettlementService($pdo,$audit,$modelAgencyCipher,static fn():bool=>$castingAvailability->enabled('model-agency.settlements'));
        $adminModelSettlements = new AdminModelSettlementController($authentication,$modelSettlements,$views,$brandName);
        $adminModelPortfolio = new AdminModelPortfolioController($authentication,$modelPortfolio,$modelImageLicences,$views,$brandName);
        $publicModelAgencyRights = new PublicModelAgencyRightsController($modelApplicantRights, $views, $brandName, $modelPortfolio, $modelCasting, $modelAssignments, $modelImageLicences, $modelAvailability);
        $bookingPolicies = new BookingPolicyRepository($pdo);
        $bookingQuotes = new BookingQuoteService($pdo,$audit,$bookingPolicies);
        $adminBookingQuotes = new AdminBookingQuoteController($authentication,$bookingQuotes,$views,$brandName);
        $bookingNotifications = new \Talyvane\Application\Bookings\BookingNotificationOutbox($pdo,new SecretBox($config['app_key']),hash('sha256',$config['app_key'].'|booking-notification-fingerprint-v1',true));
        $bookingService = new BookingService($pdo, $bookingPolicies, $audit, $bookingNotifications);
        $bookingCommands = new BookingCommandService($pdo, $bookingPolicies, $audit, $bookingNotifications);
        $bookingQueries = new BookingQueryService($pdo);
        $bookingCalendar = new \Talyvane\Application\Bookings\BookingCalendarService($pdo,hash_hmac('sha256','talyvane-calendar-uid-v1',$config['app_key'],true));
        $calendarFeedTokens = new \Talyvane\Application\Bookings\CalendarFeedTokenService($pdo,$audit);
        $portalBookings = new PortalBookingController($authentication, $bookingService, $bookingCommands, $bookingQueries, $bookingCalendar, $calendarFeedTokens, $bookingQuotes, $discovery, $views, $brandName);
        $companionAvailability = new CompanionAvailabilityController($authentication, new CompanionAvailabilityService($pdo, $audit, $membershipAvailability), $views, $brandName);
        $clientMemberships = new ClientMembershipService($pdo,$audit,$membershipAvailability);
        $portalAuth = new PortalAuthController($pdo, $authentication, $contentManagement, $views, $registration, $emailVerification, $recovery, $clientMemberships);
        $portalSecurity = new PortalSecurityController($authentication,$passwords,$views,$brandName,$portalEmailChanges);
        $portalPrivacy = new PortalPrivacyController($authentication,new PortalPrivacyExportService($pdo,$audit,$rateLimiter));
        $portalPrivacyRightsController = new \Talyvane\Http\PortalPrivacyRightsController($authentication,$portalPrivacyRights,$views,$brandName);
        $privacyOutcomeOutbox = new \Talyvane\Application\Identity\PortalPrivacyOutcomeOutbox($pdo,new SecretBox($config['app_key']));
        $adminPrivacyRights = new \Talyvane\Application\Identity\PortalPrivacyRightsAdminService($pdo,new SecretBox($config['app_key']),$audit,$privacyOutcomeOutbox);
        $adminPrivacyRightsController = new \Talyvane\Http\AdminPrivacyRightsController($authentication,$adminPrivacyRights,$views,$brandName);
        $clientFavorites = new ClientFavoriteController($authentication, new ClientFavoriteService($pdo, $audit, $discovery), $views, $brandName);
        $clientPrivateGallery = new ClientPrivateGalleryController($authentication,$profileMedia,$views,$brandName);
        $adminClients = new AdminClientController($pdo,$authentication,$clientMemberships,$views,$brandName);
        $vaultConfig = $config['safeguarding']['vault'] ?? null;
        $caseKeyProvider = is_array($vaultConfig) && ($vaultConfig['enabled'] ?? false) === true
            ? new VaultTransitSafeguardingCaseKeyProvider($vaultConfig)
            : new LocalSafeguardingCaseKeyProvider($config['app_key']);
        $safeguardingCrypto = new SafeguardingCryptoService($caseKeyProvider);
        $notificationOutbox = new SafeguardingNotificationOutbox($pdo,new SecretBox($config['app_key']),hash('sha256',$config['app_key'].'|safeguarding-outbox-fingerprint-v1',true));
        $safeguardingCases = new SafeguardingCaseService($pdo,$safeguardingCrypto,$audit,$notificationOutbox);
        $backupPolicyService = new SafeguardingBackupPolicyService($pdo,$audit);
        $retentionPolicyService = new SafeguardingRetentionPolicyService($pdo,$audit);
        $restoreVerificationService = new SafeguardingRestoreVerificationService($pdo,$safeguardingCrypto,$audit);
        $safeguardingController = new AdminSafeguardingController($authentication,$safeguardingCases,$backupPolicyService,$retentionPolicyService,$restoreVerificationService,$views,$brandName);
        $router = new Router();

        $router->add('GET', '/', static fn(Request $request): Response => $public->home($request));
        $router->add('GET', '/faqs', static fn(Request $request): Response => $public->faqs($request));
        $router->add('GET', '/l/{locale}', static fn(Request $request,array $params): Response => $public->home($request,$params));
        $router->add('GET', '/l/{locale}/faqs', static fn(Request $request,array $params): Response => $public->faqs($request,$params));
        $router->add('GET', '/l/{locale}/pages/{slug}', static fn(Request $request,array $params): Response => $public->page($request,$params));
        $router->add('GET', '/sitemap.xml', static fn(Request $request): Response => $public->sitemap($request));
        $router->add('GET', '/contact', static fn(Request $request): Response => $publicEnquiries->create($request));
        $router->add('POST', '/enquiries', static fn(Request $request): Response => $publicEnquiries->store($request));
        $router->add('GET', '/model-agency/apply', static fn(Request $request): Response => $publicModelAgency->form($request));
        $router->add('POST', '/model-agency/apply', static fn(Request $request): Response => $publicModelAgency->submit($request));
        $router->add('GET', '/model-agency/privacy', static fn(Request $request): Response => $publicModelAgencyRights->requestForm($request));
        $router->add('POST', '/model-agency/privacy', static fn(Request $request): Response => $publicModelAgencyRights->request($request));
        $router->add('GET', '/model-agency/privacy/verify', static fn(Request $request): Response => $publicModelAgencyRights->verifyForm($request));
        $router->add('POST', '/model-agency/privacy/verify', static fn(Request $request): Response => $publicModelAgencyRights->verify($request));
        $router->add('POST', '/model-agency/privacy/correct', static fn(Request $request): Response => $publicModelAgencyRights->correct($request));
        $router->add('POST', '/model-agency/privacy/withdraw', static fn(Request $request): Response => $publicModelAgencyRights->withdraw($request));
        $router->add('POST', '/model-agency/privacy/erase', static fn(Request $request): Response => $publicModelAgencyRights->erase($request));
        $router->add('POST', '/model-agency/privacy/withdraw-portfolio', static fn(Request $request): Response => $publicModelAgencyRights->withdrawPortfolio($request));
        $router->add('GET', '/model-agency/portal', static fn(Request $request): Response => $publicModelAgencyRights->portal($request));
        $router->add('POST', '/model-agency/portal/profile', static fn(Request $request): Response => $publicModelAgencyRights->portalCorrect($request));
        $router->add('POST', '/model-agency/portal/portfolio', static fn(Request $request): Response => $publicModelAgencyRights->portalUpload($request));
        $router->add('POST', '/model-agency/portal/casting', static fn(Request $request): Response => $publicModelAgencyRights->portalSubmitCasting($request));
        $router->add('POST', '/model-agency/portal/assignments/{id}/respond', static fn(Request $request,array $params): Response => $publicModelAgencyRights->portalRespondAssignment($request,$params));
        $router->add('POST', '/model-agency/portal/licences/{id}/respond', static fn(Request $request,array $params): Response => $publicModelAgencyRights->portalRespondLicenceConsent($request,$params));
        $router->add('POST', '/model-agency/portal/licences/{id}/withdraw-consent', static fn(Request $request,array $params): Response => $publicModelAgencyRights->portalWithdrawLicence($request,$params));
        $router->add('POST', '/model-agency/portal/availability', static fn(Request $request): Response => $publicModelAgencyRights->portalCreateAvailability($request));
        $router->add('POST', '/model-agency/portal/availability/{id}/cancel', static fn(Request $request,array $params): Response => $publicModelAgencyRights->portalCancelAvailability($request,$params));
        $router->add('GET', '/model-agency/portal/portfolio/{id}/preview', static fn(Request $request,array $params): Response => $publicModelAgencyRights->portalPreview($request,$params));
        $router->add('POST', '/model-agency/portal/portfolio/{id}/withdraw', static fn(Request $request,array $params): Response => $publicModelAgencyRights->portalWithdraw($request,$params));
        $router->add('POST', '/model-agency/portal/logout', static fn(Request $request): Response => $publicModelAgencyRights->portalLogout($request));
        $router->add('GET', '/destinations', static fn(Request $request): Response => $publicDiscovery->destinations($request));
        $router->add('GET', '/companions', static fn(Request $request): Response => $publicDiscovery->companions($request));
        $router->add('GET', '/companions/{slug}', static fn(Request $request, array $params): Response => $publicDiscovery->companion($request,$params));
        $router->add('GET', '/destinations/{slug}', static fn(Request $request, array $params): Response => $publicDiscovery->destination($request, $params));
        $router->add('GET', '/destination-covers/{slug}', static fn(Request $request,array $params): Response => $publicDestinationCovers->show($request,$params));
        $router->add('GET', '/profiles/{slug}', static fn(Request $request, array $params): Response => $publicDiscovery->profile($request, $params));
        $router->add('GET', '/profile-media/{id}', static fn(Request $request, array $params): Response => $publicProfileMedia->show($request,$params));
        $router->add('GET', '/pages/{slug}', static fn(Request $request, array $params): Response => $public->page($request, $params));
        $router->add('GET', '/privacy', static fn(Request $request): Response => $public->page($request, ['slug'=>'privacy']));
        $router->add('GET', '/terms', static fn(Request $request): Response => $public->page($request, ['slug'=>'terms']));

        $router->add('GET', '/portal/privacy/export', static fn(Request $request): Response => $portalPrivacy->export($request));
        $router->add('GET', '/portal/privacy', static fn(Request $request): Response => $portalPrivacyRightsController->index($request));
        $router->add('POST', '/portal/privacy/requests', static fn(Request $request): Response => $portalPrivacyRightsController->request($request));
        $router->add('POST', '/portal/privacy/verify', static fn(Request $request): Response => $portalPrivacyRightsController->verify($request));
        $router->add('GET', '/admin/privacy/requests', static fn(Request $request): Response => $adminPrivacyRightsController->index($request));
        $router->add('POST', '/admin/privacy/requests/review', static fn(Request $request): Response => $adminPrivacyRightsController->review($request));
        $router->add('POST', '/admin/privacy/requests/external-evidence', static fn(Request $request): Response => $adminPrivacyRightsController->recordExternalEvidence($request));
        $router->add('GET', '/admin/privacy/requests', static fn(Request $request): Response => $adminPrivacyRightsController->index($request));
        $router->add('GET', '/portal/security', static fn(Request $request): Response => $portalSecurity->index($request));
        $router->add('POST', '/portal/security', static fn(Request $request): Response => $portalSecurity->changePassword($request));
        $router->add('POST', '/portal/security/email/request', static fn(Request $request): Response => $portalSecurity->requestEmailChange($request));
        $router->add('POST', '/portal/security/email/verify', static fn(Request $request): Response => $portalSecurity->verifyEmailChange($request));
        $router->add('GET', '/portal/register', static fn(Request $request): Response => $portalAuth->registerForm($request));
        $router->add('POST', '/portal/register', static fn(Request $request): Response => $portalAuth->register($request));
        $router->add('GET', '/portal/verify', static fn(Request $request): Response => $portalAuth->verifyForm($request));
        $router->add('POST', '/portal/verify', static fn(Request $request): Response => $portalAuth->verify($request));
        $router->add('POST', '/portal/verify/resend', static fn(Request $request): Response => $portalAuth->resendVerification($request));
        $router->add('GET', '/portal/recovery', static fn(Request $request): Response => $portalAuth->recoveryForm($request));
        $router->add('POST', '/portal/recovery', static fn(Request $request): Response => $portalAuth->requestRecovery($request));
        $router->add('POST', '/portal/recovery/complete', static fn(Request $request): Response => $portalAuth->completeRecovery($request));
        $router->add('GET', '/portal/login', static fn(Request $request): Response => $portalAuth->loginForm($request));
        $router->add('POST', '/portal/login', static fn(Request $request): Response => $portalAuth->login($request));
        $router->add('GET', '/portal', static fn(Request $request): Response => $portalAuth->dashboard($request));
        $router->add('POST', '/portal/logout', static fn(Request $request): Response => $portalAuth->logout($request));
        $router->add('GET', '/portal/calendar/feed.ics', static fn(Request $request): Response => $portalBookings->calendarFeed($request));
        $router->add('POST', '/portal/calendar/feed-tokens', static fn(Request $request): Response => $portalBookings->createCalendarFeedToken($request));
        $router->add('POST', '/portal/calendar/feed-tokens/{id}/revoke', static fn(Request $request,array $params): Response => $portalBookings->revokeCalendarFeedToken($request,$params));
        $router->add('GET', '/portal/calendar', static fn(Request $request): Response => $portalBookings->clientCalendar($request));
        $router->add('GET', '/portal/calendar.ics', static fn(Request $request): Response => $portalBookings->clientCalendarIcs($request));
        $router->add('GET', '/portal/companion/calendar', static fn(Request $request): Response => $portalBookings->companionCalendar($request));
        $router->add('GET', '/portal/companion/calendar.ics', static fn(Request $request): Response => $portalBookings->companionCalendarIcs($request));
        $router->add('GET', '/portal/bookings', static fn(Request $request): Response => $portalBookings->clientIndex($request));
        $router->add('GET', '/portal/favorites', static fn(Request $request): Response => $clientFavorites->index($request));
        $router->add('GET', '/portal/gallery', static fn(Request $request): Response => $clientPrivateGallery->index($request));
        $router->add('GET', '/portal/model-agency', static fn(Request $request): Response => $clientModelAgency->index($request));
        $router->add('GET', '/portal/model-agency/casting/{call}/candidate/{submission}/image', static fn(Request $request,array $params): Response => $clientModelAgency->candidateImage($request,$params));
        $router->add('GET', '/portal/gallery/{id}', static fn(Request $request,array $params): Response => $clientPrivateGallery->show($request,$params));
        $router->add('POST', '/portal/favorites/{slug}', static fn(Request $request, array $params): Response => $clientFavorites->add($request, $params));
        $router->add('POST', '/portal/favorites/{slug}/remove', static fn(Request $request, array $params): Response => $clientFavorites->remove($request, $params));
        $router->add('GET', '/portal/bookings/new', static fn(Request $request): Response => $portalBookings->newForm($request));
        $router->add('POST', '/portal/quotes/{id}/accept', static fn(Request $request,array $params): Response => $portalBookings->acceptQuote($request,$params));
        $router->add('POST', '/portal/bookings', static fn(Request $request): Response => $portalBookings->store($request));
        $router->add('GET', '/portal/bookings/{id}/reschedule', static fn(Request $request, array $params): Response => $portalBookings->rescheduleForm($request, $params));
        $router->add('POST', '/portal/bookings/{id}/reschedule', static fn(Request $request, array $params): Response => $portalBookings->reschedule($request, $params));
        $router->add('POST', '/portal/bookings/{id}/cancel', static fn(Request $request, array $params): Response => $portalBookings->cancel($request, $params));
        $router->add('GET', '/portal/companion/bookings', static fn(Request $request): Response => $portalBookings->companionIndex($request));
        $router->add('GET', '/portal/companion/media', static fn(Request $request): Response => $companionMedia->index($request));
        $router->add('POST', '/portal/companion/media', static fn(Request $request): Response => $companionMedia->submit($request));
        $router->add('POST', '/portal/companion/media/{id}/withdraw', static fn(Request $request,array $params): Response => $companionMedia->withdraw($request,$params));
        $router->add('POST', '/portal/companion/media/{id}/members-only/consent', static fn(Request $request,array $params): Response => $companionMedia->grantMembersOnlyConsent($request,$params));
        $router->add('POST', '/portal/companion/media/{id}/members-only/withdraw', static fn(Request $request,array $params): Response => $companionMedia->withdrawMembersOnlyConsent($request,$params));
        $router->add('POST', '/portal/companion/publication/withdraw', static fn(Request $request): Response => $companionMedia->withdrawPublicationConsent($request));
        $router->add('POST', '/portal/companion/publication/renew', static fn(Request $request): Response => $companionMedia->renewPublicationConsent($request));
        $router->add('GET', '/portal/companion/availability', static fn(Request $request): Response => $companionAvailability->index($request));
        $router->add('POST', '/portal/companion/availability', static fn(Request $request): Response => $companionAvailability->save($request));
        $router->add('POST', '/portal/companion/automatic-booking', static fn(Request $request): Response => $companionAvailability->automaticBookingPreference($request));
        $router->add('POST', '/portal/companion/availability/{id}/delete', static fn(Request $request, array $params): Response => $companionAvailability->delete($request, $params));
        $router->add('POST', '/portal/companion/bookings/{id}/decision', static fn(Request $request, array $params): Response => $portalBookings->companionDecision($request, $params));

        $router->add('GET', '/admin/first-login/recover', static fn(Request $request): Response => $adminInitialRecovery->create($request));
        $router->add('POST', '/admin/first-login/recover', static fn(Request $request): Response => $adminInitialRecovery->send($request));
        $router->add('GET', '/admin/first-login/recover/verify', static fn(Request $request): Response => $adminInitialRecovery->verifyForm($request));
        $router->add('POST', '/admin/first-login/recover/verify', static fn(Request $request): Response => $adminInitialRecovery->complete($request));
        $router->add('GET', '/admin/login', static fn(Request $request): Response => $adminAuth->loginForm($request));
        $router->add('POST', '/admin/login', static fn(Request $request): Response => $adminAuth->login($request));
        $router->add('GET', '/admin/first-login', static fn(Request $request): Response => $adminAuth->firstLoginForm($request));
        $router->add('POST', '/admin/first-login', static fn(Request $request): Response => $adminAuth->firstLogin($request));
        $router->add('GET', '/admin/mfa', static fn(Request $request): Response => $adminAuth->mfaForm($request));
        $router->add('POST', '/admin/mfa', static fn(Request $request): Response => $adminAuth->mfa($request));
        $router->add('GET', '/admin/mfa/setup', static fn(Request $request): Response => $adminAuth->mfaSetupForm($request));
        $router->add('POST', '/admin/mfa/setup', static fn(Request $request): Response => $adminAuth->mfaSetup($request));
        $router->add('GET', '/admin/recovery-codes', static fn(Request $request): Response => $adminAuth->recoveryCodes($request));
        $router->add('GET', '/admin', static fn(Request $request): Response => $adminAuth->dashboard($request));
        $router->add('GET', '/admin/audit', static fn(Request $request): Response => $adminAudit->index($request));
        $router->add('GET', '/admin/profile-media', static fn(Request $request): Response => $adminProfileMedia->index($request));
        $router->add('GET', '/admin/profile-media/{id}/preview', static fn(Request $request,array $params): Response => $adminProfileMedia->preview($request,$params));
        $router->add('POST', '/admin/profile-media/{id}/review', static fn(Request $request,array $params): Response => $adminProfileMedia->review($request,$params));
        $router->add('POST', '/admin/logout', static fn(Request $request): Response => $adminAuth->logout($request));
        $router->add('GET', '/admin/brand', static fn(Request $request): Response => $adminBrand->show($request));
        $router->add('POST', '/admin/brand', static fn(Request $request): Response => $adminBrand->update($request));
        $router->add('GET', '/admin/bookings', static fn(Request $request): Response => $portalBookings->adminIndex($request));
        $router->add('GET', '/admin/booking-quotes', static fn(Request $request): Response => $adminBookingQuotes->index($request));
        $router->add('POST', '/admin/booking-quotes', static fn(Request $request): Response => $adminBookingQuotes->create($request));
        $router->add('POST', '/admin/bookings/{id}/status', static fn(Request $request, array $params): Response => $portalBookings->adminTransition($request, $params));
        $router->add('GET', '/admin/model-agency', static fn(Request $request): Response => $adminModelAgency->index($request));
        $router->add('GET', '/admin/model-agency/verifications', static fn(Request $request): Response => $adminModelAgency->verificationQueue($request));
        $router->add('POST', '/admin/model-agency/{id}/review', static fn(Request $request, array $params): Response => $adminModelAgency->review($request, $params));
        $router->add('POST', '/admin/model-agency/{id}/verify', static fn(Request $request, array $params): Response => $adminModelAgency->verify($request, $params));
        $router->add('POST', '/admin/model-agency/{id}/legal-hold', static fn(Request $request, array $params): Response => $adminModelAgency->legalHold($request, $params));
        $router->add('GET', '/admin/model-agency/portfolio', static fn(Request $request): Response => $adminModelPortfolio->index($request));
        $router->add('POST', '/admin/model-agency/portfolio', static fn(Request $request): Response => $adminModelPortfolio->store($request));
        $router->add('GET', '/admin/model-agency/portfolio/{id}/preview', static fn(Request $request,array $params): Response => $adminModelPortfolio->preview($request,$params));
        $router->add('POST', '/admin/model-agency/portfolio/{id}/review', static fn(Request $request,array $params): Response => $adminModelPortfolio->review($request,$params));
        $router->add('POST', '/admin/model-agency/portfolio/{id}/withdraw', static fn(Request $request,array $params): Response => $adminModelPortfolio->withdrawConsent($request,$params));
        $router->add('POST', '/admin/model-agency/portfolio/licences', static fn(Request $request): Response => $adminModelPortfolio->createLicence($request));
        $router->add('POST', '/admin/model-agency/portfolio/licences/{id}/activate', static fn(Request $request,array $params): Response => $adminModelPortfolio->activateLicence($request,$params));
        $router->add('POST', '/admin/model-agency/portfolio/licences/{id}/revoke', static fn(Request $request,array $params): Response => $adminModelPortfolio->revokeLicence($request,$params));
        $router->add('POST', '/admin/model-agency/portfolio/licences/{id}/renew', static fn(Request $request,array $params): Response => $adminModelPortfolio->renewLicence($request,$params));
        $router->add('GET', '/admin/model-agency/settlements', static fn(Request $request): Response => $adminModelSettlements->index($request));
        $router->add('POST', '/admin/model-agency/settlements/assignments/{id}/expenses', static fn(Request $request,array $params): Response => $adminModelSettlements->addExpense($request,$params));
        $router->add('POST', '/admin/model-agency/settlements/assignments/{id}/draft', static fn(Request $request,array $params): Response => $adminModelSettlements->createDraft($request,$params));
        $router->add('POST', '/admin/model-agency/settlements/expenses/{id}/review', static fn(Request $request,array $params): Response => $adminModelSettlements->reviewExpense($request,$params));
        foreach (['approve','payment','reverse','dispute'] as $settlementAction) {
            $router->add('POST', '/admin/model-agency/settlements/{id}/'.$settlementAction,
                static fn(Request $request,array $params): Response => match($settlementAction) {
                    'approve'=>$adminModelSettlements->approve($request,$params),
                    'payment'=>$adminModelSettlements->recordPayment($request,$params),
                    'reverse'=>$adminModelSettlements->reverse($request,$params),
                    'dispute'=>$adminModelSettlements->dispute($request,$params),
                });
        }
        $router->add('GET', '/admin/model-agency/assignments', static fn(Request $request): Response => $adminModelAssignments->index($request));
        $router->add('POST', '/admin/model-agency/assignments', static fn(Request $request): Response => $adminModelAssignments->create($request));
        foreach (['offer','executionEvidence','confirm','start','complete','cancel','dispute'] as $assignmentAction) {
            $router->add('POST', '/admin/model-agency/assignments/{id}/'.$assignmentAction,
                static fn(Request $request,array $params): Response => $adminModelAssignments->{$assignmentAction}($request,$params));
        }
        $router->add('GET', '/admin/model-agency/distribution', static fn(Request $request): Response => $adminModelClientDistribution->index($request));
        $router->add('POST', '/admin/model-agency/distribution/casting/{id}', static fn(Request $request,array $params): Response => $adminModelClientDistribution->linkCastingCall($request,$params));
        $router->add('POST', '/admin/model-agency/distribution/assignments/{id}', static fn(Request $request,array $params): Response => $adminModelClientDistribution->linkAssignment($request,$params));
        $router->add('GET', '/admin/model-agency/casting', static fn(Request $request): Response => $adminModelCasting->index($request));
        $router->add('POST', '/admin/model-agency/casting', static fn(Request $request): Response => $adminModelCasting->create($request));
        $router->add('POST', '/admin/model-agency/casting/{id}/publish', static fn(Request $request,array $params): Response => $adminModelCasting->publish($request,$params));
        $router->add('POST', '/admin/model-agency/casting/{id}/close', static fn(Request $request,array $params): Response => $adminModelCasting->close($request,$params));
        $router->add('POST', '/admin/model-agency/casting/{id}/cancel', static fn(Request $request,array $params): Response => $adminModelCasting->cancel($request,$params));
        $router->add('POST', '/admin/model-agency/casting/{id}/submissions', static fn(Request $request,array $params): Response => $adminModelCasting->submit($request,$params));
        $router->add('POST', '/admin/model-agency/casting/submissions/{id}/decision', static fn(Request $request,array $params): Response => $adminModelCasting->decide($request,$params));
        $router->add('POST', '/admin/model-agency/casting/submissions/{id}/withdraw', static fn(Request $request,array $params): Response => $adminModelCasting->withdraw($request,$params));
        $router->add('GET', '/admin/markets', static fn(Request $request): Response => $adminMarkets->index($request));
        $router->add('GET', '/admin/globalization', static fn(Request $request): Response => $adminGlobalization->index($request));
        $router->add('GET', '/admin/payment-settings', static fn(Request $request): Response => $adminPaymentSettings->index($request));
        $router->add('POST', '/admin/payment-settings', static fn(Request $request): Response => $adminPaymentSettings->update($request));
        $router->add('GET', '/admin/bookings/settings', static fn(Request $request): Response => $adminBookingSettings->index($request));
        $router->add('POST', '/admin/bookings/settings', static fn(Request $request): Response => $adminBookingSettings->update($request));
        $router->add('GET', '/admin/payment-methods', static fn(Request $request): Response => $adminPaymentMethods->index($request));
        $router->add('POST', '/admin/payment-methods', static fn(Request $request): Response => $adminPaymentMethods->create($request));
        $router->add('POST', '/admin/payment-methods/{id}/review', static fn(Request $request,array $params): Response => $adminPaymentMethods->review($request,$params));
        $router->add('POST', '/admin/payment-methods/{id}/toggle', static fn(Request $request,array $params): Response => $adminPaymentMethods->toggle($request,$params));
        $router->add('POST', '/admin/globalization/defaults', static fn(Request $request): Response => $adminGlobalization->updateDefaults($request));
        $router->add('POST', '/admin/globalization/currencies/{code}/toggle', static fn(Request $request,array $params): Response => $adminGlobalization->toggleCurrency($request,$params));
        $router->add('GET', '/admin/features', static fn(Request $request): Response => $adminFeatures->index($request));
        $router->add('POST', '/admin/features/{key}', static fn(Request $request,array $params): Response => $adminFeatures->update($request,$params));
        $router->add('POST', '/admin/markets/{country_code}/review', static fn(Request $request, array $params): Response => $adminMarkets->review($request, $params));
        $router->add('GET', '/admin/destinations', static fn(Request $request): Response => $adminDestinations->index($request));
        $router->add('POST', '/admin/destinations', static fn(Request $request): Response => $adminDestinations->save($request));
        $router->add('POST', '/admin/destinations/{id}', static fn(Request $request, array $params): Response => $adminDestinations->save($request, $params));
        $router->add('POST', '/admin/destinations/{id}/cover', static fn(Request $request,array $params): Response => $adminDestinations->uploadCover($request,$params));
        $router->add('POST', '/admin/destination-covers/{id}/review', static fn(Request $request,array $params): Response => $adminDestinations->reviewCover($request,$params));
        $router->add('POST', '/admin/destination-covers/{id}/withdraw', static fn(Request $request,array $params): Response => $adminDestinations->withdrawCover($request,$params));
        $router->add('GET', '/admin/companions', static fn(Request $request): Response => $adminCompanions->index($request));
        $router->add('POST', '/admin/companions/{id}/publish', static fn(Request $request, array $params): Response => $adminCompanions->publish($request, $params));
        $router->add('GET', '/admin/safeguarding/reports', static fn(Request $request): Response => $safeguardingController->reportForm($request));
        $router->add('POST', '/admin/safeguarding/reports', static fn(Request $request): Response => $safeguardingController->report($request));
        $router->add('GET', '/admin/safeguarding/cases', static fn(Request $request): Response => $safeguardingController->assigned($request));
        $router->add('GET', '/admin/safeguarding/cases/{id}', static fn(Request $request,array $params): Response => $safeguardingController->show($request,$params));
        $router->add('POST', '/admin/safeguarding/cases/{id}/transition', static fn(Request $request,array $params): Response => $safeguardingController->transition($request,$params));
        $router->add('GET', '/admin/safeguarding/governance', static fn(Request $request): Response => $safeguardingController->governance($request));
        $router->add('POST', '/admin/safeguarding/governance/backup-policy', static fn(Request $request): Response => $safeguardingController->approveBackupPolicy($request));
        $router->add('POST', '/admin/safeguarding/governance/retention-policy', static fn(Request $request): Response => $safeguardingController->saveRetentionPolicy($request));
        $router->add('POST', '/admin/safeguarding/governance/restore-verification', static fn(Request $request): Response => $safeguardingController->verifyRestore($request));
        $router->add('POST', '/admin/safeguarding/governance/{id}/reassign', static fn(Request $request,array $params): Response => $safeguardingController->reassign($request,$params));
        $router->add('POST', '/admin/safeguarding/governance/{id}/hold', static fn(Request $request,array $params): Response => $safeguardingController->hold($request,$params,false));
        $router->add('POST', '/admin/safeguarding/governance/{id}/release', static fn(Request $request,array $params): Response => $safeguardingController->hold($request,$params,true));
        $router->add('GET', '/admin/clients', static fn(Request $request): Response => $adminClients->index($request));
        $router->add('POST', '/admin/clients/{id}/membership', static fn(Request $request,array $params): Response => $adminClients->assign($request,$params));
        $router->add('POST', '/admin/memberships/{id}/cancel', static fn(Request $request,array $params): Response => $adminClients->cancel($request,$params));
        $router->add('POST', '/admin/memberships/{id}/suspend', static fn(Request $request,array $params): Response => $adminClients->suspend($request,$params));
        $router->add('GET', '/admin/enquiries', static fn(Request $request): Response => $adminEnquiries->index($request));
        $router->add('POST', '/admin/enquiries/{reference}', static fn(Request $request, array $params): Response => $adminEnquiries->update($request, $params));
        $router->add('POST', '/admin/communications/templates', static fn(Request $request): Response => $adminEnquiries->saveResponseTemplate($request));
        $router->add('POST', '/admin/enquiries/{reference}/reply', static fn(Request $request,array $params): Response => $adminEnquiries->reply($request,$params));
        $router->add('POST', '/admin/enquiries/{reference}/assign', static fn(Request $request, array $params): Response => $adminEnquiries->assign($request, $params));
        $router->add('POST', '/admin/enquiries/{reference}/notes', static fn(Request $request, array $params): Response => $adminEnquiries->addNote($request, $params));
        $router->add('POST', '/admin/enquiries/{reference}/reminders', static fn(Request $request, array $params): Response => $adminEnquiries->scheduleReminder($request, $params));
        $router->add('POST', '/admin/enquiry-reminders/{reminder}/complete', static fn(Request $request, array $params): Response => $adminEnquiries->completeReminder($request, $params));
        $router->add('GET', '/admin/navigation', static fn(Request $request): Response => $adminNavigation->index($request));
        $router->add('POST', '/admin/navigation', static fn(Request $request, array $params): Response => $adminNavigation->save($request));
        $router->add('POST', '/admin/navigation/{id}', static fn(Request $request, array $params): Response => $adminNavigation->save($request, $params));
        $router->add('GET', '/admin/destination-guides', static fn(Request $request): Response => $adminDestinationGuides->index($request));
        $router->add('GET', '/admin/destination-guides/new', static fn(Request $request): Response => $adminDestinationGuides->create($request));
        $router->add('GET', '/admin/destination-guides/{id}', static fn(Request $request,array $params): Response => $adminDestinationGuides->edit($request,$params));
        $router->add('POST', '/admin/destination-guides', static fn(Request $request): Response => $adminDestinationGuides->save($request));
        $router->add('POST', '/admin/destination-guides/{id}', static fn(Request $request,array $params): Response => $adminDestinationGuides->save($request,$params));
        $router->add('POST', '/admin/destination-guides/{id}/publish', static fn(Request $request,array $params): Response => $adminDestinationGuides->publish($request,$params));
        $router->add('GET', '/admin/testimonials', static fn(Request $request): Response => $adminTestimonials->index($request));
        $router->add('GET', '/admin/testimonials/new', static fn(Request $request): Response => $adminTestimonials->create($request));
        $router->add('GET', '/admin/testimonials/{id}', static fn(Request $request,array $params): Response => $adminTestimonials->edit($request,$params));
        $router->add('POST', '/admin/testimonials', static fn(Request $request): Response => $adminTestimonials->save($request));
        $router->add('POST', '/admin/testimonials/{id}', static fn(Request $request,array $params): Response => $adminTestimonials->save($request,$params));
        $router->add('POST', '/admin/testimonials/{id}/publish', static fn(Request $request,array $params): Response => $adminTestimonials->publish($request,$params));
        $router->add('GET', '/admin/faqs', static fn(Request $request): Response => $adminFaqs->index($request));
        $router->add('GET', '/admin/faqs/new', static fn(Request $request): Response => $adminFaqs->create($request));
        $router->add('GET', '/admin/faqs/{id}', static fn(Request $request,array $params): Response => $adminFaqs->edit($request,$params));
        $router->add('POST', '/admin/faqs', static fn(Request $request): Response => $adminFaqs->save($request));
        $router->add('POST', '/admin/faqs/{id}', static fn(Request $request,array $params): Response => $adminFaqs->save($request,$params));
        $router->add('POST', '/admin/faqs/{id}/publish', static fn(Request $request,array $params): Response => $adminFaqs->publish($request,$params));
        $router->add('GET', '/admin/content', static fn(Request $request): Response => $adminContent->index($request));
        $router->add('GET', '/admin/content/new', static fn(Request $request): Response => $adminContent->create($request));
        $router->add('POST', '/admin/content', static fn(Request $request, array $params): Response => $adminContent->save($request));
        $router->add('GET', '/admin/content/{id}', static fn(Request $request, array $params): Response => $adminContent->edit($request, $params));
        $router->add('POST', '/admin/content/{id}', static fn(Request $request, array $params): Response => $adminContent->save($request, $params));
        $router->add('POST', '/admin/content/{id}/publish', static fn(Request $request, array $params): Response => $adminContent->publish($request, $params));
        $router->add('POST', '/admin/content/{id}/legal-review', static fn(Request $request, array $params): Response => $adminContent->reviewLegalPolicy($request, $params));

        return new class($router) {
            public function __construct(private Router $router) {}
            public function handle(Request $request): Response { return $this->router->dispatch($request); }
        };
    }
}
