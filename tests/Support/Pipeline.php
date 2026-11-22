<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Support;

use Axitrace\OpenCart\Core\Config\DeliveryHealth;
use Axitrace\OpenCart\Core\Config\EndpointResolver;
use Axitrace\OpenCart\Core\Config\ExtensionConfig;
use Axitrace\OpenCart\Core\Config\FailureRecorder;
use Axitrace\OpenCart\Core\Config\SecretKeyVault;
use Axitrace\OpenCart\Core\Config\StoreCredentials;
use Axitrace\OpenCart\Core\Config\TrackingDomainPolicy;
use Axitrace\OpenCart\Core\Consent\ConsentGate;
use Axitrace\OpenCart\Core\Cost\ProductCostRepository;
use Axitrace\OpenCart\Core\Cost\UnitCostResolver;
use Axitrace\OpenCart\Core\Exclusion\CustomerGroupExclusion;
use Axitrace\OpenCart\Core\Http\IngestionClient;
use Axitrace\OpenCart\Core\Install\StateStore;
use Axitrace\OpenCart\Core\Normalizer\ClickIdReader;
use Axitrace\OpenCart\Core\Normalizer\OrderEventNormalizer;
use Axitrace\OpenCart\Core\Normalizer\PlatformInfo;
use Axitrace\OpenCart\Core\Normalizer\RefundEventNormalizer;
use Axitrace\OpenCart\Core\Purchase\BrowserPurchase;
use Axitrace\OpenCart\Core\Purchase\OrderRowRepository;
use Axitrace\OpenCart\Core\Purchase\PurchaseEligibility;
use Axitrace\OpenCart\Core\Purchase\PurchaseLedger;
use Axitrace\OpenCart\Core\Purchase\PurchaseSender;
use Axitrace\OpenCart\Core\Purchase\PurchaseService;
use Axitrace\OpenCart\Core\Purchase\PurchaseStatuses;
use Axitrace\OpenCart\Core\Refund\RefundLedger;
use Axitrace\OpenCart\Core\Refund\RefundSender;
use Axitrace\OpenCart\Core\Refund\RefundService;
use Axitrace\OpenCart\Core\Retry\FailedEventQueue;
use Axitrace\OpenCart\Core\Retry\LazyTrigger;
use Axitrace\OpenCart\Core\Retry\RetryLock;
use Axitrace\OpenCart\Core\Retry\RetryRunner;
use Axitrace\OpenCart\Core\Snapshot\SnapshotBuilder;
use Axitrace\OpenCart\Core\Snapshot\SnapshotWriter;

/**
 * The whole server-side pipeline on a real SQL engine (SQLite), the way an adapter's bootstrap
 * wires it, with fakes only at the platform boundary (settings, orders, HTTP, clock).
 */
final class Pipeline
{
    public const PK = 'pk_live_0123456789abcdef0123456789abcdef';
    public const PK_2 = 'pk_live_fedcba9876543210fedcba9876543210';
    public const SK = 'sk_' . 'live_0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
    public const SK_2 = 'sk_' . 'live_1111111111111111111111111111111111111111111111111111111111111111';

    public SqliteDb $db;
    public FixedClock $clock;
    public SpyLogger $logger;
    public InMemoryConfigStore $settings;
    public FakeOrderReader $orders;
    public FakeHttpTransport $http;
    public FakeEnvironment $environment;
    public StateStore $state;
    public FailureRecorder $failures;
    public ExtensionConfig $config;
    public SecretKeyVault $vault;
    public StoreCredentials $credentials;
    public OrderRowRepository $rows;
    public PurchaseLedger $ledger;
    public FailedEventQueue $queue;
    public RefundLedger $refundLedger;
    public ProductCostRepository $costs;
    public PurchaseService $purchases;
    public RefundService $refunds;
    public BrowserPurchase $browserPurchase;
    public SnapshotWriter $snapshots;
    public RetryRunner $runner;
    public LazyTrigger $trigger;
    public FakeScheduler $scheduler;
    public RetryLock $lock;
    public PurchaseSender $purchaseSender;
    public OrderEventNormalizer $normalizer;

    private string $keyDirectory;

