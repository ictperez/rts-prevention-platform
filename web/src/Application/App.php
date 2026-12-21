<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Application\Automation\ActionExecutor;
use Rts\Application\Automation\AutomationEngine;
use Rts\Application\Automation\DryRunActionExecutor;
use Rts\Application\Automation\LiveActionExecutor;
use Rts\Domain\Messaging\SmsTransport;
use Rts\Domain\Inbound\ActionPolicy;
use Rts\Domain\Inbound\Classifier;
use Rts\Domain\Repository\AutomationRepository;
use Rts\Domain\Repository\ConversationRepository;
use Rts\Domain\Repository\InboundMessageRepository;
use Rts\Application\Gateway\DeviceAuthenticator;
use Rts\Application\Gateway\GatewayApi;
use Rts\Application\Gateway\GatewayHttp;
use Rts\Application\Gateway\GatewayTrafficApi;
use Rts\Application\Gateway\HealthiestDeviceRouter;
use Rts\Domain\Gateway\GatewayConfig;
use Rts\Domain\Repository\ChangeAuditRepository;
use Rts\Domain\Repository\GatewayQueueRepository;
use Rts\Domain\Repository\GatewayRepository;
use Rts\Domain\Repository\ChangeRequestRepository;
use Rts\Domain\Repository\InterventionRepository;
use Rts\Domain\Repository\ReviewSubmissionRepository;
use Rts\Domain\Repository\ReviewTokenRepository;
use Rts\Domain\Repository\TaskRepository;
use Rts\Domain\Repository\StaffRepository;
use Rts\Domain\Order\LifecycleEngine;
use Rts\Domain\Repository\CustomerRepository;
use Rts\Domain\Repository\MessageRepository;
use Rts\Domain\Repository\OrderRepository;
use Rts\Domain\Repository\TemplateRepository;
use Rts\Domain\Risk\RiskScorer;
use Rts\Domain\Risk\SignalDeriver;
use Rts\Domain\Risk\RiskWeights;
use Rts\Infrastructure\Http\Router;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Persistence\PdoCustomerRepository;
use Rts\Infrastructure\Persistence\PdoMessageRepository;
use Rts\Infrastructure\Persistence\PdoAutomationRepository;
use Rts\Infrastructure\Persistence\PdoConversationRepository;
use Rts\Infrastructure\Persistence\PdoInboundMessageRepository;
use Rts\Infrastructure\Persistence\PdoChangeAuditRepository;
use Rts\Infrastructure\Persistence\PdoGatewayQueueRepository;
use Rts\Infrastructure\Persistence\PdoGatewayRepository;
use Rts\Infrastructure\Persistence\PdoChangeRequestRepository;
use Rts\Infrastructure\Persistence\PdoInterventionRepository;
use Rts\Infrastructure\Persistence\PdoReviewSubmissionRepository;
use Rts\Infrastructure\Persistence\PdoReviewTokenRepository;
use Rts\Infrastructure\Persistence\PdoOrderRepository;
use Rts\Infrastructure\Persistence\PdoTaskRepository;
use Rts\Infrastructure\Persistence\PdoStaffRepository;
use Rts\Infrastructure\Persistence\PdoTemplateRepository;
use Rts\Infrastructure\Persistence\PdoStoreRepository;
use Rts\Domain\Repository\StoreRepository;
use Rts\Infrastructure\Sms\FakeSmsTransport;
use Rts\Infrastructure\Sms\GatewayQueueTransport;

/**
 * Wiring.
 *
 * One place where concrete implementations are chosen, so that swapping the
 * fake transport for the Android gateway - or SQLite for MySQL - is a change
 * here and nowhere else.
 *
 * The transport defaults to the **fake**. That is not a testing convenience: a
 * default that reaches a real SIM would mean a misconfiguration sends a real
 * customer a real message, and no amount of care elsewhere recovers from that.
 */
