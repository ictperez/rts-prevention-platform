<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Messaging\SmsTransport;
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
use Rts\Infrastructure\Persistence\PdoOrderRepository;
use Rts\Infrastructure\Persistence\PdoTemplateRepository;
use Rts\Infrastructure\Sms\FakeSmsTransport;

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

    public function __construct(
        public readonly Database $db,
        public readonly Gates $gates,
        public readonly SmsTransport $transport,
        ?RiskWeights $weights = null,
    ) {
        $this->orders = new PdoOrderRepository($db);
        $this->customers = new PdoCustomerRepository($db);
        $this->messages = new PdoMessageRepository($db);
        $this->sms = new SmsDispatcher($transport, $this->messages, $gates);
        $this->scorer = new RiskScorer($weights ?? RiskWeights::placeholder());
        $this->lifecycle = new LifecycleEngine();
        $this->templates = new PdoTemplateRepository($db);
        // The awareness service is built before the order service, which fires
        // it: what to say is decided before anything can ask for it to be said.
        $this->awareness = new AwarenessMessageService($this->templates, $this->customers, $this->sms);
        $this->orderService = new OrderService(
            $this->orders,
            $this->lifecycle,
            $this->scorer,
            $this->awareness,
        );
        $this->risk = new RiskAssessmentService(
            $this->orders,
            $this->customers,
            $this->messages,
            $this->orderService,
            new SignalDeriver(),
        );
    }

    /** The local development wiring: SQLite on disk, fake transport, gates closed. */
    public static function forLocalDevelopment(string $databasePath): self
    {
        $db = Database::sqlite($databasePath);
        $db->migrate();

        return new self($db, Gates::fromEnvironment(), new FakeSmsTransport((int) (microtime(true) * 1000)));
    }

    public function router(): Router
    {
        return (new Controllers($this))->routes();
    }
}
