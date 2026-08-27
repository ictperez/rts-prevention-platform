<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Order\RiskLevel;
use Rts\Infrastructure\Http\Response;
use Rts\Infrastructure\Http\Router;
use Rts\Infrastructure\Http\Template;

/**
 * The MVP screens.
 *
 * Read-mostly by design. The operator's job in this slice is to see which
 * orders are at risk and why; acting on them - interventions, corrections,
 * approvals - is the next slice, and shipping half of an action is worse than
 * shipping none of it.
 */
final class Controllers
{
    /**
     * Headers for the customer page.
     *
     * `Referrer-Policy` is a security control, not a nicety: the token is in
     * the URL and a referrer header would hand it to any host the page reaches
     * (§17.3). The CSP allows inline styles because §17.2 requires the page to
     * work as a pasted custom-HTML block, and forbids everything else - there
     * are no scripts, no third-party fonts and no trackers on it (§17.5).
     */
    private const CUSTOMER_HEADERS = [
        'Content-Type' => 'text/html; charset=utf-8',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        'X-Content-Type-Options' => 'nosniff',
        'Cache-Control' => 'no-store, private',
        'Content-Security-Policy' =>
            "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
    ];

    public function __construct(private readonly App $app)
    {
    }

    public function routes(): Router
    {
        $router = new Router();

        $router->get('/', $this->dashboard(...));
        $router->get('/orders', $this->orders(...));
        $router->get('/orders/{orderId}', $this->order(...));
        $router->get('/customers', $this->customers(...));
        $router->get('/messages', $this->messages(...));
        $router->get('/templates', $this->templatesScreen(...));
        $router->get('/automations', $this->automations(...));
        $router->get('/interventions', $this->interventions(...));
        $router->get('/conversations', $this->conversations(...));
        $router->get('/conversations/{conversationId}', $this->conversation(...));
        $router->get('/changes', $this->changes(...));

        // The customer-facing form. The **only** two public HTML routes, and
        // the only ones that take a secret in the path.
        $router->get('/review/{token}', $this->reviewForm(...));
        $router->post('/review/{token}', $this->reviewSubmit(...));

        // The Android SMS gateway API. Registered for every method so a GET on
        // a command endpoint answers 405 with an envelope the device can parse
        // (contract §3), rather than falling through to the HTML 404 page.
        foreach ([
            \Rts\Application\Gateway\GatewayApi::PATH_ENROL,
            \Rts\Application\Gateway\GatewayApi::PATH_CHALLENGE,
            \Rts\Application\Gateway\GatewayApi::PATH_TOKEN,
            \Rts\Application\Gateway\GatewayApi::PATH_HEARTBEAT,
        ] as $gatewayPath) {
            $router->any($gatewayPath, $this->gateway($gatewayPath));
        }
        $router->get('/safety', $this->safety(...));

        return $router;
    }

    private function dashboard(): array
    {
        $atRisk = $this->app->orders->atOrAboveRisk(RiskLevel::MEDIUM, 10);

        return Response::html(Template::page('dashboard', 'Dashboard', [
            'stateCounts' => $this->app->orders->countsByState(),
            'riskCounts' => $this->app->orders->countsByRiskLevel(),
            'messageCounts' => $this->app->messages->countsByStatus(),
            'atRisk' => $atRisk,
            'transport' => $this->app->sms->transportName(),
            'gates' => $this->app->gates->toArray(),
        ]));
    }

    private function orders(): array
    {
        return Response::html(Template::page('orders', 'Orders', [
            'orders' => $this->app->orders->all(200),
            'customers' => $this->customerIndex(),
        ]));
    }

