<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Platform;

use Axitrace\OpenCart\Core\Adapter\ClockInterface;
use Axitrace\OpenCart\Core\Adapter\DbGatewayInterface;
use Axitrace\OpenCart\Core\Adapter\DnsHostResolver;
use Axitrace\OpenCart\Core\Adapter\NativeEnvironment;
use Axitrace\OpenCart\Core\Adapter\NativeSecureRandom;
use Axitrace\OpenCart\Core\Adapter\ShutdownScheduler;
use Axitrace\OpenCart\Core\Adapter\SystemClock;
use Axitrace\OpenCart\Core\Admin\DeliveryLog;
use Axitrace\OpenCart\Core\Admin\HealthPanel;
use Axitrace\OpenCart\Core\Admin\SettingsValidator;
use Axitrace\OpenCart\Core\Config\DeliveryHealth;
use Axitrace\OpenCart\Core\Config\EndpointResolver;
use Axitrace\OpenCart\Core\Config\ExtensionConfig;
use Axitrace\OpenCart\Core\Config\FailureRecorder;
use Axitrace\OpenCart\Core\Config\SecretKeyVault;
use Axitrace\OpenCart\Core\Config\StoreCredentials;
use Axitrace\OpenCart\Core\Config\TrackingDomainPolicy;
use Axitrace\OpenCart\Core\Consent\ConsentGate;
use Axitrace\OpenCart\Core\Cost\CostFormRenderer;
use Axitrace\OpenCart\Core\Cost\ProductCostRepository;
use Axitrace\OpenCart\Core\Cost\UnitCostResolver;
use Axitrace\OpenCart\Core\Domain\DomainProof;
use Axitrace\OpenCart\Core\Domain\StoreDomainClaimer;
use Axitrace\OpenCart\Core\Domain\StoreDomainClaimTrigger;
use Axitrace\OpenCart\Core\Exclusion\CustomerGroupExclusion;
use Axitrace\OpenCart\Core\Http\CurlTransport;
use Axitrace\OpenCart\Core\Http\IngestionClient;
use Axitrace\OpenCart\Core\Install\SchemaInstaller;
use Axitrace\OpenCart\Core\Install\StateStore;
use Axitrace\OpenCart\Core\Install\Uninstaller;
use Axitrace\OpenCart\Core\Normalizer\ClickIdReader;
use Axitrace\OpenCart\Core\Normalizer\OrderEventNormalizer;
use Axitrace\OpenCart\Core\Normalizer\PlatformInfo;
use Axitrace\OpenCart\Core\Normalizer\RefundEventNormalizer;
use Axitrace\OpenCart\Core\Purchase\BrowserPurchase;
use Axitrace\OpenCart\Core\Purchase\OrderRowMapper;
use Axitrace\OpenCart\Core\Purchase\OrderRowRepository;
use Axitrace\OpenCart\Core\Purchase\PurchaseEligibility;
use Axitrace\OpenCart\Core\Purchase\PurchaseLedger;
use Axitrace\OpenCart\Core\Purchase\PurchaseSender;
use Axitrace\OpenCart\Core\Purchase\PurchaseService;
use Axitrace\OpenCart\Core\Purchase\PurchaseStatuses;
use Axitrace\OpenCart\Core\Refund\RefundLedger;
use Axitrace\OpenCart\Core\Refund\RefundSender;
use Axitrace\OpenCart\Core\Refund\RefundService;
use Axitrace\OpenCart\Core\Retry\CronResponder;
use Axitrace\OpenCart\Core\Retry\FailedEventQueue;
use Axitrace\OpenCart\Core\Retry\LazyTrigger;
use Axitrace\OpenCart\Core\Retry\RetryLock;
use Axitrace\OpenCart\Core\Retry\RetryRunner;
use Axitrace\OpenCart\Core\Snapshot\SnapshotBuilder;
use Axitrace\OpenCart\Core\Snapshot\SnapshotWriter;
use Axitrace\OpenCart\Core\Storefront\HeaderRenderer;
use Axitrace\OpenCart\Core\Storefront\Outbox;
use Axitrace\OpenCart\Core\Storefront\OutboxEventFactory;
use Axitrace\OpenCart\Core\Storefront\PageContextBuilder;
use Axitrace\OpenCart\Core\Storefront\SearchResults;
use Axitrace\OpenCart\Core\Storefront\StatusResponder;
use Axitrace\OpenCart\Core\Version;

/**
 * The object graph of one request, built lazily from OpenCart's registry. The only place that
 * wires core classes to OpenCart objects; controllers ask it for what they need.
 */
final class Services
{
    /** @var object OpenCart registry (get()) */
    private $registry;