final class App
{
    public readonly OrderRepository $orders;
    public readonly CustomerRepository $customers;
    public readonly MessageRepository $messages;
    public readonly SmsDispatcher $sms;
    public readonly RiskScorer $scorer;
    public readonly LifecycleEngine $lifecycle;
    public readonly OrderService $orderService;
    public readonly RiskAssessmentService $risk;
    public readonly TemplateRepository $templates;
    public readonly AwarenessMessageService $awareness;
    public readonly MessagingService $messaging;
    public readonly AutomationRepository $automations;
    public readonly TaskRepository $tasks;
    public readonly AutomationEngine $engine;
    public readonly InterventionRepository $interventions;
    public readonly ConversationRepository $conversations;
    public readonly InboundMessageRepository $inboundMessages;
    public readonly InterventionService $interventionService;
    public readonly SuppressionService $suppression;
    public readonly InboundPipeline $inbound;
    public readonly ReviewTokenRepository $reviewTokens;
    public readonly ReviewSubmissionRepository $reviewSubmissions;
    public readonly ChangeRequestRepository $changeRequests;
    public readonly ChangeAuditRepository $changeAudit;
    public readonly ReviewTokenService $reviewTokenService;
    public readonly CustomerReviewService $review;
    public readonly ChangeRequestService $changes;
    public readonly Clock $clock;
    public readonly GatewayRepository $gateway;
    public readonly GatewayQueueRepository $gatewayQueue;
    public readonly GatewayApi $gatewayApi;
    public readonly GatewayTrafficApi $gatewayTraffic;
    public readonly GatewayHttp $gatewayHttp;
    public readonly StaffRepository $staff;
    public readonly StaffAuth $staffAuth;
    public readonly StoreRepository $stores;
    public readonly StaffAuditLog $staffAudit;
    public readonly \Rts\Infrastructure\Persistence\SourceOrderPurge $sourcePurge;
    public readonly StaffActions $staffActions;

    /** Keeps texts still waiting to go in today's wording. */
    public readonly QueuedTexts $queuedTexts;
    public readonly FirstTexts $firstTexts;
    public readonly \Rts\Infrastructure\Persistence\ReplyKeywords $replyKeywords;

    /** The Messages screen: every customer's texts, both ways. */
    public readonly MessageInbox $inbox;
    public readonly PriorityCustomers $priority;
    public readonly SmartSearch $search;
    public readonly \Rts\Infrastructure\Persistence\CustomerDirectory $customerDirectory;
    public readonly \Rts\Infrastructure\Persistence\RemovedDefaults $removedDefaults;
    public readonly \Rts\Infrastructure\Persistence\RecycleBin $recycleBin;
    public readonly \Rts\Infrastructure\Persistence\AreaLanguages $areaLanguages;

    /**
     * The gates in force: the ones given, with any switch an admin set on the
     * Safety screen laid over them ({@see GateSettings}).
     */
    public readonly Gates $gates;
    public readonly GateSettings $gateSettings;
    /** The gates as configured before any stored switch: kept to re-apply them. */
    private readonly Gates $configuredGates;

