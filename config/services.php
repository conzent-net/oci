<?php

/**
 * OCI Dependency Injection Definitions
 *
 * Uses PHP-DI 7 definition format.
 * The container auto-wires most classes; only define here what needs
 * explicit configuration (interfaces → implementations, scalar config, factories).
 *
 * @see https://php-di.org/doc/php-definitions.html
 */

declare(strict_types=1);

use Doctrine\DBAL\Configuration as DbalConfig;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Monolog\Logger;
use Predis\Client as RedisClient;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use OCI\Module\ModuleRegistry;
use Twig\Environment as TwigEnvironment;
use Twig\Loader\FilesystemLoader;

use function DI\autowire;
use function DI\get;
use function DI\value;

return [

    // ── Configuration values ────────────────────────────────
    'config.base_url' => $_ENV['APP_URL'] ?? 'http://localhost:8100',
    'config.monetization_model' => $_ENV['MONETIZATION_MODEL'] ?? 'saas',

    // ── Database (Doctrine DBAL) ────────────────────────────
    Connection::class => static function (ContainerInterface $c): Connection {
        $dsnParser = new \Doctrine\DBAL\Tools\DsnParser([
            'mysql' => 'pdo_mysql',
            'mariadb' => 'pdo_mysql',
        ]);

        $url = $_ENV['DATABASE_URL'] ?? 'mysql://oci:oci@mariadb:3306/oci?charset=utf8mb4';
        $params = $dsnParser->parse($url);

        $config = new DbalConfig();

        return DriverManager::getConnection($params, $config);
    },

    // ── Redis ───────────────────────────────────────────────
    RedisClient::class => static function (): RedisClient {
        return new RedisClient($_ENV['REDIS_URL'] ?? 'redis://redis:6379');
    },

    // ── Twig ────────────────────────────────────────────────
    TwigEnvironment::class => static function (ContainerInterface $c): TwigEnvironment {
        $basePath = $c->get('config.base_path');
        $debug = $c->get('config.debug');

        $loader = new FilesystemLoader($basePath . '/templates');

        // Register module template namespaces (@ModuleName/template.html.twig)
        $moduleRegistry = $c->get(ModuleRegistry::class);
        foreach ($moduleRegistry->all() as $module) {
            if ($module->templatesPath !== null) {
                $loader->addPath($module->templatesPath, $module->name);
            }
        }

        $twig = new TwigEnvironment($loader, [
            'cache' => $debug ? false : $basePath . '/var/cache/twig',
            'debug' => $debug,
            'strict_variables' => false,
            'auto_reload' => $debug,
        ]);

        // Global variables available in all templates
        $twig->addGlobal('app_env', $c->get('config.environment'));
        $twig->addGlobal('app_debug', $debug);
        $twig->addGlobal('base_url', $c->get('config.base_url'));
        $twig->addGlobal('monetization_model', $c->get('config.monetization_model'));
        $twig->addGlobal('modules', $moduleRegistry);
        $twig->addGlobal('edition', $c->get(\OCI\Shared\Service\EditionService::class));
        $twig->addGlobal('openrouter_enabled', trim($_ENV['OPENROUTER_API_KEY'] ?? '') !== '');
        $twig->addGlobal('chat_service_url', $_ENV['CHAT_SERVICE_URL'] ?? 'https://chat.getconzent.com');
        // CMP/TCF globals (cmp_id, cmp_name, cmp_valid, tcf_enabled) are set
        // by SessionMiddleware after server-side validation against the IAB registry.

        // paid_areas.lacks(current_user, 'feature_key'): the sidebar's "Paid"
        // tag on a menu entry whose area the account's plan leaves out. The
        // plan is read only when a template asks.
        $twig->addGlobal('paid_areas', $c->get(\OCI\Monetization\Service\PaidAreas::class));

        if ($debug) {
            $twig->addExtension(new \Twig\Extension\DebugExtension());
        }

        return $twig;
    },

    // ── Logger ──────────────────────────────────────────────
    // LoggerInterface is set by Application::boot() — this is a fallback
    LoggerInterface::class => static function (): LoggerInterface {
        return new Logger('oci');
    },

    // ── AI client ───────────────────────────────────────────
    // Core default is a no-op; the Cloud Edition's Blog module overrides this
    // binding with the OpenRouter-backed client. Keeps core-domain services
    // (Banner/Cookie/Scanning) free of any cloud-module dependency.
    OCI\Infrastructure\Ai\AiClientInterface::class => autowire(OCI\Infrastructure\Ai\NullAiClient::class),
    // Google results for a cookie the AI lookup could not place; needs
    // DATAFORSEO_LOGIN and DATAFORSEO_PASSWORD, and stays silent without them.
    OCI\Cookie\Service\CookieEvidenceProviderInterface::class => autowire(OCI\Cookie\Service\SerpCookieEvidence::class),

    // Replay dedupe for the banner's offline event queue
    OCI\Infrastructure\Ingest\ClientEventLedgerInterface::class => autowire(OCI\Infrastructure\Ingest\ClientEventLedger::class),

    // ── Repository bindings ─────────────────────────────────
    OCI\Identity\Repository\UserRepositoryInterface::class => autowire(OCI\Identity\Repository\UserRepository::class),
    OCI\Site\Repository\SiteRepositoryInterface::class => autowire(OCI\Site\Repository\SiteRepository::class),
    OCI\Site\Repository\PageviewRepositoryInterface::class => autowire(OCI\Site\Repository\PageviewRepository::class),
    OCI\Site\Repository\SiteConfigRepositoryInterface::class => autowire(OCI\Site\Repository\SiteConfigRepository::class),
    OCI\Site\Repository\LanguageRepositoryInterface::class => autowire(OCI\Site\Repository\LanguageRepository::class),
    OCI\Consent\Repository\ConsentRepositoryInterface::class => autowire(OCI\Consent\Repository\ConsentRepository::class),
    OCI\Policy\Repository\PolicyRepositoryInterface::class => autowire(OCI\Policy\Repository\PolicyRepository::class),
    OCI\Scanning\Repository\ScanRepositoryInterface::class => autowire(OCI\Scanning\Repository\ScanRepository::class),
    OCI\Scanning\Repository\BeaconClassificationRepositoryInterface::class => autowire(OCI\Scanning\Repository\BeaconClassificationRepository::class),
    OCI\Scanning\Repository\BeaconReclassRequestRepositoryInterface::class => autowire(OCI\Scanning\Repository\BeaconReclassRequestRepository::class),
    OCI\Agency\Repository\AgencyRepositoryInterface::class => autowire(OCI\Agency\Repository\AgencyRepository::class),
    OCI\Agency\Repository\AgencyScopeRepositoryInterface::class => autowire(OCI\Agency\Repository\AgencyScopeRepository::class),
    OCI\Agency\Repository\AgencyApplicationRepositoryInterface::class => autowire(OCI\Agency\Repository\AgencyApplicationRepository::class),
    OCI\Agency\Repository\SettingTemplateRepositoryInterface::class => autowire(OCI\Agency\Repository\SettingTemplateRepository::class),
    OCI\Agency\Repository\SiteHealthRepositoryInterface::class => autowire(OCI\Agency\Repository\SiteHealthRepository::class),
    OCI\Agency\Repository\IssueStateRepositoryInterface::class => autowire(OCI\Agency\Repository\IssueStateRepository::class),
    OCI\Agency\Repository\AgencyUsageRepositoryInterface::class => autowire(OCI\Agency\Repository\AgencyUsageRepository::class),

    // Redis is passed explicitly rather than autowired: the overview must still
    // render when the cache is unavailable, and a nullable constructor arg that
    // PHP-DI cannot satisfy would silently become null anyway. Being explicit
    // makes "no cache" a deliberate state rather than an accident.
    OCI\Agency\Service\AgencyHealthCache::class => static function (ContainerInterface $c): OCI\Agency\Service\AgencyHealthCache {
        return new OCI\Agency\Service\AgencyHealthCache(
            $c->get(Psr\Log\LoggerInterface::class),
            $c->get(Predis\Client::class),
        );
    },
    OCI\Agency\Service\ComplianceOverviewService::class => static function (ContainerInterface $c): OCI\Agency\Service\ComplianceOverviewService {
        return new OCI\Agency\Service\ComplianceOverviewService(
            $c->get(OCI\Agency\Repository\SiteHealthRepositoryInterface::class),
            $c->get(OCI\Agency\Service\SiteHealthScorer::class),
            $c->get(OCI\Agency\Service\IssueDeriver::class),
            $c->get(OCI\Agency\Repository\IssueStateRepositoryInterface::class),
            $c->get(OCI\Agency\Service\AgencyHealthCache::class),
            $c->get(Psr\Log\LoggerInterface::class),
        );
    },

    // Background script regeneration. Drained by bin/oci queue:work (a
    // time-boxed bite per tick) and by bin/oci queue:work-scripts (dedicated).
    OCI\Banner\Service\ScriptRegenerationJobService::class => static function (ContainerInterface $c): OCI\Banner\Service\ScriptRegenerationJobService {
        return new OCI\Banner\Service\ScriptRegenerationJobService(
            $c->get(Predis\Client::class),
            $c->get(OCI\Banner\Service\ScriptGenerationService::class),
            $c->get(Psr\Log\LoggerInterface::class),
        );
    },
    // Billing resolves the queue through this interface at call time, which is
    // what keeps "subscription changed, rebuild the bundle" from becoming a
    // construction-time cycle through the generator.
    OCI\Banner\Service\SiteScriptQueueInterface::class => static function (ContainerInterface $c): OCI\Banner\Service\SiteScriptQueueInterface {
        return $c->get(OCI\Banner\Service\ScriptRegenerationJobService::class);
    },
    // Without the load order check. The Diagnostics module (Cloud Edition)
    // overrides this entry and adds it.
    OCI\Dashboard\Controller\ScriptCheckHandler::class => autowire(OCI\Dashboard\Controller\ScriptCheckHandler::class),
    OCI\Shared\Repository\PlanRepositoryInterface::class => class_exists(OCI\Monetization\Repository\PlanRepository::class)
        ? autowire(OCI\Monetization\Repository\PlanRepository::class)
        : autowire(OCI\Shared\Repository\NullPlanRepository::class),
    OCI\Banner\Repository\BannerRepositoryInterface::class => autowire(OCI\Banner\Repository\BannerRepository::class),
    OCI\Banner\Service\LayoutService::class => static function (ContainerInterface $c): OCI\Banner\Service\LayoutService {
        return new OCI\Banner\Service\LayoutService(
            $c->get(Doctrine\DBAL\Connection::class),
            $c->get('config.base_path') . '/resources',
        );
    },
    // Backup heartbeat monitor: scalar basePath needs explicit wiring.
    OCI\Admin\Service\BackupFreshnessService::class => static function (ContainerInterface $c): OCI\Admin\Service\BackupFreshnessService {
        return new OCI\Admin\Service\BackupFreshnessService(
            $c->get(Doctrine\DBAL\Connection::class),
            $c->get(OCI\Admin\Repository\BackupRepositoryInterface::class),
            $c->get(OCI\Identity\Service\MailerService::class),
            $c->get(Psr\Log\LoggerInterface::class),
            $c->get('config.base_path'),
            gaps: $c->get(OCI\Infrastructure\Alert\GapWebhook::class),
        );
    },

    // ── Operator alerts ─────────────────────────────────
    // Posts to the operator's gap list; silent when GAPS_WEBHOOK_URL/TOKEN are empty.
    OCI\Infrastructure\Alert\GapWebhook::class => static function (ContainerInterface $c): OCI\Infrastructure\Alert\GapWebhook {
        return new OCI\Infrastructure\Alert\GapWebhook(
            $c->get(Psr\Log\LoggerInterface::class),
            $c->get(RedisClient::class),
        );
    },
    OCI\Admin\Service\KeyHealthService::class => static function (ContainerInterface $c): OCI\Admin\Service\KeyHealthService {
        return new OCI\Admin\Service\KeyHealthService(
            $c->get(OCI\Infrastructure\Alert\GapWebhook::class),
            $c->get(Psr\Log\LoggerInterface::class),
            $c->get(RedisClient::class),
            $c->get(OCI\Identity\Service\MailerService::class),
        );
    },
    // Autowiring leaves an optional parameter at its default, so the services
    // that report to the gap list get the webhook by name.
    OCI\Banner\Service\CachePurgeService::class => autowire()->constructorParameter('gaps', get(OCI\Infrastructure\Alert\GapWebhook::class)),
    OCI\Scanning\Service\ServerHealthService::class => autowire()
        ->constructorParameter('gaps', get(OCI\Infrastructure\Alert\GapWebhook::class))
        ->constructorParameter('modules', get(OCI\Module\ModuleRegistry::class)),

    // ── In-app backup ───────────────────────────────────
    OCI\Admin\Repository\BackupRepositoryInterface::class => autowire(OCI\Admin\Repository\BackupRepository::class),

    // Destinations are assembled explicitly rather than autowired so the set
    // is visible in one place and a misconfigured one simply reports itself
    // as unconfigured instead of breaking container compilation.
    OCI\Admin\Service\BackupDestinationService::class => static function (ContainerInterface $c): OCI\Admin\Service\BackupDestinationService {
        $backupDir = $c->get(OCI\Admin\Service\BackupService::class)->backupDir();

        $cfg = $c->get(OCI\Admin\Service\BackupDestinationConfig::class);
        $cipher = $c->get(OCI\Admin\Service\ConfigSecretCipher::class);
        $log = $c->get(LoggerInterface::class);

        // A closure, not a list. Destination settings are edited at runtime, and
        // the worker that ships backups is a long-running process — building
        // these once at boot meant it never saw a destination configured after
        // it started, and silently shipped nowhere.
        return new OCI\Admin\Service\BackupDestinationService(
            static fn (): array => [
                new OCI\Admin\Service\BackupDestination\LocalDestination($backupDir),
                new OCI\Admin\Service\BackupDestination\SftpDestination($cfg->raw('sftp'), $cipher, $log),
                new OCI\Admin\Service\BackupDestination\S3Destination($cfg->raw('s3'), $cipher, $log),
            ],
            $c->get(OCI\Admin\Repository\BackupRepositoryInterface::class),
            $c->get(LoggerInterface::class),
            // Caches the storage listing. Verifying where an archive actually
            // lives means real SFTP/S3 round-trips, and the page that needs the
            // answer is a GET.
            $c->get(RedisClient::class),
        );
    },

    OCI\Admin\Service\BackupRetentionService::class => autowire(OCI\Admin\Service\BackupRetentionService::class),

    // Public cookie database pages: static files under public/cookie, so the
    // scalar basePath is wired by hand.
    OCI\Cookie\Service\CookiePageShell::class => static function (ContainerInterface $c): OCI\Cookie\Service\CookiePageShell {
        return new OCI\Cookie\Service\CookiePageShell($c->get(LoggerInterface::class), (string) $c->get('config.base_path'));
    },
    OCI\Cookie\Service\CookiePageGenerator::class => static function (ContainerInterface $c): OCI\Cookie\Service\CookiePageGenerator {
        // The price the call to action quotes comes from the one price table.
        // The self-hosted export drops PriceTableService, hence the guard.
        $fromMonthly = null;
        if (class_exists(OCI\Monetization\Service\PriceTableService::class)) {
            try {
                $fromMonthly = $c->get(OCI\Monetization\Service\PriceTableService::class)->priceFor('monthly', 1);
            } catch (\Throwable) {
                $fromMonthly = null;
            }
        }

        return new OCI\Cookie\Service\CookiePageGenerator(
            $c->get(Doctrine\DBAL\Connection::class),
            $c->get(TwigEnvironment::class),
            $c->get(OCI\Cookie\Service\CookiePageShell::class),
            $c->get(LoggerInterface::class),
            (string) $c->get('config.base_path'),
            $fromMonthly,
        );
    },
    OCI\Cookie\Service\CookiePagePublisherInterface::class => get(OCI\Cookie\Service\CookiePageGenerator::class),

    OCI\Admin\Service\MaintenanceLockService::class => static function (ContainerInterface $c): OCI\Admin\Service\MaintenanceLockService {
        return new OCI\Admin\Service\MaintenanceLockService((string) $c->get('config.base_path'));
    },

    OCI\Admin\Service\RestoreService::class => static function (ContainerInterface $c): OCI\Admin\Service\RestoreService {
        return new OCI\Admin\Service\RestoreService(
            $c->get(Doctrine\DBAL\Connection::class),
            $c->get(OCI\Admin\Service\ElasticsearchArchiver::class),
            $c->get(LoggerInterface::class),
            (string) $c->get('config.base_path'),
        );
    },

    OCI\Admin\Service\RestoreJobService::class => static function (ContainerInterface $c): OCI\Admin\Service\RestoreJobService {
        return new OCI\Admin\Service\RestoreJobService(
            $c->get(Predis\Client::class),
            $c->get(OCI\Admin\Service\RestoreService::class),
            $c->get(OCI\Admin\Service\BackupService::class),
            $c->get(OCI\Admin\Repository\BackupRepositoryInterface::class),
            $c->get(OCI\Admin\Service\MaintenanceLockService::class),
            $c->get(LoggerInterface::class),
            (string) $c->get('config.base_path'),
        );
    },

    OCI\Admin\Service\BackupJobService::class => static function (ContainerInterface $c): OCI\Admin\Service\BackupJobService {
        return new OCI\Admin\Service\BackupJobService(
            $c->get(Predis\Client::class),
            $c->get(OCI\Admin\Repository\BackupRepositoryInterface::class),
            $c->get(OCI\Admin\Service\BackupService::class),
            $c->get(OCI\Admin\Service\BackupDestinationService::class),
            $c->get(LoggerInterface::class),
        );
    },
    // Explicit factory: scalar base path is not autowired.
    OCI\Admin\Service\BackupService::class => static function (ContainerInterface $c): OCI\Admin\Service\BackupService {
        return new OCI\Admin\Service\BackupService(
            $c->get(Doctrine\DBAL\Connection::class),
            $c->get(OCI\Admin\Repository\BackupRepositoryInterface::class),
            $c->get(OCI\Admin\Service\ElasticsearchArchiver::class),
            $c->get(LoggerInterface::class),
            (string) $c->get('config.base_path'),
        );
    },

    // Breaker: the optional $allow/$notify overrides must not be autowired.
    OCI\Identity\Service\SignupSendBreaker::class => static function (ContainerInterface $c): OCI\Identity\Service\SignupSendBreaker {
        return new OCI\Identity\Service\SignupSendBreaker(
            $c->get(OCI\Identity\Service\RateLimiter::class),
            $c->get(OCI\Identity\Service\MailerService::class),
            $c->get(LoggerInterface::class),
        );
    },

    // Plugin claim: the optional $allow override must not be autowired, and the
    // challenge fetcher is an interface so tests hand in a fake.
    OCI\Infrastructure\Http\UrlGuard::class => autowire(OCI\Infrastructure\Http\UrlGuard::class),
    OCI\Infrastructure\Http\ChallengeFetcherInterface::class => autowire(OCI\Infrastructure\Http\CurlChallengeFetcher::class),
    OCI\Site\Service\SiteClaimService::class => static function (ContainerInterface $c): OCI\Site\Service\SiteClaimService {
        return new OCI\Site\Service\SiteClaimService(
            $c->get(OCI\Site\Repository\SiteRepositoryInterface::class),
            $c->get(OCI\Site\Service\DomainNormaliser::class),
            $c->get(OCI\Infrastructure\Http\UrlGuard::class),
            $c->get(OCI\Infrastructure\Http\ChallengeFetcherInterface::class),
            $c->get(OCI\Identity\Service\RateLimiter::class),
            $c->get(OCI\Admin\Service\AuditLogService::class),
            $c->get(LoggerInterface::class),
        );
    },

    // Turnstile: the optional $poster override must not be autowired.
    OCI\Identity\Service\TurnstileVerifier::class => static function (ContainerInterface $c): OCI\Identity\Service\TurnstileVerifier {
        return new OCI\Identity\Service\TurnstileVerifier($c->get(LoggerInterface::class));
    },

    // Public status feed: scalar basePath needs explicit wiring.
    OCI\Admin\Service\StatusReportService::class => static function (ContainerInterface $c): OCI\Admin\Service\StatusReportService {
        return new OCI\Admin\Service\StatusReportService(
            $c->get(Doctrine\DBAL\Connection::class),
            $c->get(Predis\Client::class),
            $c->get(OCI\Scanning\Repository\ScanRepositoryInterface::class),
            $c->get(Psr\Log\LoggerInterface::class),
            $c->get('config.base_path'),
            $c->get(OCI\Admin\Service\StatusHistoryService::class),
        );
    },
    OCI\Admin\Controller\StatusFeedHandler::class => static function (ContainerInterface $c): OCI\Admin\Controller\StatusFeedHandler {
        return new OCI\Admin\Controller\StatusFeedHandler($c->get('config.base_path'));
    },

    // Optional constructor params are NOT filled by plain autowiring — PHP-DI
    // leaves them at their default (null) unless wired explicitly. Without
    // this entry, site creation ran with no script generation, no logger and
    // no first-scan queueing. The Billing module overrides this entry and
    // must carry the same wiring plus subscriptionService.
    OCI\Site\Service\SiteCreationService::class => autowire(OCI\Site\Service\SiteCreationService::class)
        ->constructorParameter('scriptService', get(OCI\Banner\Service\ScriptGenerationService::class))
        ->constructorParameter('logger', get(Psr\Log\LoggerInterface::class))
        ->constructorParameter('scanService', get(OCI\Scanning\Service\ScanService::class))
        ->constructorParameter('frameworkPlan', get(OCI\Site\Service\SiteFrameworkPlan::class)),

    OCI\Cookie\Repository\CookieCategoryRepositoryInterface::class => autowire(OCI\Cookie\Repository\CookieCategoryRepository::class),
    OCI\Cookie\Repository\CookieRepositoryInterface::class => autowire(OCI\Cookie\Repository\CookieRepository::class),
    OCI\Cookie\Repository\CookieReclassRequestRepositoryInterface::class => autowire(OCI\Cookie\Repository\CookieReclassRequestRepository::class),
    OCI\Cookie\Repository\CookieRegisterRepositoryInterface::class => autowire(OCI\Cookie\Repository\CookieRegisterRepository::class),
    OCI\Report\Repository\ReportRepositoryInterface::class => autowire(OCI\Report\Repository\ReportRepository::class),
    OCI\Admin\Repository\AuditLogRepositoryInterface::class => autowire(OCI\Admin\Repository\AuditLogRepository::class),
    OCI\Admin\Repository\InstallEventRepositoryInterface::class => autowire(OCI\Admin\Repository\InstallEventRepository::class),
    OCI\Compliance\Repository\ChecklistRepositoryInterface::class => autowire(OCI\Compliance\Repository\ChecklistRepository::class),
    // PHP-DI leaves an optional parameter null: named here, so the note about
    // Global Privacy Control follows the site's setting. The Billing module
    // has a definition of its own and names it too.
    OCI\Dashboard\Service\ComplianceCheckService::class => autowire(OCI\Dashboard\Service\ComplianceCheckService::class)
        ->constructorParameter('scriptService', get(OCI\Banner\Service\ScriptGenerationService::class)),
    OCI\Compliance\Repository\PrivacyFrameworkRepositoryInterface::class => autowire(OCI\Compliance\Repository\PrivacyFrameworkRepository::class),
    OCI\Compliance\Service\ChecklistService::class => static function (ContainerInterface $c): OCI\Compliance\Service\ChecklistService {
        return new OCI\Compliance\Service\ChecklistService(
            $c->get(OCI\Compliance\Repository\ChecklistRepositoryInterface::class),
            $c->get('config.base_path') . '/config/conzent-compliance-checklists.json',
        );
    },
    OCI\Compliance\Service\PrivacyFrameworkService::class => static function (ContainerInterface $c): OCI\Compliance\Service\PrivacyFrameworkService {
        return new OCI\Compliance\Service\PrivacyFrameworkService(
            $c->get('config.base_path') . '/config/privacy-frameworks.json',
        );
    },
    // ── IAB Global Vendor List updater ──────────────────
    // TCF v2.4 disclosures (standardTexts, Feature illustrations, the renamed
    // Special Feature 2) are pure GVL data, so keeping this list fresh is the
    // primary compliance mechanism. Served statically from public/iab/gvl/.
    OCI\Compliance\Service\GvlHttpClientInterface::class => autowire(OCI\Compliance\Service\StreamGvlHttpClient::class),
    OCI\Compliance\Service\GvlUpdateService::class => static function (ContainerInterface $c): OCI\Compliance\Service\GvlUpdateService {
        return new OCI\Compliance\Service\GvlUpdateService(
            $c->get(LoggerInterface::class),
            $c->get(OCI\Compliance\Service\GvlHttpClientInterface::class),
            $c->get('config.base_path') . '/public/iab/gvl',
        );
    },
    // ── Self-serve account export (queue + status) ──────
    // Explicit factory: scalar base path is not autowired.
    OCI\Identity\Service\AccountExportJobService::class => static function (ContainerInterface $c): OCI\Identity\Service\AccountExportJobService {
        return new OCI\Identity\Service\AccountExportJobService(
            $c->get(Predis\Client::class),
            $c->get(Doctrine\DBAL\Connection::class),
            $c->get(OCI\Identity\Service\AccountExportService::class),
            $c->get(OCI\Admin\Service\AuditLogService::class),
            $c->get(LoggerInterface::class),
            (string) $c->get('config.base_path'),
        );
    },

    // ── Consent-log IP pseudonymization ─────────────────
    // Explicit factory: the DI container does not autowire scalar defaults,
    // and without the key the service silently degrades to truncation.
    OCI\Consent\Service\IpPseudonymizer::class => static function (ContainerInterface $c): OCI\Consent\Service\IpPseudonymizer {
        return new OCI\Consent\Service\IpPseudonymizer(
            trim((string) ($_ENV['CONSENT_IP_KEY'] ?? '')),
            $c->get(LoggerInterface::class),
        );
    },

    // ── GeoIP (files on this server only) ──
    OCI\Infrastructure\GeoIp\GeoIpService::class => static fn (): OCI\Infrastructure\GeoIp\GeoIpService => new OCI\Infrastructure\GeoIp\GeoIpService(),
    // The US state file. Without both MaxMind values nothing is downloaded.
    OCI\Infrastructure\GeoIp\StateFileRefresh::class => static function (ContainerInterface $c): OCI\Infrastructure\GeoIp\StateFileRefresh {
        $account = trim((string) ($_ENV['MAXMIND_ACCOUNT_ID'] ?? ''));
        $key = trim((string) ($_ENV['MAXMIND_LICENSE_KEY'] ?? ''));
        $to = trim((string) ($_ENV['SCANNER_ALERT_EMAIL'] ?? ''));
        $to = $to !== '' ? $to : trim((string) ($_ENV['MAIL_FROM_ADDRESS'] ?? ''));

        return new OCI\Infrastructure\GeoIp\StateFileRefresh(
            (string) $c->get('config.base_path'),
            $account !== '' && $key !== '' ? new OCI\Infrastructure\GeoIp\MaxMindSource($account, $key) : null,
            $c->get(LoggerInterface::class),
            // No address set, no mail: an alert never goes to anyone but the
            // operator of this install.
            $to === '' ? null : static fn (string $subject, string $text): bool => $c->get(OCI\Identity\Service\MailerService::class)
                ->send($to, $subject, '<p>' . htmlspecialchars($text) . '</p>', $text),
            $c->get(OCI\Infrastructure\Alert\GapWebhook::class),
        );
    },

    OCI\Notification\Repository\NotificationReadRepositoryInterface::class => autowire(OCI\Notification\Repository\NotificationReadRepository::class),
    OCI\Identity\Service\EndpointrClient::class => static function (ContainerInterface $c): OCI\Identity\Service\EndpointrClient {
        return new OCI\Identity\Service\EndpointrClient(
            $c->get(LoggerInterface::class),
            $_ENV['ENDPOINTR_API_KEY'] ?? '',
        );
    },

    // The Cloud Edition's HeySender module binds its own implementation over this one.
    OCI\Notification\Service\SubscriberSyncInterface::class => \DI\get(OCI\Notification\Service\SendMailsService::class),

    OCI\Notification\Service\SendMailsService::class => static function (ContainerInterface $c): OCI\Notification\Service\SendMailsService {
        $subscriptionService = null;
        if ($c->has(OCI\Monetization\Service\SubscriptionService::class)) {
            $subscriptionService = $c->get(OCI\Monetization\Service\SubscriptionService::class);
        }
        return new OCI\Notification\Service\SendMailsService(
            $c->get(OCI\Identity\Repository\UserRepositoryInterface::class),
            $c->get(OCI\Shared\Service\EditionService::class),
            $c->get(LoggerInterface::class),
            $_ENV['SENDMAIL_API_URL'] ?? '',
            $_ENV['SENDMAIL_API_KEY'] ?? '',
            $_ENV['SENDMAIL_LIST_ID'] ?? '',
            $subscriptionService,
        );
    },
    OCI\Notification\Service\NotificationService::class => static function (ContainerInterface $c): OCI\Notification\Service\NotificationService {
        return new OCI\Notification\Service\NotificationService(
            $c->get(OCI\Notification\Repository\NotificationReadRepositoryInterface::class),
            $c->get('config.base_path') . '/notifications',
        );
    },

    // ── Legacy database connection (self-service migration) ─
    'legacy.connection' => static function (): ?Connection {
        $url = $_ENV['LEGACY_DATABASE_URL'] ?? '';
        if ($url === '') {
            return null;
        }

        $dsnParser = new \Doctrine\DBAL\Tools\DsnParser([
            'mysql' => 'pdo_mysql',
            'mariadb' => 'pdo_mysql',
        ]);

        return DriverManager::getConnection($dsnParser->parse($url), new DbalConfig());
    },

    // ── Legacy account migration service ─────────────────
    OCI\Identity\Service\LegacyAccountMigrationService::class => static function (ContainerInterface $c): OCI\Identity\Service\LegacyAccountMigrationService {
        return new OCI\Identity\Service\LegacyAccountMigrationService(
            $c->get(Connection::class),
            $c->get('legacy.connection'),
            $c->get(OCI\Identity\Repository\UserRepositoryInterface::class),
            $c->get(OCI\Site\Repository\SiteRepositoryInterface::class),
            $c->get(OCI\Banner\Repository\BannerRepositoryInterface::class),
            $c->get(OCI\Site\Repository\LanguageRepositoryInterface::class),
            $c->get(OCI\Cookie\Repository\CookieCategoryRepositoryInterface::class),
            $c->has(OCI\Banner\Service\ScriptGenerationService::class) ? $c->get(OCI\Banner\Service\ScriptGenerationService::class) : null,
            $c->get(LoggerInterface::class),
        );
    },

    // ── Monetization ──────────────────────────────────────
    // PricingService: core fallback for OCI edition (all features unlimited).
    // The Billing module overrides this with Stripe-aware wiring when loaded.
    // The four built-in compliance templates, as data. Both the single-site
    // apply and the agency template store read this same file, so there is one
    // definition of what "advanced_tcf" means rather than two that drift.
    \OCI\Banner\Service\SettingTemplateService::class => static function (): \OCI\Banner\Service\SettingTemplateService {
        /** @var array<string, array<string, mixed>> $templates */
        $templates = require \dirname(__DIR__) . '/config/banner-templates.php';

        return new \OCI\Banner\Service\SettingTemplateService($templates);
    },

    \OCI\Monetization\Service\PricingService::class => static function (ContainerInterface $c): \OCI\Monetization\Service\PricingService {
        $edition = $c->get(\OCI\Shared\Service\EditionService::class);
        $configDir = \dirname(__DIR__) . '/config';
        $pricingPath = file_exists($configDir . '/pricing.json')
            ? $configDir . '/pricing.json'
            : $configDir . '/pricing.oci.json';

        return new \OCI\Monetization\Service\PricingService(
            pricingJsonPath: $pricingPath,
            stripeMode: $_ENV['STRIPE_MODE'] ?? 'test',
            edition: $edition,
        );
    },

    // The free plan's product events: nothing is recorded without
    // the event table; the Shopify module (cloud) binds the table writer.
    \OCI\Monetization\Service\SiteProductEvents::class => autowire(\OCI\Monetization\Service\NullSiteProductEvents::class),

    // The Shopify store move's Stripe seat change: refused without
    // Stripe billing; the Billing module binds the real one.
    \OCI\Monetization\Service\StripeSeatRelease::class => autowire(\OCI\Monetization\Service\UnavailableStripeSeatRelease::class),

    // ── Monetization (swap via env var) ─────────────────────
    // OCI\Monetization\Service\MonetizationServiceInterface::class => static function (ContainerInterface $c) {
    //     $model = $c->get('config.monetization_model');
    //     return match ($model) {
    //         'oci'    => $c->get(OCI\Monetization\Service\OciMonetizationService::class),
    //         'saas'   => $c->get(OCI\Monetization\Service\SaasMonetizationService::class),
    //         'hybrid' => $c->get(OCI\Monetization\Service\HybridMonetizationService::class),
    //         default  => throw new \InvalidArgumentException("Unknown monetization model: {$model}"),
    //     };
    // },

];