    private bool $openCart4;

    private string $storageDir;

    /** @var list<string> */
    private array $catalogUrls;

    private string $ocVersion;

    /** @var array<string, object> */
    private array $instances = [];

    /** @var list<int>|null */
    private ?array $refundedReturnActionIds = null;

    /** @var array<string, true> */
    private array $done = [];

    /**
     * @param object       $registry    OpenCart's registry
     * @param list<string> $catalogUrls store 0's catalog URLs
     */
    public function __construct($registry, bool $openCart4, string $storageDir, array $catalogUrls, string $ocVersion)
    {
        $this->registry = $registry;
        $this->openCart4 = $openCart4;
        $this->storageDir = rtrim($storageDir, '/');
        $this->catalogUrls = array_values(array_filter($catalogUrls, static function (string $url): bool {
            return $url !== '';
        }));
        $this->ocVersion = $ocVersion;
    }

    /**
     * True the first time it is asked for `$what` in this request (the object graph lives for one
     * request), false afterwards: work two event handlers could both do runs once.
     */
    public function firstTime(string $what): bool
    {
        if (isset($this->done[$what])) {
            return false;
        }
        $this->done[$what] = true;

        return true;
    }

    public function isOpenCart4(): bool
    {
        return $this->openCart4;
    }

    /**
     * @return mixed an OpenCart registry object (db, config, session, request, ...)
     */
    public function oc(string $name)
    {
        return $this->registry->get($name);
    }

    public function db(): DbGatewayInterface
    {
        return $this->shared('db', function (): DbGatewayInterface {
            return new OcDb($this->oc('db'), DB_PREFIX);
        });
    }

    public function settings(): OcSettings
    {
        return $this->shared('settings', function (): OcSettings {
            return new OcSettings($this->db());
        });
    }

    public function clock(): ClockInterface
    {
        return $this->shared('clock', static function (): ClockInterface {
            return new SystemClock();
        });
    }

    public function config(): ExtensionConfig
    {
        return $this->shared('config', function (): ExtensionConfig {
            return new ExtensionConfig($this->settings(), $this->openCart4, function (): array {
                return $this->refundedReturnActionIds();
            });
        });
    }

    public function logger(): OcLogger
    {
        return $this->shared('logger', function (): OcLogger {
            return new OcLogger($this->oc('log'), $this->config()->isDebug($this->storeId()));
        });
    }

    public function state(): StateStore
    {
        return $this->shared('state', function (): StateStore {
            return new StateStore($this->db(), $this->clock());
        });
    }

    public function failures(): FailureRecorder
    {
        return $this->shared('failures', function (): FailureRecorder {
            return new FailureRecorder($this->state(), $this->logger(), $this->clock());
        });
    }

    public function vault(): SecretKeyVault
    {
        return $this->shared('vault', function (): SecretKeyVault {
            return new SecretKeyVault($this->storageDir . '/axitrace', $this->failures(), new NativeSecureRandom());
        });
    }

    public function endpointResolver(): EndpointResolver
    {
        return $this->shared('endpoints', function (): EndpointResolver {
            return new EndpointResolver(new NativeEnvironment(), $this->domainPolicy());
        });
    }

    public function domainPolicy(): TrackingDomainPolicy
    {
        return $this->shared('policy', static function (): TrackingDomainPolicy {
            return new TrackingDomainPolicy(new DnsHostResolver());
        });
    }

    public function credentials(): StoreCredentials
    {
        return $this->shared('credentials', function (): StoreCredentials {
            return new StoreCredentials($this->config(), $this->vault(), $this->endpointResolver());
        });
    }

    public function transport(): CurlTransport
    {
        return $this->shared('transport', static function (): CurlTransport {
            return new CurlTransport('AxiTrace-OpenCart/' . Version::EXTENSION);
        });
    }

    public function health(): DeliveryHealth
    {
        return $this->shared('health', function (): DeliveryHealth {
            return new DeliveryHealth($this->state(), $this->clock());
        });
    }

    public function platformInfo(): PlatformInfo
    {
        return new PlatformInfo(Version::EXTENSION, $this->ocVersion, PHP_VERSION);
    }

    public function orderReader(): OcOrderReader
    {
        return $this->shared('orders', function (): OcOrderReader {
            return new OcOrderReader($this->db(), new OrderRowMapper(), $this->timezone());
        });
    }

    public function rows(): OrderRowRepository
    {
        return $this->shared('rows', function (): OrderRowRepository {
            return new OrderRowRepository($this->db());
        });
    }

    public function queue(): FailedEventQueue
    {
        return $this->shared('queue', function (): FailedEventQueue {
            return new FailedEventQueue($this->db(), $this->state());
        });
    }