    public function __construct(
        public readonly Database $db,
        Gates $gates,
        public readonly SmsTransport $transport,
        ?RiskWeights $weights = null,
        ?Clock $clock = null,
        ?GatewayConfig $gatewayConfig = null,
        int $staffSessionTtlSeconds = 8 * 3600,
    ) {
        // The system clock unless a caller supplies one - a test supplies the
        // instant it is about, so the HTTP layer stays as reproducible as the
        // domain beneath it.
        $this->clock = $clock ?? Clock::system();
        $this->gateSettings = new GateSettings($db);
        $this->configuredGates = $gates;
        $gates = $this->gateSettings->apply($gates);
        $this->gates = $gates;
        $this->orders = new PdoOrderRepository($db);
        $this->customers = new PdoCustomerRepository($db);
        $this->messages = new PdoMessageRepository($db);
        // The dispatcher is given the customer repository so suppression is
        // checked in the send path itself (§13.3.3), not by each caller.
        $this->sms = new SmsDispatcher($transport, $this->messages, $gates, $this->customers);
        $this->scorer = new RiskScorer($weights ?? RiskWeights::placeholder());
        $this->lifecycle = new LifecycleEngine();
        $this->templates = new PdoTemplateRepository($db);
        $this->removedDefaults = new \Rts\Infrastructure\Persistence\RemovedDefaults($db);
        $this->recycleBin = new \Rts\Infrastructure\Persistence\RecycleBin($db);
        $this->areaLanguages = new \Rts\Infrastructure\Persistence\AreaLanguages($db);
        // Built before the messaging services: a store's name leads its texts.
        $this->stores = new PdoStoreRepository($db);
        // The awareness service is built before the order service, which fires
        // it: what to say is decided before anything can ask for it to be said.
        $this->awareness = new AwarenessMessageService($this->templates, $this->customers, $this->sms, stores: $this->stores, areaLanguages: $this->areaLanguages->all(...));
        $this->messaging = new MessagingService($this->templates, $this->customers, $this->sms, stores: $this->stores, areaLanguages: $this->areaLanguages->all(...));
        // Built before the engine, which reads a customer's denial of an
        // order from it.
        $this->conversations = new PdoConversationRepository($db);
        $this->automations = new PdoAutomationRepository($db);
        $this->tasks = new PdoTaskRepository($db);
        // The review-token service is built here so CREATE_REVIEW_LINK can
        // execute. It is constructed before the engine because the engine's
        // executor needs it, and it needs only the token repository.
        $this->reviewTokens = new PdoReviewTokenRepository($db);
        $this->reviewTokenService = new ReviewTokenService($this->reviewTokens);
        $this->engine = new AutomationEngine(
            $this->automations,
            $this->customers,
            new LiveActionExecutor(
                $this->messaging,
                $this->tasks,
                $this->orders,
                $this->reviewTokenService,
            ),
            new \Rts\Domain\Automation\ConditionEvaluator(),
            $this->messages,
            $this->conversations,
            $this->stores,
        );
        $this->orderService = new OrderService(
            $this->orders,
            $this->lifecycle,
            $this->scorer,
            $this->engine,
            $this->messages,
            $this->reviewTokens,
        );
        $this->interventions = new PdoInterventionRepository($db);
        $this->inboundMessages = new PdoInboundMessageRepository($db);
        $this->reviewSubmissions = new PdoReviewSubmissionRepository($db);
        $this->changeRequests = new PdoChangeRequestRepository($db);
        $this->changeAudit = new PdoChangeAuditRepository($db);
        $this->risk = new RiskAssessmentService(
            $this->orders,
            $this->customers,
            $this->messages,
            $this->orderService,
            new SignalDeriver(),
            $this->conversations,
            $this->changeRequests,
            $this->reviewTokens,
            $this->reviewSubmissions,
        );
        $this->review = new CustomerReviewService(
            $this->reviewTokenService,
            $this->orders,
            $this->customers,
            $this->reviewSubmissions,
            $this->changeRequests,
            $this->orderService,
            $this->risk,
        );
        // The Android SMS gateway's backend. Same database, same repository
        // layer, same migrations - this application *is* the backend the
        // device talks to, not a second product beside it.
        $this->gateway = new PdoGatewayRepository($db);
        $this->gatewayQueue = new PdoGatewayQueueRepository($db);
        $config = $gatewayConfig ?? new GatewayConfig();
        $this->gatewayApi = new GatewayApi($this->gateway, $this->clock, $config);
        $this->changes = new ChangeRequestService(
            $this->changeRequests,
            $this->changeAudit,
            $this->orders,
            $this->customers,
            $gates,
            $this->risk,
        );
        $this->interventionService = new InterventionService($this->interventions, $this->orders);
        $this->suppression = new SuppressionService($this->customers, $this->messages);
        $this->replyKeywords = new \Rts\Infrastructure\Persistence\ReplyKeywords($db);
        $this->inbound = new InboundPipeline(
            $this->inboundMessages,
            $this->customers,
            $this->orders,
            $this->conversations,
            $this->messages,
            $this->tasks,
            $this->risk,
            $this->interventionService,
            $this->suppression,
            new Classifier(\Rts\Domain\Inbound\IntentDictionary::default()->withExtra(
                $this->replyKeywords->rules(),
                $this->replyKeywords->versionMark(),
            )),
            new ActionPolicy(),
            $this->templates,
            $this->replyKeywords,
        );
        // The traffic endpoints are built last because they hand inbound SMS to
        // the pipeline above: the device is transport, and everything about
        // what a reply *means* is decided by code that already existed.
        $this->gatewayTraffic = new GatewayTrafficApi(
            $this->gatewayQueue,
            $this->messages,
            $this->inbound,
            new DeviceAuthenticator($this->gateway, $this->clock),
            $this->tasks,
            $this->clock,
            $config,
            $gates,
        );
        $this->staff = new PdoStaffRepository($db);
        $this->staffAuth = new StaffAuth($this->staff, $this->clock, $staffSessionTtlSeconds);
        $this->staffAudit = new StaffAuditLog($db);
        $this->sourcePurge = new \Rts\Infrastructure\Persistence\SourceOrderPurge($db);
        $this->search = new SmartSearch($this);
        $this->customerDirectory = new \Rts\Infrastructure\Persistence\CustomerDirectory($db);
        $this->staffActions = new StaffActions($this);
        $this->queuedTexts = new QueuedTexts($this);
        $this->firstTexts = new FirstTexts($this);
        $this->inbox = new MessageInbox($this);
        $this->priority = new PriorityCustomers($this);
        $this->gatewayHttp = new GatewayHttp(
            $this->gatewayApi,
            $this->gatewayTraffic,
            $this->gateway,
            $this->clock,
        );
    }

