<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Order\OrderQuery;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Template\TemplateCategory;
use Rts\Infrastructure\Http\Response;
use Rts\Infrastructure\Http\Router;
use Rts\Infrastructure\Http\Template;
use Rts\Infrastructure\Persistence\CustomerDirectory;

/**
 * The operator screens and their buttons.
 *
 * Screens are GETs that change nothing. Every button is a POST that goes
 * through StaffActions, which checks the staff member's role, refuses what
 * does not make sense for the order's state, and writes the activity log.
 * No button opens a gate: a text staff send still passes SMS_ALLOW_SEND, the
 * recipient scope and opt-outs like any other.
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

    /**
     * Headers on every staff page. No caching (a shared computer's back
     * button must not show an order book after sign-out), no framing, no
     * referrer beyond this site, and a CSP that permits only this site's own
     * script file (public/assets/suggest.js, which makes search suggestions
     * wait for typing): no inline script, so injected markup still cannot
     * run. Fonts and images may come from this site only (the Velotix font
     * and logo in public/assets); nothing is loaded from anywhere else.
     */
    private const STAFF_HEADERS = [
        'Content-Type' => 'text/html; charset=utf-8',
        'Cache-Control' => 'no-store, private',
        'Referrer-Policy' => 'same-origin',
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        'Content-Security-Policy' =>
            "default-src 'none'; script-src 'self'; style-src 'unsafe-inline'; font-src 'self'; img-src 'self'; "
            . "form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
    ];

    /** @var array{user:\Rts\Domain\Staff\StaffUser,session:\Rts\Domain\Staff\StaffSession}|null */
    private ?array $signedIn = null;

    public function __construct(private readonly App $app)
    {
    }

    /**
     * Wraps a staff handler so it runs only for a signed-in staff member.
     *
     * The check is here, at the routing table, rather than inside each
     * handler: an authorization check repeated per screen is one that will be
     * missing from one of them.
     */
    private function staffOnly(callable $handler): callable
    {
        return function (array $params, array $body = [], array $server = [], string $rawBody = '') use ($handler): array {
            $current = $this->app->staffAuth->current($server);
            if ($current === null) {
                return ['status' => 302, 'body' => '', 'headers' => ['Location' => '/login'] + self::STAFF_HEADERS];
            }

            $this->signedIn = $current;
            Template::share([
                'staffEmail' => $current['user']->email,
                'staffRole' => $current['user']->role,
                'csrfToken' => $current['session']->csrfToken,
                'currentPath' => (string) (parse_url((string) ($server['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/'),
                'navCounts' => $this->navCounts(),
                'flash' => $this->flashFrom($server, $current['session']->csrfToken),
                'now' => $this->now(),
                // The search box's suggestions: stored data, never a phone number.
                'searchSuggestions' => ($server['REQUEST_METHOD'] ?? 'GET') === 'GET' ? $this->app->search->suggestions() : [],
            ]);
            try {
                $response = $handler($params, $body, $server, $rawBody);
            } finally {
                Template::share([]);
                $this->signedIn = null;
            }

            $response['headers'] += self::STAFF_HEADERS;

            return $response;
        };
    }

    private function signInForm(array $params, array $body = [], array $server = []): array
    {
        if ($this->app->staffAuth->current($server) !== null) {
            return ['status' => 302, 'body' => '', 'headers' => ['Location' => '/'] + self::STAFF_HEADERS];
        }

        return Response::html(Template::render('login', ['error' => '', 'email' => '']), 200, self::STAFF_HEADERS);
    }

    private function signInSubmit(array $params, array $body = [], array $server = []): array
    {
        $email = is_string($body['email'] ?? null) ? mb_substr($body['email'], 0, 254) : '';
        $password = is_string($body['password'] ?? null) ? mb_substr($body['password'], 0, 1024) : '';

        if (!StaffAuth::isSameOrigin($server)) {
            return Response::html(
                Template::render('login', ['error' => StaffAuth::GENERIC_FAILURE, 'email' => '']),
                403,
                self::STAFF_HEADERS,
            );
        }

        $result = $this->app->staffAuth->signIn($email, $password, (string) ($server['REMOTE_ADDR'] ?? ''));
        if (!$result['ok']) {
            return Response::html(
                Template::render('login', ['error' => StaffAuth::GENERIC_FAILURE, 'email' => $email]),
                401,
                self::STAFF_HEADERS,
            );
        }

        return [
            'status' => 302,
            'body' => '',
            'headers' => [
                'Location' => '/',
                'Set-Cookie' => $this->app->staffAuth->setCookieHeader($result['cookie']),
            ] + self::STAFF_HEADERS,
        ];
    }

    private function signOut(array $params, array $body = [], array $server = []): array
    {
        $session = $this->signedIn['session'] ?? null;
        $csrf = is_string($body['csrf'] ?? null) ? $body['csrf'] : '';
        if ($session === null || !StaffAuth::isSameOrigin($server) || !hash_equals($session->csrfToken, $csrf)) {
            return Response::html('Sign-out refused: the request did not come from this site.', 403);
        }

        $this->app->staffAuth->signOut($session);

        return [
            'status' => 302,
            'body' => '',
            'headers' => ['Location' => '/login', 'Set-Cookie' => StaffAuth::clearCookieHeader()],
        ];
    }

    public function routes(): Router
    {
        $router = new Router();

        // Staff screens. Every one is wrapped: unauthenticated requests are
        // sent to the sign-in page and never reach the handler. A screen added
        // here without `$staff(...)` is caught by the route-inventory test.
        $staff = $this->staffOnly(...);
        $router->get('/', $staff($this->dashboard(...)));
        $router->get('/orders', $staff($this->orders(...)));
        $router->get('/orders/{orderId}', $staff($this->order(...)));
        $router->get('/customers', $staff($this->customers(...)));
        $router->get('/customers/{customerId}', $staff($this->customer(...)));
        $router->get('/messages', $staff($this->messages(...)));
        $router->get('/templates', $staff($this->templatesScreen(...)));
        $router->get('/automations', $staff($this->automations(...)));
        $router->get('/keywords', $staff(fn (): array => $this->redirect('/automations#keywords')));
        $router->get('/automations/{automationId}', $staff($this->automationEdit(...)));
        $router->get('/interventions', $staff($this->interventions(...)));
        // Conversations and Texts sent are one screen since 2026-12-15; old links still work.
        $router->get('/conversations', $staff($this->conversations(...)));
        $router->get('/conversations/{conversationId}', $staff($this->conversation(...)));
        $router->get('/changes', $staff($this->changes(...)));
        $router->get('/safety', $staff($this->safety(...)));
        $router->get('/search', $staff($this->searchScreen(...)));
        $router->get('/stores', $staff($this->storesScreen(...)));
        $router->get('/stores/clear', $staff($this->clearSourceScreen(...)));
        $router->get('/staff', $staff($this->staffScreen(...)));
        $router->get('/account', $staff($this->accountScreen(...)));
        $router->get('/activity', $staff($this->activityScreen(...)));
        $router->get('/templates/{templateId}', $staff($this->templateEdit(...)));
        $router->post('/logout', $staff($this->signOut(...)));

        // Buttons. Every one is a POST behind sign-in, same-origin and the
        // session's CSRF token, and every one goes through StaffActions,
        // which checks the role and writes the audit row.
        $act = fn (callable $handler): callable => $staff($this->guarded($handler));
        $router->post('/orders/{orderId}/request-confirmation', $act($this->postRequestConfirmation(...)));
        $router->post('/orders/{orderId}/address-check', $act($this->postAddressCheck(...)));
        $router->post('/orders/{orderId}/record-confirmation', $act($this->postRecordConfirmation(...)));
        // The same, with the order picked in a list (Messages: one customer, several orders).
        $router->post('/confirmations', $act(fn (array $params, array $body): array => $this->postRecordConfirmation(['orderId' => (string) ($body['order_id'] ?? '')], $body)));
        $router->post('/orders/{orderId}/send-text', $act($this->postSendSavedText(...)));
        $router->post('/keywords', $act($this->postKeyword(...)));
        $router->post('/keywords/{keywordId}/remove', $act($this->postRemoveKeyword(...)));
        $router->post('/messages/outbox', $act($this->postOutboxBatch(...)));
        $router->post('/conversations/{conversationId}/reply', $act($this->postReply(...)));
        $router->post('/messages/customer/{customerId}/reply', $act($this->postCustomerReply(...)));
        $router->post('/conversations/{conversationId}/state', $act($this->postConversationState(...)));
        $router->post('/customers/{customerId}/opt-out', $act($this->postOptOut(...)));
        $router->post('/customers/{customerId}/language', $act($this->postCustomerLanguage(...)));
        $router->post('/customers/{customerId}/priority', $act($this->postCustomerPriority(...)));
        $router->post('/interventions/{interventionId}/close', $act($this->postCloseIntervention(...)));
        $router->post('/templates/new', $act($this->postNewTemplate(...)));
        $router->post('/templates/restore', $act($this->postRestoreTemplates(...)));
        $router->post('/templates/areas', $act($this->postAreaLanguage(...)));
        $router->post('/templates/{templateId}/delete', $act($this->postDeleteTemplate(...)));
        $router->post('/templates/{templateId}/wording', $act($this->postWording(...)));
        $router->post('/templates/{templateId}/delete-wording', $act($this->postDeleteWording(...)));
        $router->post('/templates/{templateId}', $act($this->postTemplate(...)));
        $router->post('/automations/new', $act($this->postNewAutomation(...)));
        $router->post('/automations/restore', $act($this->postRestoreAutomations(...)));
        $router->post('/recycle-bin/{binId}/restore', $act($this->postBinRestore(...)));
        $router->post('/recycle-bin/{binId}/delete', $act($this->postBinDelete(...)));
        $router->post('/automations/{automationId}/delete', $act($this->postDeleteAutomation(...)));
        $router->post('/automations/{automationId}', $act($this->postAutomation(...)));
        $router->post('/safety', $act($this->postSafetySwitch(...)));
        $router->post('/safety/numbers', $act($this->postSafetyNumber(...)));
        $router->post('/safety/mode', $act($this->postTextMode(...)));
        $router->post('/stores', $act($this->postStore(...)));
        $router->post('/stores/link', $act($this->postLinkSource(...)));
        $router->post('/stores/clear', $act($this->postClearSource(...)));
        $router->post('/stores/{storeId}/delete', $act($this->postDeleteStore(...)));
        $router->post('/stores/{storeId}/private', $act($this->postStorePrivate(...)));
        $router->post('/staff', $act($this->postAddStaff(...)));
        $router->post('/staff/{staffId}', $act($this->postUpdateStaff(...)));
        $router->post('/staff/{staffId}/password', $act($this->postResetPassword(...)));
        $router->post('/account/password', $act($this->postOwnPassword(...)));

        $router->get('/login', $this->signInForm(...));
        $router->post('/login', $this->signInSubmit(...));

        // The customer-facing form. The **only** two public HTML routes, and
        // the only ones that take a secret in the path.
        $router->get('/review/{token}', $this->reviewForm(...));
        $router->post('/review/{token}', $this->reviewSubmit(...));

        // The Android SMS gateway API. Registered for every method so a GET on
        // a command endpoint answers 405 with an envelope the device can parse
        // (contract §3), rather than falling through to the HTML 404 page.
        foreach (\Rts\Application\Gateway\GatewayHttp::paths() as $gatewayPath) {
            $router->any($gatewayPath, $this->gateway($gatewayPath));
        }

        return $router;
    }

    /** @param array<string,mixed> $server */
    private function dashboard(array $params = [], array $body = [], array $server = []): array
    {
        $atRisk = array_values(array_filter(
            $this->app->orders->atOrAboveRisk(RiskLevel::MEDIUM, 60),
            static fn ($o): bool => !$o->lifecycleState->isTerminal(),
        ));
        $since = $this->now() - 86_400_000;
        $today = $this->app->orders->search(new OrderQuery(from: (new \DateTimeImmutable('@' . intdiv($since, 1000)))->setTimezone(new \DateTimeZone('Asia/Manila'))->format('Y-m-d')));

        $chats = array_values(array_filter(
            $this->app->conversations->recent(300),
            static fn ($c): bool => $c->state->needsAttention(),
        ));
        // A case on an order that has ended needs no work.
        $cases = array_values(array_filter(
            $this->app->interventions->queue(100),
            fn ($c): bool => !($this->app->orders->find($c->orderId)?->lifecycleState->isTerminal() ?? false),
        ));
        $changes = $this->app->changeRequests->withStatus(\Rts\Domain\Change\ChangeStatus::PENDING, 100);
        $customers = $this->customerIndex(array_merge(
            array_map(static fn ($c): string => $c->customerId, $chats),
            array_map(static fn ($c): string => $c->customerId, $cases),
            array_map(static fn ($r): string => $r->customerId, $changes),
            array_map(static fn ($o): string => $o->customerId, $atRisk),
        ));

        // Order numbers and the first step, only for orders the to-do names.
        $numbers = [];
        $mainReasons = [];
        foreach ($atRisk as $o) {
            $numbers[$o->orderId] = $o->pancakeOrderId ?? $o->orderId;
        }
        foreach (array_slice($atRisk, 0, 20) as $o) {
            foreach ($this->app->orders->latestRiskAssessment($o->orderId)?->reasons ?? [] as $r) {
                if (($r['points'] ?? 0) > 0 && ($r['explain'] ?? '') !== '') {
                    $mainReasons[$o->orderId] = mb_strtolower(mb_substr($r['explain'], 0, 1)) . mb_substr($r['explain'], 1);
                    break;
                }
            }
        }
        // Orders whose address raises the risk: the address check job.
        $addressOrders = [];
        foreach ($atRisk as $o) {
            $kind = null;
            foreach ($this->app->orders->latestRiskAssessment($o->orderId)?->reasons ?? [] as $r) {
                if (($r['points'] ?? 0) <= 0) {
                    continue;
                }
                if (($r['code'] ?? '') === \Rts\Domain\Risk\ReasonCode::INCOMPLETE_ADDRESS->value) {
                    $kind = 'missing';
                    break;
                }
                if (($r['code'] ?? '') === \Rts\Domain\Risk\ReasonCode::ADDRESS_UNCLEAR->value) {
                    $kind = 'unclear';
                }
            }
            if ($kind === null) {
                continue;
            }
            $sent = $this->app->staffActions->sentByButton($o->orderId, TemplateCategory::ADDRESS_CHECK)[0]['created_at'] ?? null;
            $addressOrders[$o->orderId] = [
                'kind' => $kind,
                'sentAt' => $sent === null ? null : (int) $sent,
                'repliedAt' => $sent === null ? null : $this->app->conversations->findFor($o->customerId, $o->orderId)?->lastInboundAtMillis,
            ];
        }
        $orderIds = array_merge(
            array_map(static fn ($c): string => $c->orderId, $cases),
            array_map(static fn ($r): string => $r->orderId, $changes),
        );
        $shipped = [];
        foreach ($atRisk as $o) {
            if ($o->lifecycleState->isDispatched()) {
                $shipped[$o->orderId] = true;
            }
        }
        foreach (array_unique($orderIds) as $id) {
            if (!isset($numbers[$id])) {
                $order = $this->app->orders->find($id);
                $numbers[$id] = $order?->pancakeOrderId ?? $id;
                if ($order?->lifecycleState->isDispatched() ?? false) {
                    $shipped[$id] = true;
                }
            }
        }
        $role = $this->actor()->role;

        return Response::html(Template::page('dashboard', 'Dashboard', [
            'todo' => TodoList::build(
                $chats,
                $cases,
                $changes,
                $atRisk,
                $numbers,
                $customers,
                $mainReasons,
                $role->canConfigure() ? $this->app->stores->unassignedKeys(20) : [],
                $this->now(),
                $role->canAct(),
                $role->canConfigure(),
                $addressOrders,
                $this->app->conversations->latestInbound(array_map(static fn ($c): string => $c->conversationId, $chats)),
                $this->app->priority->forCustomers(array_merge(
                    array_map(static fn ($c): string => $c->customerId, $chats),
                    array_map(static fn ($c): string => $c->customerId, $cases),
                    array_map(static fn ($o): string => $o->customerId, $atRisk),
                )),
                $shipped,
            ),
            'stateCounts' => $this->app->orders->countsByState(),
            'riskCounts' => $this->app->orders->countsByRiskLevel(),
            'messageCounts' => $this->app->messages->countsByStatus(),
            'showAll' => ($this->queryOf($server)['all'] ?? '') === '1',
            'atRiskTotal' => count($atRisk),
            'customers' => $customers,
            'transport' => $this->app->sms->transportName(),
            'gates' => $this->app->gates->toArray(),
            // Only the two words of the Safety screen (owner, 2026-12-15).
            'live' => $this->app->gates->smsAllowSend && $this->app->gates->smsToAllCustomers,
            'recentTotal' => $today['total'],
        ]));
    }

    /** @param array<string,mixed> $server */
    private function orders(array $params, array $body = [], array $server = []): array
    {
        $query = OrderQuery::fromRequest($this->queryOf($server));
        $result = $this->app->orders->search($query);

        return Response::html(Template::page('orders', 'Orders', [
            'query' => $query,
            'result' => $result,
            'stores' => $this->app->stores->all(),
        ]));
    }

    /** @param array<string,mixed> $server */
    private function order(array $params, array $body = [], array $server = []): array
    {
        $order = $this->app->orders->find($params['orderId'] ?? '');
        if ($order === null) {
            return Response::html(Template::page('not_found', 'Order not found', [
                'path' => '/orders/' . ($params['orderId'] ?? ''),
            ]), 404);
        }

        return Response::html(Template::page('order', 'Order ' . ($order->pancakeOrderId ?? $order->orderId), [
            'order' => $order,
            'customer' => $this->app->customers->find($order->customerId),
            'events' => $this->app->orders->events($order->orderId),
            'assessment' => $this->app->orders->latestRiskAssessment($order->orderId),
            'talk' => $this->app->inbox->forOrder($order->customerId, $order->orderId),
            'runs' => $this->app->automations->runsForOrder($order->orderId),
            'interventions' => $this->app->interventions->forOrder($order->orderId),
            'conversation' => $this->app->conversations->findFor($order->customerId, $order->orderId),
            'storeName' => $this->app->stores->storeNameForOrder($order->orderId),
            'sourceKeys' => $this->app->stores->sourceKeysForOrder($order->orderId),
            'addressFindings' => $order->addressFindings(),
            'gates' => $this->app->gates->toArray(),
            'textLanguage' => $this->app->messaging->languageFor($order),
            'actions' => ($customer = $this->app->customers->find($order->customerId)) !== null
                ? $this->orderActions($customer->customerId, [$order], $order, $this->queryOf($server))
                : null,
            'canConfigure' => $this->actor()->role->canConfigure(),
            'firstText' => $this->app->firstTexts->explain($order, $this->app->clock->now()),
            'conversationLink' => self::threadLink($order->customerId, null),
        ]));
    }

    /** @param array<string,mixed> $server */
    private function customers(array $params = [], array $body = [], array $server = []): array
    {
        $q = $this->queryOf($server);
        $filter = is_string($q['show'] ?? null) ? $q['show'] : '';
        $search = is_string($q['q'] ?? null) ? mb_substr(trim($q['q']), 0, 100) : '';
        $page = max(1, (int) (is_string($q['page'] ?? null) ? $q['page'] : 1));

        return Response::html(Template::page('customers', 'Customers', [
            'list' => $this->app->customerDirectory->list($filter, $search, $page),
            'filter' => array_key_exists($filter, CustomerDirectory::FILTERS) ? $filter : '',
            'search' => $search,
            'page' => $page,
        ]));
    }

    private function customer(array $params): array
    {
        $id = (string) ($params['customerId'] ?? '');
        $stats = $this->app->customerDirectory->one($id);
        $customer = $this->app->customers->find($id);
        if ($stats === null || $customer === null) {
            return Response::html(Template::page('not_found', 'Customer not found', ['path' => '/customers/' . $id]), 404);
        }
        $orders = $this->app->orders->forCustomer($id, 100);
        $storeNames = [];
        foreach ($orders as $o) {
            $name = $this->app->stores->storeNameForOrder($o->orderId);
            if ($name !== null) {
                $storeNames[$o->orderId] = $name;
            }
        }
        $conversations = array_values(array_filter(
            $this->app->conversations->recent(500),
            static fn ($c): bool => $c->customerId === $id,
        ));

        return Response::html(Template::page('customer', $customer->name, [
            'customer' => $customer,
            'stats' => $stats,
            'orders' => $orders,
            'storeNames' => $storeNames,
            'texts' => $this->app->messages->outboxForCustomer($id, 30),
            'conversations' => $conversations,
            'priority' => $this->app->priority->status($id),
            'canAct' => $this->actor()->role->canAct(),
            // Which wording their texts use: by the latest order's province,
            // unless staff chose one.
            'textLanguage' => $orders !== []
                ? $this->app->messaging->languageFor($orders[0])
                : \Rts\Domain\Template\TextLanguage::choose('', '', $customer->textLanguage, $this->app->areaLanguages->all()),
        ]));
    }

    /**
     * Messages: a paged table of customers; a row opens that customer's texts
     * both ways on a page of its own (owner, 2026-12-15). Replaces
     * Conversations and Texts sent.
     */
    private function messages(array $params = [], array $body = [], array $server = []): array
    {
        $query = $this->queryOf($server);
        $tab = (string) ($query['show'] ?? 'all');
        $tab = array_key_exists($tab, MessageInbox::TABS) ? $tab : 'all';
        $search = mb_substr(trim((string) ($query['q'] ?? '')), 0, 80);
        $page = max(1, (int) ($query['page'] ?? 1));
        $chosen = (string) ($query['c'] ?? '');
        $filter = self::messageFilter($query, $this->now());
        if ($chosen === '') {
            $list = $this->app->inbox->list($tab, $search, $page, $filter);

            return Response::html(Template::page('messages', 'Messages', [
                'tab' => $tab,
                'search' => $search,
                'filter' => $filter,
                'list' => $list,
                'counts' => $this->app->messages->countsByStatus(),
                'quarantined' => $this->app->inboundMessages->quarantined(20),
                'outbox' => $tab === 'queued' ? $this->outboxPage($search, $page, ($query['sel'] ?? '') === 'all') : null,
                'canSend' => $this->actor()->role->canConfigure(),
                'canStop' => $this->actor()->role->canAct(),
            ]));
        }

        // One customer's texts, opened from the list, on a page of its own.
        $thread = $this->app->inbox->thread($chosen, (string) ($query['conv'] ?? ''));
        if ($thread === null) {
            return Response::html(Template::page('not_found', 'Customer not found', ['path' => '/messages?c=' . $chosen]), 404);
        }
        $order = $thread['order'];

        return Response::html(Template::page('message_thread', self::customerLabel($thread['customer']) . ' · Messages', [
            'tab' => $tab,
            'search' => $search,
            'filter' => $filter,
            'page' => $page,
            'thread' => $thread,
            'order' => $order,
            'priority' => $this->app->priority->status($thread['customer']->customerId),
            'assessment' => $order !== null ? $this->app->orders->latestRiskAssessment($order->orderId) : null,
            'interventions' => $order !== null ? $this->app->interventions->forOrder($order->orderId) : [],
            'storeName' => $order !== null ? $this->app->stores->storeNameForOrder($order->orderId) : null,
            'gates' => $this->app->gates->toArray(),
            'why' => $this->waitingReasons($thread['items']),
            'actions' => $this->orderActions(
                $thread['customer']->customerId,
                $this->app->orders->forCustomer($thread['customer']->customerId, 20),
                $order,
                $query,
            ),
        ]));
    }

    /**
     * The Messages filters (owner, 2026-12-21): words in a text, a time
     * (today, yesterday, the last 7 days, or between two dates, Manila time)
     * and priority customers only.
     *
     * @param array<string,mixed> $query
     * @return array{words:string, when:string, fromDate:string, toDate:string, from:?int, to:?int, prio:bool}
     */
    public static function messageFilter(array $query, int $nowMillis): array
    {
        $tz = new \DateTimeZone('Asia/Manila');
        $words = mb_substr(trim((string) (is_string($query['words'] ?? null) ? $query['words'] : '')), 0, 60);
        $when = is_string($query['when'] ?? null) && in_array($query['when'], ['today', 'yesterday', '7d', 'range'], true) ? $query['when'] : '';
        $date = static function (mixed $v) use ($tz): ?\DateTimeImmutable {
            if (!is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1) {
                return null;
            }
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v, $tz);

            return $d === false ? null : $d;
        };
        $fromDate = $date($query['from'] ?? null);
        $toDate = $date($query['to'] ?? null);
        if ($when === '' && ($fromDate !== null || $toDate !== null)) {
            $when = 'range';
        }
        $today = (new \DateTimeImmutable('@' . intdiv($nowMillis, 1000)))->setTimezone($tz)->setTime(0, 0);
        $ms = static fn (?\DateTimeImmutable $d): ?int => $d === null ? null : $d->getTimestamp() * 1000;
        [$from, $to] = match ($when) {
            'today' => [$ms($today), null],
            'yesterday' => [$ms($today->modify('-1 day')), $ms($today)],
            '7d' => [$ms($today->modify('-6 days')), null],
            'range' => [$ms($fromDate), $ms($toDate?->modify('+1 day'))],
            default => [null, null],
        };

        return [
            'words' => $words,
            'when' => $when,
            'fromDate' => $fromDate?->format('Y-m-d') ?? '',
            'toDate' => $toDate?->format('Y-m-d') ?? '',
            'from' => $from,
            'to' => $to,
            'prio' => ($query['prio'] ?? '') === '1',
        ];
    }

    /**
     * The action bar of an order or a customer's messages (owner,
     * 2026-12-15): Ask to confirm (the order or the address), Send a saved
     * text, Mark as confirmed. Each opens a panel; the two that text show a
     * preview first.
     *
     * @param list<\Rts\Domain\Order\Order> $orders the customer's orders, newest first
     * @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    private function orderActions(string $customerId, array $orders, ?\Rts\Domain\Order\Order $default, array $query): array
    {
        $open = array_values(array_filter($orders, static fn ($o): bool => !$o->lifecycleState->isTerminal()));
        $byId = [];
        foreach ($orders as $o) {
            $byId[$o->orderId] = $o;
        }
        $asked = (string) ($query['ord'] ?? '');
        $picked = $byId[$asked] ?? ($default !== null && isset($byId[$default->orderId]) ? $default : ($open[0] ?? ($orders[0] ?? null)));
        $pickedOpen = $picked !== null && !$picked->lifecycleState->isTerminal() ? $picked : ($open[0] ?? null);
        $kind = in_array($query['ask'] ?? '', ['order', 'address'], true)
            ? (string) $query['ask']
            : ($pickedOpen !== null && $pickedOpen->addressFindings() !== [] ? 'address' : 'order');
        $do = in_array($query['do'] ?? '', ['ask', 'text', 'mark'], true) ? (string) $query['do'] : null;
        $textPreview = $this->handPreview($query, $customerId);
        $askPreview = $do === 'ask' && isset($query['ask']) && $pickedOpen !== null ? $this->askPreview($pickedOpen, $kind) : null;
        $isOn = fn (TemplateCategory $c): bool => $this->app->templates->activeFor($c, 'fil-PH') !== null
            || $this->app->templates->activeFor($c, 'en-PH') !== null;

        return [
            'orders' => $orders,
            'openOrders' => $open,
            'picked' => $picked?->orderId,
            'pickedOpen' => $pickedOpen?->orderId,
            'askKind' => $kind,
            'askOn' => ['order' => $isOn(TemplateCategory::ORDER_REVIEW), 'address' => $isOn(TemplateCategory::ADDRESS_CHECK)],
            'panel' => $do ?? ($textPreview !== null ? 'text' : null),
            'askPreview' => $askPreview,
            'textPreview' => $textPreview,
            'savedTexts' => $this->savedTexts(),
        ];
    }

    /**
     * What "Ask to confirm" would send for an order, and whether it can go now.
     *
     * @return array{kind:string,orderId:string,ok:bool,body:string,parts:int,problem:string,sent:int,last:?int}
     */
    private function askPreview(\Rts\Domain\Order\Order $order, string $kind): array
    {
        $category = $kind === 'address' ? TemplateCategory::ADDRESS_CHECK : TemplateCategory::ORDER_REVIEW;
        $sent = $this->app->staffActions->sentByButton($order->orderId, $category);
        $last = isset($sent[0]) ? (int) $sent[0]['created_at'] : null;
        $out = ['kind' => $kind, 'orderId' => $order->orderId, 'ok' => false, 'body' => '', 'parts' => 0, 'problem' => '', 'sent' => count($sent), 'last' => $last];
        $template = $this->app->templates->activeFor($category, 'fil-PH') ?? $this->app->templates->activeFor($category, 'en-PH');
        if ($template === null) {
            return ['problem' => 'This text is switched off. A supervisor can switch it on under SMS templates.'] + $out;
        }
        $render = $this->app->messaging->previewForHand($order, $template->templateId);
        if ($render === null || !$render->ok) {
            return ['problem' => \Rts\Application\FirstTexts::plain($render?->failureReason ?? 'that text no longer exists')] + $out;
        }
        $problem = match (true) {
            count($sent) >= StaffActions::MAX_CONFIRMATION_REQUESTS => 'Already asked 3 times. Call the customer instead.',
            $last !== null && $this->now() - $last < StaffActions::CONFIRMATION_REQUEST_GAP_MILLIS => 'Asked less than 12 hours ago. Give the customer time to reply.',
            default => '',
        };

        return ['ok' => true, 'body' => $render->body, 'parts' => $render->segments?->segments ?? 0, 'problem' => $problem] + $out;
    }

    /**
     * The saved texts staff can send by hand: one per text (both wordings
     * share it), without the confirmation request, which has its own button.
     *
     * @return array<string, array{name: string, on: bool}> by template id
     */
    private function savedTexts(): array
    {
        $texts = [];
        foreach ($this->app->templates->all() as $t) {
            if ($t->category->sentByButton() !== null) {
                continue;
            }
            $group = \Rts\Domain\Template\TextLanguage::groupOf($t->templateId);
            if (!isset($texts[$group])) {
                $texts[$group] = ['id' => $t->templateId, 'name' => $t->name, 'on' => $t->enabled];
            } else {
                $texts[$group]['on'] = $texts[$group]['on'] || $t->enabled;
            }
        }
        $out = [];
        foreach ($texts as $text) {
            $out[$text['id']] = ['name' => $text['name'], 'on' => $text['on']];
        }
        uasort($out, static fn (array $a, array $b): int => [!$a['on'], $a['name']] <=> [!$b['on'], $b['name']]);

        return $out;
    }

    /**
     * The text a person picked, as this customer would get it, before it is sent.
     *
     * @param array<string,mixed> $query
     * @return array{templateId: string, orderId: string, ok: bool, body: string, problem: string, parts: int}|null
     */
    private function handPreview(array $query, string $customerId): ?array
    {
        $templateId = (string) ($query['tpl'] ?? '');
        $orderId = (string) ($query['ord'] ?? '');
        if ($templateId === '' || $orderId === '') {
            return null;
        }
        $order = $this->app->orders->find($orderId);
        if ($order === null || $order->customerId !== $customerId) {
            return null;
        }
        $render = $this->app->messaging->previewForHand($order, $templateId);
        if ($render === null) {
            return ['templateId' => $templateId, 'orderId' => $orderId, 'ok' => false, 'body' => '', 'problem' => 'That text no longer exists.', 'parts' => 0];
        }

        return [
            'templateId' => $templateId,
            'orderId' => $orderId,
            'ok' => $render->ok,
            'body' => $render->ok ? $render->body : '',
            'problem' => $render->ok ? '' : \Rts\Application\FirstTexts::plain($render->failureReason),
            'parts' => $render->segments?->segments ?? 0,
        ];
    }

    /**
     * Why each of a customer's waiting texts has not gone yet, by message id.
     *
     * @param list<array<string,mixed>> $items
     * @return array<string,string>
     */
    private function waitingReasons(array $items): array
    {
        $why = [];
        foreach ($items as $item) {
            if (!$item['in'] && ($item['row']['status'] ?? '') === 'QUEUED') {
                $why[(string) $item['row']['message_id']] = $this->app->queuedTexts->reasonFor($item['row'], $this->now());
            }
        }

        return $why;
    }

    /**
     * The Outbox as a list of texts, for the batch actions.
     *
     * @return array<string,mixed>
     */
    private function outboxPage(string $search, int $page, bool $selectAll): array
    {
        $per = MessageInbox::PER_PAGE;
        $first = $this->app->messages->outboxQueue($search, $per, 0);
        $pages = max(1, (int) ceil($first['total'] / $per));
        $page = min($page, $pages);
        $result = $page === 1 ? $first : $this->app->messages->outboxQueue($search, $per, ($page - 1) * $per);
        $now = $this->now();
        $rows = array_map(fn (array $r): array => $r + ['why' => $this->app->queuedTexts->reasonFor($r, $now)], $result['rows']);
        $config = new \Rts\Domain\Gateway\GatewayConfig();

        return [
            'rows' => $rows,
            'total' => $result['total'],
            'page' => $page,
            'pages' => $pages,
            'selectAll' => $selectAll,
            'phone' => $this->phoneSeen(),
            // The phone's own pace, so "On the phone" is not a mystery.
            'pace' => ['parts' => $config->sendWindowMax, 'minutes' => intdiv($config->sendWindowSeconds, 60)],
        ];
    }

    /** When the sending phone last checked in, or null when none is set up. */
    private function phoneSeen(): ?array
    {
        $latest = null;
        foreach ($this->app->gateway->devices(20) as $d) {
            if ($d->deviceStatus === \Rts\Domain\Gateway\DeviceStatus::ACTIVE && $d->lastHeartbeatAtMillis !== null) {
                $latest = max($latest ?? 0, $d->lastHeartbeatAtMillis);
            }
        }
        if ($latest === null) {
            return $this->app->currentTransport() === 'GATEWAY' ? ['at' => null, 'online' => false] : null;
        }

        return ['at' => $latest, 'online' => $this->now() - $latest < 10 * 60 * 1000];
    }

    /** @param array<string,mixed> $server */
    private function templatesScreen(array $params = [], array $body = [], array $server = []): array
    {
        // One card per text, holding its Tagalog and English wordings
        // (owner, 2026-12-15).
        $groups = [];
        foreach ($this->app->templates->all() as $t) {
            $key = \Rts\Domain\Template\TextLanguage::groupOf($t->templateId);
            $groups[$key] ??= ['key' => $key, 'name' => $t->name, 'category' => $t->category, 'wordings' => [], 'enabled' => false, 'previews' => []];
            $groups[$key]['wordings'][$t->language] = $t;
            $groups[$key]['previews'][$t->language] = StaffActions::previewTemplate($t);
            $groups[$key]['enabled'] = $groups[$key]['enabled'] || $t->enabled;
        }
        foreach ($groups as $key => $g) {
            $first = $g['wordings'][\Rts\Domain\Template\TextLanguage::TAGALOG] ?? reset($g['wordings']);
            $groups[$key]['first'] = $first;
            $groups[$key]['name'] = $first->name;
            $senders = $this->app->staffActions->automationsSending($first);
            $groups[$key]['usedBy'] = array_map(static fn ($a): string => $a->name, $senders);
            $groups[$key]['usedByOn'] = array_values(array_map(static fn ($a): string => $a->name, array_filter($senders, static fn ($a): bool => $a->enabled)));
        }
        $q = $this->queryOf($server);
        $text = static fn (string $k, string $default): string => is_string($q[$k] ?? null) ? mb_substr($q[$k], 0, 1000) : $default;
        $draft = [
            'open' => isset($q['new']),
            'name' => mb_substr($text('name', ''), 0, 60),
            'tagalog' => $text('tagalog', '{{store_name}}: Hello {{customer_name}}, '),
            'english' => $text('english', '{{store_name}}: Hello {{customer_name}}, '),
            'enabled' => !isset($q['new']) || ($q['enabled'] ?? '') === '1',
        ];
        $draftPreview = [];
        if (isset($q['preview'])) {
            foreach (['fil-PH' => $draft['tagalog'], 'en-PH' => $draft['english']] as $language => $wording) {
                if (trim($wording) === '' || trim($wording) === '{{store_name}}: Hello {{customer_name}},') {
                    continue;
                }
                $draftPreview[$language] = StaffActions::previewTemplate(new \Rts\Domain\Template\SmsTemplate(
                    'tpl_c_preview', \Rts\Domain\Template\TemplateCategory::CUSTOM, $draft['name'], '', $language, $wording,
                    array_map(static fn (string $v) => \Rts\Domain\Template\TemplateVariable::required($v), array_keys(StaffActions::CUSTOM_VARIABLES)),
                    \Rts\Domain\Template\MessageClass::TRANSACTIONAL, \Rts\Domain\Template\ExpectedReplyContext::NONE, true, 480, 1, 0, 0, '',
                ));
            }
        }

        return Response::html(Template::page('templates', 'SMS templates', [
            'groups' => array_values($groups),
            'draft' => $draft,
            'draftPreview' => $draftPreview,
            'variables' => StaffActions::CUSTOM_VARIABLES,
            'canEdit' => $this->actor()->role->canConfigure(),
            'removed' => count($this->app->staffActions->deletedForGood(\Rts\Infrastructure\Persistence\RemovedDefaults::TEXT)),
            'bin' => $this->app->recycleBin->all(\Rts\Infrastructure\Persistence\RecycleBin::TEXT),
            'areas' => $this->app->areaLanguages->all(),
        ]));
    }

    private function postNewTemplate(array $params, array $body): array
    {
        $name = mb_substr((string) ($body['name'] ?? ''), 0, 100);
        $tagalog = mb_substr((string) ($body['tagalog'] ?? ''), 0, 1000);
        $english = mb_substr((string) ($body['english'] ?? ''), 0, 1000);
        $enabled = ($body['enabled'] ?? '') === '1';
        $keep = ['new' => '1', 'name' => $name, 'tagalog' => $tagalog, 'english' => $english, 'enabled' => $enabled ? '1' : '0'];
        if (($body['do'] ?? '') === 'preview') {
            return $this->redirect('/templates?' . http_build_query($keep + ['preview' => '1']));
        }
        // A box left with only the greeting it started with counts as empty.
        $starter = '{{store_name}}: Hello {{customer_name}},';
        $result = $this->app->staffActions->createTemplate(
            $this->actor(),
            $name,
            trim($tagalog) === $starter ? '' : $tagalog,
            trim($english) === $starter ? '' : $english,
            $enabled,
            $this->now(),
        );
        if (!$result->ok) {
            return $this->redirect('/templates?' . http_build_query($keep), $result);
        }

        return $this->redirect('/templates', $result);
    }

    private function postDeleteTemplate(array $params, array $body): array
    {
        $result = ($body['confirm'] ?? '') === 'yes'
            ? $this->app->staffActions->deleteTemplate($this->actor(), (string) ($params['templateId'] ?? ''), $this->now())
            : ActionResult::refused('Tick the box to confirm.');

        return $this->redirect('/templates', $result);
    }

    private function postDeleteWording(array $params, array $body): array
    {
        $result = ($body['confirm'] ?? '') === 'yes'
            ? $this->app->staffActions->deleteWording($this->actor(), (string) ($params['templateId'] ?? ''), $this->now())
            : ActionResult::refused('Tick the box to confirm.');

        return $this->redirect('/templates', $result);
    }

    private function postWording(array $params, array $body): array
    {
        $id = (string) ($params['templateId'] ?? '');
        $language = (string) ($body['language'] ?? '');
        $text = mb_substr((string) ($body['body'] ?? ''), 0, 1000);
        $back = '/templates/' . rawurlencode($id) . '?' . http_build_query(['add' => $language, 'draft' => $text]);
        if (($body['do'] ?? '') === 'preview') {
            return $this->redirect($back);
        }
        $result = $this->app->staffActions->addWording($this->actor(), $id, $language, $text, $this->now());

        return $result->ok ? $this->redirect('/templates', $result) : $this->redirect($back, $result);
    }

    private function postRestoreTemplates(array $params, array $body): array
    {
        return $this->redirect('/templates', $this->app->staffActions->restoreRemoved(
            $this->actor(), \Rts\Infrastructure\Persistence\RemovedDefaults::TEXT, $this->now()));
    }

    private function postAreaLanguage(array $params, array $body): array
    {
        return $this->redirect('/templates', $this->app->staffActions->setAreaLanguage(
            $this->actor(), (string) ($body['area'] ?? ''), (string) ($body['language'] ?? ''), $this->now()));
    }

    private function postBinRestore(array $params, array $body): array
    {
        return $this->back($body, '/templates', $this->app->staffActions->restoreFromBin($this->actor(), (string) ($params['binId'] ?? ''), $this->now()));
    }

    private function postBinDelete(array $params, array $body): array
    {
        $result = ($body['confirm'] ?? '') === 'yes'
            ? $this->app->staffActions->deleteForever($this->actor(), (string) ($params['binId'] ?? ''), $this->now())
            : ActionResult::refused('Tick the box to confirm.');

        return $this->back($body, '/templates', $result);
    }

    private function postRestoreAutomations(array $params, array $body): array
    {
        return $this->redirect('/automations', $this->app->staffActions->restoreRemoved(
            $this->actor(), \Rts\Infrastructure\Persistence\RemovedDefaults::AUTOMATION, $this->now()));
    }

    private function postCustomerLanguage(array $params, array $body): array
    {
        $id = (string) ($params['customerId'] ?? '');
        $result = $this->app->staffActions->setCustomerLanguage($this->actor(), $id, (string) ($body['language'] ?? ''), $this->now());

        return $this->back($body, '/customers/' . rawurlencode($id), $result);
    }

    private function postCustomerPriority(array $params, array $body): array
    {
        $id = (string) ($params['customerId'] ?? '');
        $result = $this->app->staffActions->setCustomerPriority($this->actor(), $id, (string) ($body['choice'] ?? ''), $this->now());

        return $this->back($body, '/customers/' . rawurlencode($id), $result);
    }

    private function postNewAutomation(array $params, array $body): array
    {
        $result = $this->app->staffActions->createAutomation(
            $this->actor(),
            mb_substr((string) ($body['name'] ?? ''), 0, 100),
            (string) ($body['trigger'] ?? ''),
            (string) ($body['template_id'] ?? ''),
            ($body['enabled'] ?? '') === '1',
            $this->now(),
        );
        if (!$result->ok) {
            return $this->redirect('/automations?' . http_build_query(['new' => '1']), $result);
        }

        return $this->redirect('/automations/' . rawurlencode($result->id), $result);
    }

    private function postDeleteAutomation(array $params, array $body): array
    {
        $result = ($body['confirm'] ?? '') === 'yes'
            ? $this->app->staffActions->deleteAutomation($this->actor(), (string) ($params['automationId'] ?? ''), $this->now())
            : ActionResult::refused('Tick the box to confirm.');

        return $result->ok ? $this->redirect('/automations', $result) : $this->redirect('/automations/' . rawurlencode((string) ($params['automationId'] ?? '')), $result);
    }

    /** @param array<string,mixed> $server */
    private function templateEdit(array $params, array $body = [], array $server = []): array
    {
        $template = $this->app->templates->find($params['templateId'] ?? '');
        if ($template === null) {
            return Response::html(Template::page('not_found', 'Template not found', ['path' => '/templates']), 404);
        }
        $q = $this->queryOf($server);
        $draft = is_string($q['draft'] ?? null) ? mb_substr($q['draft'], 0, 1000) : null;
        $add = is_string($q['add'] ?? null) && isset(\Rts\Domain\Template\TextLanguage::ALL[$q['add']])
            && $q['add'] !== $template->language ? $q['add'] : null;
        $siblings = $this->app->staffActions->wordingsOf($template->templateId);
        $variables = $template->category === \Rts\Domain\Template\TemplateCategory::CUSTOM
            ? array_map(static fn (string $v, string $what) => \Rts\Domain\Template\TemplateVariable::required($v, $what), array_keys(StaffActions::CUSTOM_VARIABLES), StaffActions::CUSTOM_VARIABLES)
            : $template->variables;
        $previewOf = $add === null ? $template : new \Rts\Domain\Template\SmsTemplate(
            'tpl_preview', $template->category, $template->name, '', $add, '', $variables, $template->messageClass,
            $template->expectedReplyContext, true, $template->maxLength, 1, 0, 0, '',
        );
        if ($add !== null && $draft === null) {
            $draft = '{{store_name}}: Hello {{customer_name}}, ';
        }

        return Response::html(Template::page('template_edit', 'Edit template', [
            'template' => $template,
            'draft' => $draft,
            'add' => $add,
            'variables' => $variables,
            'siblings' => $siblings,
            'preview' => StaffActions::previewTemplate($previewOf, $draft),
        ]));
    }

    /** @param array<string,mixed> $server */
    private function automations(array $params = [], array $body = [], array $server = []): array
    {
        // In the order an order lives through them, not alphabetically.
        $journey = array_flip(array_keys(AutomationRules::WHEN));
        $automations = $this->app->automations->all();
        usort($automations, static fn ($x, $y): int => [$journey[$x->trigger->value] ?? 99, $x->priority, $x->automationId]
            <=> [$journey[$y->trigger->value] ?? 99, $y->priority, $y->automationId]);

        return Response::html(Template::page('automations', 'Automations', [
            'automations' => $automations,
            'keywords' => $this->app->replyKeywords->all(),
            'runs' => $this->app->automations->recentRuns(30),
            'counts' => $this->app->automations->outcomeCountsSince($this->now() - 30 * 86_400_000),
            'templateNames' => $this->templateNames(),
            'storeNames' => $this->storeNames(),
            'canEdit' => $this->actor()->role->canConfigure(),
            'templates' => $this->sendableTexts(),
            'creatable' => StaffActions::CREATABLE_TRIGGERS,
            'openNew' => isset($this->queryOf($server)['new']),
            'removed' => count($this->app->staffActions->deletedForGood(\Rts\Infrastructure\Persistence\RemovedDefaults::AUTOMATION)),
            'bin' => $this->app->recycleBin->all(\Rts\Infrastructure\Persistence\RecycleBin::AUTOMATION),
        ]));
    }

    /** @param array<string,mixed> $server */
    private function automationEdit(array $params, array $body = [], array $server = []): array
    {
        $a = $this->app->automations->find((string) ($params['automationId'] ?? ''));
        if ($a === null) {
            return Response::html(Template::page('not_found', 'Automation not found', ['path' => '/automations/' . ($params['automationId'] ?? '')]), 404);
        }
        // "Try it on an order": every rule checked against a real order, nothing sent.
        $raw = $this->queryOf($server)['test'] ?? '';
        $testQuery = is_string($raw) ? mb_substr(trim($raw), 0, 60) : '';
        $test = null;
        if ($testQuery !== '') {
            $orderId = $this->app->search->exactOrder($testQuery);
            $order = $orderId === null ? null : $this->app->orders->find($orderId);
            $test = $order === null
                ? ['found' => false]
                : ['found' => true, 'order' => $order, 'results' => $this->app->engine->check($a, $order)];
        }

        return Response::html(Template::page('automation_edit', $a->name, [
            'automation' => $a,
            'form' => AutomationRules::formFrom($a->conditions),
            'stores' => $this->app->stores->all(),
            'templateNames' => $this->templateNames(),
            'storeNames' => $this->storeNames(),
            'canEdit' => $this->actor()->role->canConfigure(),
            'testQuery' => $testQuery,
            'test' => $test,
        ]));
    }

    private function postAutomation(array $params, array $body): array
    {
        $id = (string) ($params['automationId'] ?? '');
        $result = $this->app->staffActions->saveAutomation($this->actor(), $id, $body, $this->now());

        return $this->back($body, '/automations/' . rawurlencode($id), $result);
    }

    /**
     * One entry per text an automation may send (both wordings are one
     * text): the Tagalog wording's record when there is one.
     *
     * @return list<\Rts\Domain\Template\SmsTemplate>
     */
    private function sendableTexts(): array
    {
        $texts = [];
        foreach ($this->app->templates->all() as $t) {
            if ($t->expectedReplyContext !== \Rts\Domain\Template\ExpectedReplyContext::NONE) {
                continue;
            }
            $key = \Rts\Domain\Template\TextLanguage::groupOf($t->templateId);
            if (!isset($texts[$key]) || $t->language === \Rts\Domain\Template\TextLanguage::TAGALOG) {
                $texts[$key] = $t; // both wordings switch on and off together
            }
        }

        return array_values($texts);
    }

    /** @return array<string,string> template category, and template id, => the name staff know it by */
    private function templateNames(): array
    {
        $names = [];
        foreach ($this->app->templates->all() as $t) {
            $names[$t->category->value] ??= $t->name;
            $names[$t->templateId] = $t->name;
        }

        return $names;
    }

    /** @return array<string,string> store id => name */
    private function storeNames(): array
    {
        $names = [];
        foreach ($this->app->stores->all() as $s) {
            $names[$s->storeId] = $s->name;
        }

        return $names;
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
        $queue = $this->app->interventionService->queue(100);
        $orders = [];
        foreach ($queue as $i) {
            $orders[$i->orderId] ??= $this->app->orders->find($i->orderId);
        }

        return Response::html(Template::page('interventions', 'Cases', [
            'queue' => $queue,
            'orders' => $orders,
            'counts' => $this->app->interventions->countsByStatus(),
            'customers' => $this->customerIndex(array_map(static fn ($i): string => $i->customerId, $queue)),
            'now' => $this->now(),
        ]));
    }

    /** @param array<string,mixed> $server */
    /** The old Conversations list: now the Messages screen, same tab. */
    private function conversations(array $params, array $body = [], array $server = []): array
    {
        $show = (string) ($this->queryOf($server)['show'] ?? 'attention');

        return Response::redirect('/messages' . (in_array($show, ['attention', 'waiting'], true) ? '?show=' . $show : ''));
    }

    /** An old conversation link: the customer's thread on the Messages screen. */
    private function conversation(array $params): array
    {
        $conversation = $this->app->conversations->find($params['conversationId'] ?? '');
        if ($conversation === null) {
            return Response::html(Template::page('not_found', 'Conversation not found', [
                'path' => '/conversations/' . ($params['conversationId'] ?? ''),
            ]), 404);
        }

        return Response::redirect(self::threadLink($conversation->customerId, $conversation->conversationId));
    }

    /** Where one customer's texts are shown. */
    public static function threadLink(string $customerId, ?string $conversationId = null): string
    {
        return '/messages?' . http_build_query(array_filter(['c' => $customerId, 'conv' => $conversationId], static fn ($v): bool => $v !== null && $v !== ''));
    }

    /** The approval queue: proposals waiting for a person. */
    private function changes(): array
    {
        $queue = $this->app->changes->queue(100);

        return Response::html(Template::page('changes', 'Corrections', [
            'queue' => $queue,
            'counts' => $this->app->changeRequests->countsByStatus(),
            'audit' => $this->app->changeAudit->recent(30),
            'customers' => $this->customerIndex(array_map(static fn ($r): string => $r->customerId, $queue)),
        ]));
    }

    private function storesScreen(): array
    {
        return Response::html(Template::page('stores', 'Stores', [
            'stores' => $this->app->stores->all(),
            'unassigned' => $this->app->stores->unassignedKeys(100),
            'keyCounts' => $this->app->stores->orderCountsByKey(),
        ]));
    }

    /**
     * What clearing one page's stored orders would do, before anything is
     * cleared. Admin only.
     *
     * @param array<string,mixed> $server
     */
    private function clearSourceScreen(array $params, array $body = [], array $server = []): array
    {
        if (!$this->actor()->role->canAdminister()) {
            return Response::html(Template::page('forbidden', 'Not allowed', ['what' => 'Only an admin can clear stored orders.']), 403);
        }
        $key = $this->queryOf($server)['key'] ?? '';
        $key = is_string($key) ? $key : '';
        if (!array_key_exists($key, $this->app->stores->orderCountsByKey())) {
            return Response::html(Template::page('not_found', 'Page not found', ['path' => '/stores']), 404);
        }

        return Response::html(Template::page('store_clear', 'Clear stored orders', [
            'key' => $key,
            'preview' => $this->app->sourcePurge->preview([$key]),
        ]));
    }

    private function staffScreen(): array
    {
        if (!$this->actor()->role->canAdminister()) {
            return Response::html(Template::page('forbidden', 'Not allowed', ['what' => 'Staff accounts are managed by an admin.']), 403);
        }

        return Response::html(Template::page('staff', 'Staff accounts', [
            'staff' => $this->app->staff->all(),
            'me' => $this->actor(),
            'minLength' => StaffAuth::MIN_PASSWORD_LENGTH,
        ]));
    }

    private function accountScreen(): array
    {
        return Response::html(Template::page('account', 'My account', [
            'me' => $this->actor(),
            'minLength' => StaffAuth::MIN_PASSWORD_LENGTH,
        ]));
    }

    private function activityScreen(): array
    {
        if (!$this->actor()->role->canConfigure()) {
            return Response::html(Template::page('forbidden', 'Not allowed', ['what' => 'The activity log is for supervisors and admins.']), 403);
        }

        return Response::html(Template::page('activity', 'Activity log', [
            'entries' => $this->app->staffAudit->recent(300),
        ]));
    }

    // --- buttons --------------------------------------------------------

    private function postRequestConfirmation(array $params, array $body): array
    {
        $id = (string) ($params['orderId'] ?? '');
        $result = $this->app->staffActions->requestConfirmation($this->actor(), $id, $this->now());

        return $this->back($body, '/orders/' . rawurlencode($id), $result);
    }

    private function postAddressCheck(array $params, array $body): array
    {
        $id = (string) ($params['orderId'] ?? '');
        $result = $this->app->staffActions->requestAddressCheck($this->actor(), $id, $this->now());

        return $this->back($body, '/orders/' . rawurlencode($id), $result);
    }

    private function postKeyword(array $params, array $body): array
    {
        $result = $this->app->staffActions->addKeyword($this->actor(), (string) ($body['phrase'] ?? ''), (string) ($body['meaning'] ?? ''), $this->now());

        return $this->back($body, '/automations', $result);
    }

    private function postRemoveKeyword(array $params, array $body): array
    {
        $result = $this->app->staffActions->removeKeyword($this->actor(), (string) ($params['keywordId'] ?? ''), $this->now());

        return $this->back($body, '/automations', $result);
    }


    private function postSendSavedText(array $params, array $body): array
    {
        $id = (string) ($params['orderId'] ?? '');
        $result = $this->app->staffActions->sendSavedText($this->actor(), $id, (string) ($body['template_id'] ?? ''), $this->now());

        return $this->back($body, '/orders/' . rawurlencode($id), $result);
    }

    private function postRecordConfirmation(array $params, array $body): array
    {
        $id = (string) ($params['orderId'] ?? '');
        $result = $this->app->staffActions->recordConfirmation($this->actor(), $id, (string) ($body['how'] ?? 'call'), $this->now());

        return $this->back($body, '/orders/' . rawurlencode($id), $result);
    }

    private function postReply(array $params, array $body): array
    {
        $id = (string) ($params['conversationId'] ?? '');
        $result = $this->app->staffActions->reply($this->actor(), $id, mb_substr((string) ($body['text'] ?? ''), 0, 1000), $this->now());

        $c = $this->app->conversations->find($id);

        return $this->back($body, $c !== null ? self::threadLink($c->customerId, $c->conversationId) : '/messages', $result);
    }

    /** A text to a customer who has not texted us yet: starts the conversation. */
    private function postCustomerReply(array $params, array $body): array
    {
        $id = (string) ($params['customerId'] ?? '');
        $result = $this->app->staffActions->replyToCustomer($this->actor(), $id, mb_substr((string) ($body['text'] ?? ''), 0, 1000), $this->now());

        return $this->back($body, self::threadLink($id), $result);
    }

    private function postOutboxBatch(array $params, array $body): array
    {
        $ids = $body['ids'] ?? [];
        if (($body['every'] ?? '') === '1') {
            // Every text in the Outbox the search shows, not just this page.
            $ids = array_map(static fn (array $r): string => (string) $r['message_id'],
                $this->app->messages->outboxQueue(mb_substr((string) ($body['q'] ?? ''), 0, 80), 5000, 0)['rows']);
        }

        return $this->back($body, '/messages?show=queued', $this->app->staffActions->outboxBatch(
            $this->actor(),
            (string) ($body['do'] ?? ''),
            is_array($ids) ? array_values(array_map('strval', array_filter($ids, 'is_string'))) : [],
            $this->now(),
        ));
    }

    private function postConversationState(array $params, array $body): array
    {
        $id = (string) ($params['conversationId'] ?? '');
        $result = $this->app->staffActions->setConversationState($this->actor(), $id, ($body['resolved'] ?? '') === '1', $this->now());

        $c = $this->app->conversations->find($id);

        return $this->back($body, $c !== null ? self::threadLink($c->customerId, $c->conversationId) : '/messages', $result);
    }

    private function postOptOut(array $params, array $body): array
    {
        $result = ($body['confirm'] ?? '') === 'yes'
            ? $this->app->staffActions->optOut($this->actor(), (string) ($params['customerId'] ?? ''), $this->now())
            : ActionResult::refused('Tick the box to confirm the customer asked to stop receiving texts.');

        return $this->back($body, '/customers', $result);
    }

    private function postCloseIntervention(array $params, array $body): array
    {
        $result = $this->app->staffActions->closeIntervention(
            $this->actor(),
            (string) ($params['interventionId'] ?? ''),
            ($body['outcome'] ?? '') !== 'failed',
            mb_substr((string) ($body['note'] ?? ''), 0, 300),
            $this->now(),
        );

        return $this->back($body, '/interventions', $result);
    }

    private function postTemplate(array $params, array $body): array
    {
        $id = (string) ($params['templateId'] ?? '');
        if (!array_key_exists('body', $body) && array_key_exists('enabled', $body)) {
            // The switch on the list: on or off, wording untouched.
            return $this->redirect('/templates', $this->app->staffActions->setTemplateEnabled($this->actor(), $id, $body['enabled'] === '1', $this->now()));
        }
        $text = mb_substr((string) ($body['body'] ?? ''), 0, 1000);
        if (($body['do'] ?? '') === 'preview') {
            return $this->redirect('/templates/' . rawurlencode($id) . '?' . http_build_query(['draft' => $text]));
        }
        $result = $this->app->staffActions->editTemplate($this->actor(), $id, $text, ($body['enabled'] ?? '') === '1', $this->now());
        if (!$result->ok) {
            return $this->redirect('/templates/' . rawurlencode($id) . '?' . http_build_query(['draft' => $text]), $result);
        }

        return $this->redirect('/templates', $result);
    }

    private function postStore(array $params, array $body): array
    {
        $result = $this->app->staffActions->saveStore(
            $this->actor(),
            is_string($body['store_id'] ?? null) ? $body['store_id'] : null,
            mb_substr((string) ($body['name'] ?? ''), 0, 100),
            $this->now(),
        );

        return $this->redirect('/stores', $result);
    }

    private function postLinkSource(array $params, array $body): array
    {
        $result = $this->app->staffActions->linkSource(
            $this->actor(),
            mb_substr((string) ($body['key'] ?? ''), 0, 120),
            (string) ($body['store_id'] ?? ''),
            $this->now(),
        );

        return $this->redirect('/stores', $result);
    }

    private function postStorePrivate(array $params, array $body): array
    {
        $result = $this->app->staffActions->setStoreHidesItems(
            $this->actor(),
            (string) ($params['storeId'] ?? ''),
            ($body['hide'] ?? '') === '1',
            $this->now(),
        );

        return $this->redirect('/stores', $result);
    }

    private function postDeleteStore(array $params, array $body): array
    {
        $result = ($body['confirm'] ?? '') === 'yes'
            ? $this->app->staffActions->deleteStore($this->actor(), (string) ($params['storeId'] ?? ''), $this->now())
            : ActionResult::refused('Tick the box to confirm.');

        return $this->redirect('/stores', $result);
    }

    private function postClearSource(array $params, array $body): array
    {
        $key = is_string($body['key'] ?? null) ? $body['key'] : '';
        $result = ($body['confirm'] ?? '') === 'yes'
            ? $this->app->staffActions->clearSourceOrders($this->actor(), $key, $this->now())
            : ActionResult::refused('Tick the box to confirm.');

        return $this->redirect('/stores', $result);
    }

    private function postAddStaff(array $params, array $body): array
    {
        $result = $this->app->staffActions->addStaff(
            $this->actor(),
            mb_substr((string) ($body['email'] ?? ''), 0, 254),
            (string) ($body['role'] ?? ''),
            mb_substr((string) ($body['password'] ?? ''), 0, 1024),
            $this->now(),
        );

        return $this->redirect('/staff', $result);
    }

    private function postUpdateStaff(array $params, array $body): array
    {
        $result = $this->app->staffActions->updateStaff(
            $this->actor(),
            (string) ($params['staffId'] ?? ''),
            (string) ($body['role'] ?? ''),
            ($body['active'] ?? '') === '1',
            $this->now(),
        );

        return $this->redirect('/staff', $result);
    }

    private function postResetPassword(array $params, array $body): array
    {
        $result = $this->app->staffActions->resetStaffPassword(
            $this->actor(),
            (string) ($params['staffId'] ?? ''),
            mb_substr((string) ($body['password'] ?? ''), 0, 1024),
            $this->now(),
        );

        return $this->redirect('/staff', $result);
    }

    private function postOwnPassword(array $params, array $body): array
    {
        $new = mb_substr((string) ($body['new'] ?? ''), 0, 1024);
        $result = $new !== (string) ($body['repeat'] ?? '')
            ? ActionResult::refused('The two new passwords are not the same.')
            : $this->app->staffActions->changeOwnPassword($this->actor(), mb_substr((string) ($body['current'] ?? ''), 0, 1024), $new, $this->now());
        if ($result->ok) {
            // Changing the password ended every session, this one included.
            return ['status' => 302, 'body' => '', 'headers' => ['Location' => '/login', 'Set-Cookie' => StaffAuth::clearCookieHeader()]];
        }

        return $this->redirect('/account', $result);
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

    /** @param array<string,mixed> $server */
    private function searchScreen(array $params = [], array $body = [], array $server = []): array
    {
        $raw = $this->queryOf($server)['q'] ?? '';
        $q = is_string($raw) ? mb_substr(trim($raw), 0, SmartSearch::MAX_QUERY) : '';
        // An exact order number or J&T tracking number goes straight to the order.
        $exact = $this->app->search->exactOrder($q);
        if ($exact !== null) {
            return ['status' => 302, 'body' => '', 'headers' => ['Location' => '/orders/' . rawurlencode($exact)] + self::STAFF_HEADERS];
        }

        return Response::html(Template::page('search', $q === '' ? 'Search' : 'Search: ' . $q, [
            'q' => $q,
            'found' => $this->app->search->find($q),
        ]));
    }

    private function safety(): array
    {
        $gates = $this->app->currentGates();
        $role = $this->actor()->role;
        $numbers = array_map(static fn (string $n): array => [
            'id' => StaffActions::numberId($n),
            'masked' => \Rts\Domain\Order\PhoneNumber::mask($n),
        ], $gates->recipientAllowlist);
        $now = $this->now();
        $outstanding = $this->app->gatewayQueue->outstandingCountsByDevice($now);
        $devices = array_map(static function ($d) use ($outstanding, $now): array {
            $seen = $d->lastHeartbeatAtMillis;
            return [
                'label' => $d->label,
                'status' => $d->deviceStatus->value,
                'number' => \Rts\Domain\Order\PhoneNumber::mask($d->registeredMsisdn),
                'carrier' => (string) ($d->lastCarrierName ?? ''),
                'app' => $d->appVersion,
                'android' => $d->androidVersion,
                'lastSeen' => $seen,
                // The phone checks in every minute or two while it is running.
                'online' => $seen !== null && $now - $seen < 10 * 60 * 1000,
                'waiting' => (int) ($outstanding[$d->deviceId] ?? 0),
            ];
        }, $this->app->gateway->devices(20));

        return Response::html(Template::page('safety', 'Safety switches', [
            'gates' => $gates->toArray(),
            'sendingOn' => $gates->smsAllowSend,
            'readsOn' => $gates->pancakeAllowReads,
            'allCustomers' => $gates->smsToAllCustomers,
            'numbers' => $numbers,
            'transport' => $this->app->currentTransport(),
            'stored' => $this->app->gateSettings->stored(),
            'messageCounts' => $this->app->messages->countsByStatus(),
            'devices' => $devices,
            'history' => $this->app->staffAudit->recentForAction('SAFETY_SWITCH', 12),
            'canClose' => $role->canConfigure(),
            'canOpen' => $role->canAdminister(),
            'now' => $now,
        ]));
    }

    private function postSafetySwitch(array $params, array $body): array
    {
        $name = is_string($body['switch'] ?? null) ? $body['switch'] : '';
        $value = is_string($body['value'] ?? null) ? $body['value'] : '';
        // Texting customers is confirmed by typing it, not by a tick.
        $confirmed = $name === GateSettings::SMS_RECIPIENT_SCOPE
            ? strtoupper(trim((string) ($body['confirm_text'] ?? ''))) === 'CUSTOMERS'
            : ($body['confirm'] ?? '') === 'yes';
        $result = $this->app->staffActions->setSafetySwitch($this->actor(), $name, $value, $confirmed, $this->now());
        if (!$result->ok && $name === GateSettings::SMS_RECIPIENT_SCOPE && !$confirmed && $value === Gates::SCOPE_ALL_CUSTOMERS) {
            $result = ActionResult::refused('Nothing changed. Type CUSTOMERS in the box to confirm.');
        }

        return $this->redirect('/safety', $result);
    }

    private function postTextMode(array $params, array $body): array
    {
        $mode = is_string($body['mode'] ?? null) ? $body['mode'] : '';
        $confirmed = strtoupper(trim((string) ($body['confirm_text'] ?? ''))) === 'LIVE';

        return $this->redirect('/safety', $this->app->staffActions->setTextMode($this->actor(), $mode, $confirmed, $this->now()));
    }

    private function postSafetyNumber(array $params, array $body): array
    {
        $result = is_string($body['remove'] ?? null)
            ? $this->app->staffActions->removeStaffNumber($this->actor(), $body['remove'], $this->now())
            : $this->app->staffActions->addStaffNumber($this->actor(), mb_substr((string) ($body['number'] ?? ''), 0, 40), $this->now());

        return $this->redirect('/safety', $result);
    }

    /**
     * A button's handler, run only for a request this site's own page sent:
     * same origin, and the session's CSRF token in the form.
     */
    private function guarded(callable $handler): callable
    {
        return function (array $params, array $body = [], array $server = [], string $rawBody = '') use ($handler): array {
            $session = $this->signedIn['session'] ?? null;
            $csrf = is_string($body['csrf'] ?? null) ? $body['csrf'] : '';
            if ($session === null || !StaffAuth::isSameOrigin($server) || !hash_equals($session->csrfToken, $csrf)) {
                return Response::html(Template::page('forbidden', 'Not allowed', [
                    'what' => 'The request did not come from this site, or the page was open too long. Go back, reload, and try again.',
                ]), 403);
            }

            return $handler($params, $body, $server, $rawBody);
        };
    }

    private function actor(): \Rts\Domain\Staff\StaffUser
    {
        $user = $this->signedIn['user'] ?? null;
        if ($user === null) {
            throw new \LogicException('a staff handler ran without a signed-in user');
        }

        return $user;
    }

    /** Back to where the button was, if that is a page on this site. */
    private function back(array $body, string $default, ActionResult $result): array
    {
        $to = is_string($body['back'] ?? null) ? $body['back'] : '';
        if (preg_match('~^/[A-Za-z0-9/_\-?=&%.]*$~', $to) !== 1 || str_starts_with($to, '//')) {
            $to = $default;
        }

        return $this->redirect($to, $result);
    }

    /**
     * Post/redirect/get, carrying the outcome as a message.
     *
     * The message rides in the URL, signed with this session's CSRF token:
     * a link someone else crafted cannot put words on a staff member's screen.
     */
    private function redirect(string $to, ?ActionResult $result = null): array
    {
        if ($result !== null && isset($this->signedIn['session'])) {
            $ok = $result->ok ? '1' : '0';
            $sig = hash_hmac('sha256', $ok . '|' . $result->message, $this->signedIn['session']->csrfToken);
            $to .= (str_contains($to, '?') ? '&' : '?') . http_build_query(['fok' => $ok, 'flash' => $result->message, 'fsig' => $sig]);
        }

        return ['status' => 303, 'body' => '', 'headers' => ['Location' => $to]];
    }

    /** @return array{ok:bool,message:string}|null */
    private function flashFrom(array $server, string $csrfToken): ?array
    {
        $q = $this->queryOf($server);
        $message = is_string($q['flash'] ?? null) ? mb_substr($q['flash'], 0, 400) : '';
        $ok = ($q['fok'] ?? '') === '1' ? '1' : '0';
        $sig = is_string($q['fsig'] ?? null) ? $q['fsig'] : '';
        if ($message === '' || !hash_equals(hash_hmac('sha256', $ok . '|' . $message, $csrfToken), $sig)) {
            return null;
        }

        return ['ok' => $ok === '1', 'message' => $message];
    }

    /** @return array<string,mixed> */
    private function queryOf(array $server): array
    {
        $query = [];
        parse_str((string) ($server['QUERY_STRING'] ?? ''), $query);

        return $query;
    }

    /** @return array{conversations:int,cases:int,changes:int} what is waiting for a person */
    private function navCounts(): array
    {
        $conversations = 0;
        foreach ($this->app->conversations->recent(300) as $c) {
            if ($c->state->needsAttention()) {
                $conversations++;
            }
        }
        $cases = $this->app->interventions->countsByStatus();
        $changes = $this->app->changeRequests->countsByStatus();

        return [
            'conversations' => $conversations,
            'cases' => ($cases['OPEN'] ?? 0) + ($cases['IN_PROGRESS'] ?? 0),
            'changes' => $changes['PENDING'] ?? 0,
        ];
    }

    /** @return array<string,string> customer id => display name */
    /**
     * What to call each of these customers on a list: the name, or, when
     * there is none on record, the masked number and "no name on record"
     * (owner, 2026-12-21: never a blank). Looked up by id: the old index
     * held only the first 500 names alphabetically, so later ones were blank.
     *
     * @param list<string> $customerIds
     * @return array<string,string>
     */
    private function customerIndex(array $customerIds): array
    {
        $index = [];
        foreach ($this->app->customers->findMany($customerIds) as $id => $customer) {
            $index[$id] = self::customerLabel($customer);
        }

        return $index;
    }

    public static function customerLabel(?\Rts\Domain\Order\Customer $customer): string
    {
        if ($customer === null) {
            return 'No customer on record';
        }
        if (trim($customer->name) !== '') {
            return trim($customer->name);
        }

        return $customer->phoneE164 !== null && $customer->phoneE164 !== ''
            ? $customer->maskedPhone() . ' (no name on record)'
            : 'No name or number on record';
    }
}