    private function order(array $params): array
    {
        $order = $this->app->orders->find($params['orderId'] ?? '');
        if ($order === null) {
            return Response::html(Template::page('not_found', 'Order not found', [
                'path' => '/orders/' . ($params['orderId'] ?? ''),
            ]), 404);
        }

        return Response::html(Template::page('order', 'Order ' . $order->orderId, [
            'order' => $order,
            'customer' => $this->app->customers->find($order->customerId),
            'events' => $this->app->orders->events($order->orderId),
            'assessment' => $this->app->orders->latestRiskAssessment($order->orderId),
            'outbox' => $this->app->messages->outboxForOrder($order->orderId),
            'runs' => $this->app->automations->runsForOrder($order->orderId),
            'interventions' => $this->app->interventions->forOrder($order->orderId),
            'conversation' => $this->app->conversations->findFor($order->customerId, $order->orderId),
        ]));
    }

    private function customers(): array
    {
        return Response::html(Template::page('customers', 'Customers', [
            'customers' => $this->app->customers->all(200),
        ]));
    }

    private function messages(): array
    {
        return Response::html(Template::page('messages', 'Messages', [
            'inbound' => $this->app->messages->recentInbound(50),
            'counts' => $this->app->messages->countsByStatus(),
            'transport' => $this->app->sms->transportName(),
        ]));
    }

    private function templatesScreen(): array
    {
        return Response::html(Template::page('templates', 'SMS templates', [
            'templates' => $this->app->templates->all(),
        ]));
    }

    private function automations(): array
    {
        return Response::html(Template::page('automations', 'Automations', [
            'automations' => $this->app->automations->all(),
            'runs' => $this->app->automations->recentRuns(50),
        ]));
    }

    /**
     * The operator's work list.
     *
     * An intervention nobody works is not an intervention, so this screen leads
     * with what is overdue and why the case exists - the customer's own words,
     * not the platform's summary of them.
     */
    private function interventions(): array
    {
        return Response::html(Template::page('interventions', 'Intervention queue', [
            'queue' => $this->app->interventionService->queue(100),
            'counts' => $this->app->interventions->countsByStatus(),
            'customers' => $this->customerIndex(),
            'now' => $this->now(),
        ]));
    }

    private function conversations(): array
    {
        return Response::html(Template::page('conversations', 'Conversations', [
            'conversations' => $this->app->conversations->recent(100),
            'customers' => $this->customerIndex(),
            'quarantined' => $this->app->inboundMessages->quarantined(20),
        ]));
    }

    /**
     * One thread, with the order beside it.
     *
     * §9.5: staff see the conversation next to the order timeline, risk score
     * and reasons. Context is what makes an operator's reply effective - a
     * message read without the order's state behind it is a guess.
     */
    private function conversation(array $params): array
    {
        $conversation = $this->app->conversations->find($params['conversationId'] ?? '');
        if ($conversation === null) {
            return Response::html(Template::page('not_found', 'Conversation not found', [
                'path' => '/conversations/' . ($params['conversationId'] ?? ''),
            ]), 404);
        }

        $order = $conversation->orderId === null ? null : $this->app->orders->find($conversation->orderId);

        return Response::html(Template::page('conversation', 'Conversation', [
            'conversation' => $conversation,
            'messages' => $this->app->conversations->messages($conversation->conversationId),
            'customer' => $this->app->customers->find($conversation->customerId),
            'order' => $order,
            'assessment' => $order === null
                ? null
                : $this->app->orders->latestRiskAssessment($order->orderId),
            'interventions' => $order === null
                ? []
                : $this->app->interventions->forOrder($order->orderId),
        ]));
    }

    /** The approval queue: proposals waiting for a person. */
    private function changes(): array
    {
        return Response::html(Template::page('changes', 'Change requests', [
            'queue' => $this->app->changes->queue(100),
            'counts' => $this->app->changeRequests->countsByStatus(),
            'audit' => $this->app->changeAudit->recent(30),
            'customers' => $this->customerIndex(),
        ]));
    }