    /**
     * The transport this environment should use.
     *
     * **The fake is the default and the fallback.** `SMS_TRANSPORT=GATEWAY`
     * selects the Android gateway queue; anything else - absent, empty,
     * misspelled - is the fake. That asymmetry is the point: a typo must never
     * be the thing that puts real customer messages in front of a real SIM.
     *
     * Selecting the gateway queue still sends nothing. It enqueues for a device
     * that has to be enrolled, activated by an operator, and holding a valid
     * token before it can lease anything - and `SMS_ALLOW_SEND` is checked
     * upstream of all of it, so with the gate closed nothing is ever enqueued.
     */
    public static function transportFor(
        Database $db,
        Clock $clock,
        ?array $env = null,
        ?GatewayConfig $gatewayConfig = null,
    ): SmsTransport {
        $env ??= $_ENV + $_SERVER + getenv();
        $config = $gatewayConfig ?? new GatewayConfig();

        if (($env['SMS_TRANSPORT'] ?? null) !== 'GATEWAY') {
            return new FakeSmsTransport($clock->now());
        }

        $devices = new PdoGatewayRepository($db);
        $queue = new PdoGatewayQueueRepository($db);

        return new GatewayQueueTransport(
            $queue,
            new HealthiestDeviceRouter($devices, $queue),
            $clock,
            // The brand this installation sends for. Routing is per business
            // (§12.2); a missing value is not guessed at.
            (string) ($env['GATEWAY_BUSINESS_ID'] ?? 'biz_main'),
            $config->leaseSeconds,
        );
    }

    /**
     * A deployed installation: configuration from the environment and the
     * `.env` file beside `public/`, SQLite at `DATABASE_URL`, and every gate
     * at whatever that configuration says - which, absent, is closed.
     *
     * Used by both the front controller and the console, so the operator's
     * commands and the web requests always see the same database and the
     * same gates.
     */
    public static function fromEnvironment(string $appRoot): self
    {
        $env = Environment::load($appRoot);
        $db = Database::sqlite(Environment::sqlitePath($env, $appRoot));
        // Shared hosting: the gateway device, a staff browser and a console
        // command can all touch the file at once. Wait briefly for a lock
        // rather than failing the request.
        $db->pdo->exec('PRAGMA busy_timeout = 5000');
        $db->migrate();
        $clock = Clock::system();
        // Switches an admin set on the Safety screen replace the .env values.
        $env = (new GateSettings($db))->overlay($env);

        return new self(
            $db,
            Gates::fromEnvironment($env),
            self::transportFor($db, $clock, $env),
            null,
            $clock,
            null,
            Environment::positiveInt($env, 'STAFF_SESSION_TTL_SECONDS', 8 * 3600),
        );
    }


    /** The local development wiring: SQLite on disk, fake transport, gates closed. */
    public static function forLocalDevelopment(string $databasePath): self
    {
        $db = Database::sqlite($databasePath);
        $db->migrate();
        $clock = Clock::system();

        return new self($db, Gates::fromEnvironment(), self::transportFor($db, $clock), null, $clock);
    }

    /**
     * An engine that evaluates against real orders and performs nothing (§8.7).
     *
     * A separate instance with a dry-run executor, rather than a flag: the mode
     * cannot execute because it holds nothing to execute with.
     */
    public function dryRunEngine(): AutomationEngine
    {
        return new AutomationEngine(
            $this->automations,
            $this->customers,
            new DryRunActionExecutor(),
            new \Rts\Domain\Automation\ConditionEvaluator(),
            $this->messages,
            $this->conversations,
            $this->stores,
        );
    }

    /**
     * The gates as they stand now, switches stored since this request began
     * included. What the Safety screen shows; sending itself uses $gates.
     */
    public function currentGates(): Gates
    {
        return $this->gateSettings->apply($this->configuredGates);
    }

    /** GATEWAY when texts go to the phone gateway, FAKE when this installation sends nothing. */
    public function currentTransport(): string
    {
        return $this->transport instanceof \Rts\Infrastructure\Sms\GatewayQueueTransport ? 'GATEWAY' : 'FAKE';
    }

    public function router(): Router
    {
        return (new Controllers($this))->routes();
    }
}