    public function __construct(bool $openCart4 = false)
    {
        $this->db = SqliteDb::withSchema();
        $this->clock = new FixedClock();
        $this->logger = new SpyLogger();
        $this->settings = new InMemoryConfigStore();
        $this->settings->core[0] = ['config_processing_status' => ['5', '1', '2', '12', '3'], 'config_complete_status' => ['5', '3']];
        $this->orders = new FakeOrderReader();
        $this->http = new FakeHttpTransport();
        $this->environment = new FakeEnvironment();
        $this->scheduler = new FakeScheduler();

        $this->state = new StateStore($this->db, $this->clock);
        $this->failures = new FailureRecorder($this->state, $this->logger, $this->clock);
        $this->config = new ExtensionConfig($this->settings, $openCart4);
        $this->keyDirectory = sys_get_temp_dir() . '/axitrace-pipeline-' . bin2hex(random_bytes(6));
        $this->vault = new SecretKeyVault($this->keyDirectory, $this->failures, new FixedRandom());
        $this->vault->createKeyFile();
        $this->credentials = new StoreCredentials($this->config, $this->vault, new EndpointResolver($this->environment, new TrackingDomainPolicy(new FakeHostResolver())));
        $health = new DeliveryHealth($this->state, $this->clock);
        $client = new IngestionClient($this->http);

        $this->rows = new OrderRowRepository($this->db);
        $this->ledger = new PurchaseLedger($this->db);
        $this->queue = new FailedEventQueue($this->db, $this->state);
        $this->refundLedger = new RefundLedger($this->db);
        $this->costs = new ProductCostRepository($this->db);
        $this->normalizer = new OrderEventNormalizer(new PlatformInfo('0.1.0', '4.1.0.4', '8.3.0'), $this->clock, new UnitCostResolver(), $this->logger);
        $exclusion = new CustomerGroupExclusion($this->config);
        $statuses = new PurchaseStatuses($this->config, $this->settings);
        $this->purchaseSender = new PurchaseSender($client, $this->credentials, $this->failures, $health);
        $refundSender = new RefundSender($client, $this->credentials, $this->failures, $health);

        $this->refunds = new RefundService($this->config, $this->credentials, $this->rows, $this->orders, new RefundEventNormalizer(), $this->refundLedger, $refundSender, $this->queue, $this->failures, $this->logger, $this->clock);
        $this->purchases = new PurchaseService(
            $this->config,
            $this->orders,
            $this->rows,
            new PurchaseEligibility(),
            $statuses,
            $this->ledger,
            $exclusion,
            new ConsentGate(),
            $this->normalizer,
            $this->costs,
            $this->purchaseSender,
            $this->refunds,
            $this->queue,
            $this->failures,
            $this->logger,
            $this->clock
        );
        $this->browserPurchase = new BrowserPurchase($this->config, $this->orders, $this->rows, new PurchaseEligibility(), $statuses, $exclusion, $this->normalizer);
        $this->snapshots = new SnapshotWriter($this->config, $this->rows, new SnapshotBuilder(new ClickIdReader(), new ConsentGate()), $this->failures, $this->logger, $this->clock);
        $this->runner = new RetryRunner($this->queue, $this->purchaseSender, $refundSender, $this->ledger, $this->refundLedger, $this->rows, $this->failures, $this->logger, $this->clock);
        $this->lock = new RetryLock($this->db, $this->state);
        $this->trigger = new LazyTrigger($this->queue, $this->lock, $this->runner, $this->scheduler, $this->failures, $this->logger, $this->clock);
    }

    public function __destruct()
    {
        $this->vault->deleteKeyFile();
    }

    /**
     * Enables tracking for a store, with a secret key unless $secretKey is ''.
     *
     * @param array<string, string> $extra
     */
    public function enable(int $storeId = 0, string $publicKey = self::PK, string $secretKey = self::SK, array $extra = []): self
    {
        $values = ExtensionConfig::defaults($this->config->isOpenCart4());
        $values[ExtensionConfig::STATUS] = '1';
        $values[ExtensionConfig::PUBLIC_KEY] = $publicKey;
        $values[ExtensionConfig::SECRET_KEY] = $secretKey === '' ? '' : $this->vault->encrypt($secretKey);
        $this->settings->replaceAll(array_merge($values, $extra), $storeId);

        return $this;
    }

    /**
     * @return array<string, string|null>
     */
    public function row(int $orderId): array
    {
        $row = $this->rows->find($orderId);
        if ($row === null) {
            throw new \RuntimeException('No axitrace_order row for order ' . $orderId);
        }

        return $row;
    }

    /**
     * @return list<array<string, string|null>>
     */
    public function queueRows(): array
    {
        return $this->db->select('SELECT * FROM `oc_axitrace_failed_event` ORDER BY `id`');
    }
}