    /**
     * The customer review form.
     *
     * Rendered from its **own** layout, not the operator one. That is not a
     * styling choice: the operator layout carries a navigation bar to every
     * internal screen, and a customer page that inherited it would offer a
     * stranger holding a leaked link a menu of the order book.
     */
    private function reviewForm(array $params): array
    {
        $rawToken = (string) ($params['token'] ?? '');
        $outcome = $this->app->review->view($rawToken, $this->now());

        if (!$outcome->accessGranted) {
            return $this->reviewDenied($outcome);
        }

        return Response::html(
            Template::render('review_layout', [
                'title' => 'Your order',
                'content' => Template::render('review_form', [
                    'view' => $outcome->view,
                    'validation' => null,
                    'submitted' => [],
                    'rawToken' => $rawToken,
                ]),
            ]),
            200,
            self::CUSTOMER_HEADERS,
        );
    }

    /**
     * @param array<string,mixed> $body
     * @param array<string,mixed> $server
     */
    private function reviewSubmit(array $params, array $body = [], array $server = []): array
    {
        $rawToken = (string) ($params['token'] ?? '');
        $outcome = $this->app->review->submit(
            $rawToken,
            $body,
            $this->now(),
            // Hashed, never stored raw (DATA_MODEL.md §4.7): enough for abuse
            // detection, not a tracking record.
            $this->hashOf((string) ($server['REMOTE_ADDR'] ?? '')),
            $this->hashOf((string) ($server['HTTP_USER_AGENT'] ?? '')),
        );

        if (!$outcome->accessGranted) {
            return $this->reviewDenied($outcome);
        }

        if ($outcome->hasValidationErrors()) {
            return Response::html(
                Template::render('review_layout', [
                    'title' => 'Your order',
                    'content' => Template::render('review_form', [
                        'view' => $outcome->view,
                        'validation' => $outcome->validation,
                        // Echoed back so a customer does not retype an address
                        // because one field failed. Escaped at render time.
                        'submitted' => array_map(
                            static fn (mixed $v): string => is_string($v) ? $v : '',
                            $body,
                        ),
                        'rawToken' => $rawToken,
                    ]),
                ]),
                422,
                self::CUSTOMER_HEADERS,
            );
        }

        return Response::html(
            Template::render('review_layout', [
                'title' => 'Thank you',
                'content' => Template::render('review_done', [
                    'view' => $outcome->view,
                    'confirmed' => $outcome->confirmed,
                ]),
            ]),
            200,
            self::CUSTOMER_HEADERS,
        );
    }

    /**
     * @return array{status:int,body:string,headers:array<string,string>}
     */
    private function reviewDenied(\Rts\Application\ReviewOutcome $outcome): array
    {
        // 404 for everything, whatever the real reason. A 410 for an expired
        // token would tell a stranger it had once existed.
        return Response::html(
            Template::render('review_layout', [
                'title' => 'Link not available',
                'content' => Template::render('review_denied', [
                    'message' => $outcome->customerMessage(),
                ]),
            ]),
            404,
            self::CUSTOMER_HEADERS,
        );
    }

    private function hashOf(string $value): string
    {
        return $value === '' ? '' : hash('sha256', $value);
    }

    private function now(): int
    {
        return $this->app->clock->now();
    }

    /**
     * One gateway endpoint, bound to its path.
     *
     * Returns a closure rather than a method reference because the path is
     * what selects the handler inside {@see GatewayHttp}, and passing it here
     * keeps the routing table and the dispatch table from being two lists that
     * can disagree.
     */
    private function gateway(string $path): callable
    {
        return function (array $params, array $body, array $server, string $rawBody) use ($path): array {
            return $this->app->gatewayHttp->handle(
                (string) ($server['REQUEST_METHOD'] ?? 'GET'),
                $path,
                $rawBody,
                $server,
            );
        };
    }

    private function safety(): array
    {
        return Response::html(Template::page('safety', 'Safety gates', [
            'gates' => $this->app->gates->toArray(),
            'transport' => $this->app->sms->transportName(),
        ]));
    }

    /** @return array<string,string> customer id => display name */
    private function customerIndex(): array
    {
        $index = [];
        foreach ($this->app->customers->all(500) as $customer) {
            $index[$customer->customerId] = $customer->name;
        }

        return $index;
    }
}
