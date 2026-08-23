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