    public function costs(): ProductCostRepository
    {
        return $this->shared('costs', function (): ProductCostRepository {
            return new ProductCostRepository($this->db());
        });
    }

    public function exclusion(): CustomerGroupExclusion
    {
        return $this->shared('exclusion', function (): CustomerGroupExclusion {
            return new CustomerGroupExclusion($this->config());
        });
    }

    public function statuses(): PurchaseStatuses
    {
        return $this->shared('statuses', function (): PurchaseStatuses {
            return new PurchaseStatuses($this->config(), $this->settings());
        });
    }

    public function normalizer(): OrderEventNormalizer
    {
        return $this->shared('normalizer', function (): OrderEventNormalizer {
            return new OrderEventNormalizer($this->platformInfo(), $this->clock(), new UnitCostResolver(), $this->logger());
        });
    }

    public function purchaseSender(): PurchaseSender
    {
        return $this->shared('purchaseSender', function (): PurchaseSender {
            return new PurchaseSender(new IngestionClient($this->transport()), $this->credentials(), $this->failures(), $this->health());
        });
    }

    public function refundSender(): RefundSender
    {
        return $this->shared('refundSender', function (): RefundSender {
            return new RefundSender(new IngestionClient($this->transport()), $this->credentials(), $this->failures(), $this->health());
        });
    }

    public function refunds(): RefundService
    {
        return $this->shared('refunds', function (): RefundService {
            return new RefundService(
                $this->config(),
                $this->credentials(),
                $this->rows(),
                $this->orderReader(),
                new RefundEventNormalizer(),
                new RefundLedger($this->db()),
                $this->refundSender(),
                $this->queue(),
                $this->failures(),
                $this->logger(),
                $this->clock()
            );
        });
    }

    public function purchases(): PurchaseService
    {
        return $this->shared('purchases', function (): PurchaseService {
            return new PurchaseService(
                $this->config(),
                $this->orderReader(),
                $this->rows(),
                new PurchaseEligibility(),
                $this->statuses(),
                new PurchaseLedger($this->db()),
                $this->exclusion(),
                new ConsentGate(),
                $this->normalizer(),
                $this->costs(),
                $this->purchaseSender(),
                $this->refunds(),
                $this->queue(),
                $this->failures(),
                $this->logger(),
                $this->clock()
            );
        });
    }

    public function browserPurchase(): BrowserPurchase
    {
        return new BrowserPurchase($this->config(), $this->orderReader(), $this->rows(), new PurchaseEligibility(), $this->statuses(), $this->exclusion(), $this->normalizer());
    }

    public function snapshots(): SnapshotWriter
    {
        return $this->shared('snapshots', function (): SnapshotWriter {
            return new SnapshotWriter($this->config(), $this->rows(), new SnapshotBuilder(new ClickIdReader(), new ConsentGate()), $this->failures(), $this->logger(), $this->clock());
        });
    }

    public function scheduler(): ShutdownScheduler
    {
        return $this->shared('scheduler', static function (): ShutdownScheduler {
            return new ShutdownScheduler();
        });
    }

    public function lazyTrigger(): LazyTrigger
    {
        return $this->shared('lazy', function (): LazyTrigger {
            $runner = new RetryRunner($this->queue(), $this->purchaseSender(), $this->refundSender(), new PurchaseLedger($this->db()), new RefundLedger($this->db()), $this->rows(), $this->failures(), $this->logger(), $this->clock());

            return new LazyTrigger($this->queue(), new RetryLock($this->db(), $this->state()), $runner, $this->scheduler(), $this->failures(), $this->logger(), $this->clock());
        });
    }

    public function cron(): CronResponder
    {
        return new CronResponder($this->lazyTrigger(), $this->state());
    }

    public function storeHosts(): OcStoreHosts
    {
        return $this->shared('hosts', function (): OcStoreHosts {
            return new OcStoreHosts($this->db(), $this->catalogUrls);
        });
    }

    public function claimer(): StoreDomainClaimer
    {
        return $this->shared('claimer', function (): StoreDomainClaimer {
            return new StoreDomainClaimer($this->storeHosts(), $this->credentials(), $this->state(), $this->transport(), $this->failures(), $this->clock());
        });
    }

    public function claimTrigger(): StoreDomainClaimTrigger
    {
        return new StoreDomainClaimTrigger($this->state(), $this->claimer(), $this->scheduler(), $this->clock());
    }

    public function proof(): DomainProof
    {
        return new DomainProof($this->credentials());
    }

    public function header(): HeaderRenderer
    {
        return new HeaderRenderer($this->config(), $this->endpointResolver());
    }

    public function outbox(): Outbox
    {
        return new Outbox(new OcSession($this->oc('session')), new NativeSecureRandom());
    }

    public function outboxEvents(): OutboxEventFactory
    {
        return new OutboxEventFactory();
    }

    public function pageContext(): PageContextBuilder
    {
        return new PageContextBuilder();
    }

    /** The product search this request shows; null on every page but a search for a typed phrase. */
    public function searchResults(): ?SearchResults
    {
        $request = new OcRequest($this->oc('request'));
        $term = SearchResults::typedTerm($request->get('search'));
        if ($term === '' || PageContextBuilder::pageType($request->route()) !== 'search') {
            return null;
        }

        return $this->shared('search', static function () use ($request, $term): SearchResults {
            $category = $request->get('category_id');

            return new SearchResults($term, is_scalar($category) ? (int) $category : 0);
        });
    }

    public function status(): StatusResponder
    {
        return new StatusResponder($this->config(), $this->exclusion());
    }

    public function schema(): SchemaInstaller
    {
        return new SchemaInstaller($this->db(), $this->state(), new NativeSecureRandom(), null, function (): void {
            (new EventRegistrar($this->db(), $this->openCart4))->registerMissing();
        });
    }

    public function schemaUpgrade(): \Axitrace\OpenCart\Core\Install\SchemaUpgrade
    {
        return new \Axitrace\OpenCart\Core\Install\SchemaUpgrade($this->schema(), $this->state(), $this->failures(), $this->clock(), $this->scheduler());
    }

    public function uninstaller(): Uninstaller
    {
        return new Uninstaller($this->schema(), $this->settings(), $this->vault());
    }

    public function validator(): SettingsValidator
    {
        return new SettingsValidator($this->domainPolicy());
    }

    public function healthPanel(): HealthPanel
    {
        return new HealthPanel($this->health(), $this->failures(), $this->queue(), $this->platformInfo(), $this->translator());
    }

    public function deliveryLog(): DeliveryLog
    {
        return new DeliveryLog($this->queue(), $this->lazyTrigger(), $this->translator(), $this->clock());
    }

    public function costForm(): CostFormRenderer
    {
        return new CostFormRenderer($this->translator());
    }

    public function translator(): ArrayTranslator
    {
        return $this->shared('translator', static function (): ArrayTranslator {
            return ArrayTranslator::english();
        });
    }

    /** The store of the current catalog request (`config_store_id`); 0 in the admin. */
    public function storeId(): int
    {
        return (int) $this->oc('config')->get('config_store_id');
    }

    /** The shop's time zone (`config_timezone`, the MySQL session time zone OpenCart sets); PHP's when unset. */
    public function timezone(): string
    {
        $zone = trim((string) $this->oc('config')->get('config_timezone'));

        return $zone !== '' ? $zone : date_default_timezone_get();
    }

    /** The catalog URL of the current store, with a trailing slash. */
    public function catalogUrl(): string
    {
        $config = $this->oc('config');
        $request = $this->oc('request');
        $https = isset($request->server['HTTPS']) && $request->server['HTTPS'] && strtolower((string) $request->server['HTTPS']) !== 'off';
        $url = (string) ($https && $config->get('config_ssl') ? $config->get('config_ssl') : $config->get('config_url'));
        if ($url === '') {
            $url = $this->catalogUrls[0] ?? '/';
        }

        return rtrim($url, '/') . '/';
    }

    /**
     * The ids of the return action named "Refunded" (1 on OpenCart 3 and 4.0.2.x, 4 on 4.1.x; T1
     * deviation 1): the default "Partial refunds from Returns" list.
     *
     * @return list<int>
     */
    public function refundedReturnActionIds(): array
    {
        if ($this->refundedReturnActionIds !== null) {
            return $this->refundedReturnActionIds;
        }
        $ids = [];
        foreach ($this->db()->select(sprintf("SELECT DISTINCT `return_action_id` FROM `%sreturn_action` WHERE `name` = 'Refunded'", DB_PREFIX)) as $row) {
            $ids[] = (int) $row['return_action_id'];
        }

        $this->refundedReturnActionIds = $ids !== [] ? $ids : ExtensionConfig::DEFAULT_RETURN_ACTION_IDS;

        return $this->refundedReturnActionIds;
    }

    /**
     * @template T of object
     *
     * @param callable(): T $factory
     *
     * @return T
     */
    private function shared(string $name, callable $factory)
    {
        if (!isset($this->instances[$name])) {
            $this->instances[$name] = $factory();
        }

        /** @var T */
        return $this->instances[$name];
    }
}
