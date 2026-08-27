<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Gates;
use Rts\Domain\Change\ChangeField;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Review\SubmissionAction;
use Rts\Domain\Review\TokenValidity;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * The customer review form, end to end (CLAUDE.md §6.4, §17).
 */
final class ReviewFormTest extends TestCase
{
    private const NOW = 1_700_000_000_000;
    private const HOUR = 3_600_000;

    private App $app;

    protected function setUp(): void
    {
        $db = Database::inMemory();
        $db->migrate();
        $this->app = new App($db, Gates::allClosed(), new FakeSmsTransport(self::NOW));
        $this->app->customers->save(new Customer('cus_1', 'Maria Santos', '+639000000101'));
        $this->app->customers->save(new Customer('cus_2', 'Jose Reyes', '+639000000102'));
        $this->order('ord_1', 'cus_1');
        $this->order('ord_2', 'cus_2');
    }

    private function order(
        string $orderId,
        string $customerId,
        LifecycleState $state = LifecycleState::ORDER_CREATED,
    ): Order {
        $order = new Order(
            orderId: $orderId,
            customerId: $customerId,
            lifecycleState: $state,
            riskLevel: RiskLevel::NONE,
            codAmount: '1250.00',
            currency: 'PHP',
            addressLine: 'Unit 1, 123 Sample Street',
            barangay: 'Poblacion',
            cityMunicipality: 'Makati',
            province: 'Metro Manila',
            createdAtMillis: self::NOW,
            items: [['sku' => 'S1', 'name' => 'Wireless earbuds', 'qty' => 1, 'unitPrice' => '1250.00']],
        );
        $this->app->orders->save($order);

        return $order;
    }

    private function mint(string $orderId = 'ord_1'): \Rts\Domain\Review\TokenMint
    {
        return $this->app->reviewTokenService->mint($orderId, self::NOW, 'corr_test');
    }

    // ------------------------------------------------------------- viewing

    #[Test]
    public function a_valid_token_opens_the_form(): void
    {
        $outcome = $this->app->review->view($this->mint()->rawToken, self::NOW + self::HOUR);

        self::assertTrue($outcome->accessGranted);
        self::assertSame('ord_1', $outcome->view->orderNumber);
    }

    #[Test]
    public function viewing_does_not_consume_the_token(): void
    {
        $mint = $this->mint();

        $this->app->review->view($mint->rawToken, self::NOW + self::HOUR);
        $this->app->review->view($mint->rawToken, self::NOW + (2 * self::HOUR));
        $this->app->review->view($mint->rawToken, self::NOW + (3 * self::HOUR));

        $stored = $this->app->reviewTokens->find($mint->record->tokenId);
        self::assertSame(3, $stored->viewCount);
        self::assertFalse($stored->isConsumed());
    }

    #[Test]
    public function an_unknown_token_is_refused(): void
    {
        $outcome = $this->app->review->view(str_repeat('A', 43), self::NOW);

        self::assertFalse($outcome->accessGranted);
        self::assertSame(TokenValidity::NOT_FOUND, $outcome->validity);
        self::assertNull($outcome->view);
    }

    #[Test]
    public function a_refused_view_returns_no_order_data_at_all(): void
    {
        // Not even an order number: a page that rendered one would confirm to a
        // stranger that the token had once been real.
        $outcome = $this->app->review->view('not-a-token', self::NOW);

        self::assertNull($outcome->view);
        self::assertNull($outcome->token);
    }

    #[Test]
    public function an_expired_token_is_refused(): void
    {
        $mint = $this->mint();
        $after = self::NOW + (49 * self::HOUR);

        self::assertSame(TokenValidity::EXPIRED, $this->app->review->view($mint->rawToken, $after)->validity);
    }

    #[Test]
    public function a_revoked_token_is_refused(): void
    {
        $mint = $this->mint();
        $this->app->reviewTokenService->revokeForOrder('ord_1', self::NOW + self::HOUR, 'order delivered');

        $outcome = $this->app->review->view($mint->rawToken, self::NOW + (2 * self::HOUR));

        self::assertFalse($outcome->accessGranted);
        self::assertSame(TokenValidity::REVOKED, $outcome->validity);
    }

    // ---------------------------------------------------------- submitting

    #[Test]
    public function a_confirmation_is_recorded_and_moves_the_order_to_reviewed(): void
    {
        $mint = $this->mint();

        $outcome = $this->app->review->submit(
            $mint->rawToken,
            ['action' => 'CONFIRMED'],
            self::NOW + self::HOUR,
        );

        self::assertTrue($outcome->submitted);
        self::assertTrue($outcome->confirmed);
        self::assertSame(LifecycleState::ORDER_REVIEWED, $this->app->orders->find('ord_1')->lifecycleState);

        $submissions = $this->app->reviewSubmissions->forOrder('ord_1');
        self::assertCount(1, $submissions);
        self::assertSame(SubmissionAction::CONFIRMED, $submissions[0]->action);
        self::assertSame($mint->record->tokenId, $submissions[0]->tokenId);
        self::assertSame(self::NOW + self::HOUR, $submissions[0]->submittedAtMillis);
    }

    #[Test]
    public function a_confirmation_creates_no_change_requests(): void
    {
        $this->app->review->submit($this->mint()->rawToken, ['action' => 'CONFIRMED'], self::NOW + self::HOUR);

        self::assertSame([], $this->app->changeRequests->forOrder('ord_1'));
    }

    #[Test]
    public function a_correction_creates_one_request_per_field(): void
    {
        $outcome = $this->app->review->submit($this->mint()->rawToken, [
            'action' => 'CORRECTION_REQUESTED',
            ChangeField::BARANGAY->value => 'San Antonio',
            ChangeField::CONTACT_NUMBER->value => '0917 123 4567',
        ], self::NOW + self::HOUR);

        self::assertCount(2, $outcome->requestIds);

        $fields = array_map(
            static fn ($r): string => $r->field->value,
            $this->app->changeRequests->forOrder('ord_1'),
        );
        sort($fields);
        self::assertSame([ChangeField::BARANGAY->value, ChangeField::CONTACT_NUMBER->value], $fields);
    }

    #[Test]
    public function a_correction_moves_the_order_to_correction_requested(): void
    {
        $this->app->review->submit($this->mint()->rawToken, [
            'action' => 'CORRECTION_REQUESTED',
            ChangeField::BARANGAY->value => 'San Antonio',
        ], self::NOW + self::HOUR);

        self::assertSame(
            LifecycleState::ORDER_CORRECTION_REQUESTED,
            $this->app->orders->find('ord_1')->lifecycleState,
        );
    }

    #[Test]
    public function the_submission_links_the_requests_it_created(): void
    {
        $outcome = $this->app->review->submit($this->mint()->rawToken, [
            'action' => 'CORRECTION_REQUESTED',
            ChangeField::BARANGAY->value => 'San Antonio',
        ], self::NOW + self::HOUR);

        $submission = $this->app->reviewSubmissions->forOrder('ord_1')[0];
        self::assertSame($outcome->requestIds, $submission->requestIds);
    }

    #[Test]
    public function the_ip_and_user_agent_are_stored_hashed(): void
    {
        $this->app->review->submit(
            $this->mint()->rawToken,
            ['action' => 'CONFIRMED'],
            self::NOW + self::HOUR,
            hash('sha256', '203.0.113.7'),
            hash('sha256', 'Mozilla/5.0'),
        );

        $submission = $this->app->reviewSubmissions->forOrder('ord_1')[0];

        self::assertSame(64, strlen($submission->ipHash));
        self::assertStringNotContainsString('203.0.113.7', $submission->ipHash);
        self::assertStringNotContainsString('Mozilla', $submission->userAgentHash);
    }

    // ------------------------------------------------------------ single use

    #[Test]
    public function a_token_cannot_be_submitted_twice(): void
    {
        $mint = $this->mint();

        $first = $this->app->review->submit($mint->rawToken, ['action' => 'CONFIRMED'], self::NOW + self::HOUR);
        $second = $this->app->review->submit($mint->rawToken, [
            'action' => 'CORRECTION_REQUESTED',
            ChangeField::BARANGAY->value => 'Elsewhere',
        ], self::NOW + (2 * self::HOUR));

        self::assertTrue($first->submitted);
        self::assertFalse($second->accessGranted);
        self::assertSame(TokenValidity::CONSUMED, $second->validity);
        self::assertCount(1, $this->app->reviewSubmissions->forOrder('ord_1'));
        self::assertSame([], $this->app->changeRequests->forOrder('ord_1'));
    }

    #[Test]
    public function an_expired_token_cannot_submit(): void
    {
        $mint = $this->mint();
        $outcome = $this->app->review->submit(
            $mint->rawToken,
            ['action' => 'CONFIRMED'],
            self::NOW + (49 * self::HOUR),
        );

        self::assertFalse($outcome->accessGranted);
        self::assertSame(TokenValidity::EXPIRED, $outcome->validity);
        self::assertSame([], $this->app->reviewSubmissions->forOrder('ord_1'));
    }

    #[Test]
    public function a_revoked_token_cannot_submit(): void
    {
        $mint = $this->mint();
        $this->app->reviewTokenService->revokeForOrder('ord_1', self::NOW, 'order cancelled');

        $outcome = $this->app->review->submit(
            $mint->rawToken,
            ['action' => 'CONFIRMED'],
            self::NOW + self::HOUR,
        );

        self::assertSame(TokenValidity::REVOKED, $outcome->validity);
        self::assertSame([], $this->app->reviewSubmissions->forOrder('ord_1'));
    }

    // --------------------------------------------------------- invalid input

    #[Test]
    public function invalid_input_does_not_consume_the_token(): void
    {
        // A customer who mistypes a phone number must be able to try again.
        // Consuming here would turn a typo into a lost correction, and a lost
        // correction into a returned parcel.
        $mint = $this->mint();

        $bad = $this->app->review->submit($mint->rawToken, [
            'action' => 'CORRECTION_REQUESTED',
            ChangeField::CONTACT_NUMBER->value => '0917',
        ], self::NOW + self::HOUR);

        self::assertTrue($bad->accessGranted);
        self::assertTrue($bad->hasValidationErrors());
        self::assertFalse($this->app->reviewTokens->find($mint->record->tokenId)->isConsumed());

        $good = $this->app->review->submit($mint->rawToken, [
            'action' => 'CORRECTION_REQUESTED',
            ChangeField::CONTACT_NUMBER->value => '0917 123 4567',
        ], self::NOW + (2 * self::HOUR));

        self::assertTrue($good->submitted);
    }

    #[Test]
    public function invalid_input_creates_nothing(): void
    {
        $this->app->review->submit($this->mint()->rawToken, [
            'action' => 'CORRECTION_REQUESTED',
            ChangeField::CONTACT_NUMBER->value => 'nope',
        ], self::NOW + self::HOUR);

        self::assertSame([], $this->app->reviewSubmissions->forOrder('ord_1'));
        self::assertSame([], $this->app->changeRequests->forOrder('ord_1'));
    }

    // ------------------------------------------------------ scope to one order

    #[Test]
    public function a_token_reaches_only_the_order_it_was_minted_for(): void
    {
        $mint = $this->mint('ord_1');

        self::assertSame('ord_1', $this->app->review->view($mint->rawToken, self::NOW + self::HOUR)->view->orderNumber);

        // And a submission through it touches only that order.
        $this->app->review->submit($mint->rawToken, [
            'action' => 'CORRECTION_REQUESTED',
            ChangeField::BARANGAY->value => 'San Antonio',
        ], self::NOW + self::HOUR);

        self::assertCount(1, $this->app->changeRequests->forOrder('ord_1'));
        self::assertSame([], $this->app->changeRequests->forOrder('ord_2'));
        self::assertSame([], $this->app->reviewSubmissions->forOrder('ord_2'));
    }

    #[Test]
    public function another_customers_order_id_in_the_body_is_ignored(): void
    {
        $mint = $this->mint('ord_1');

        $this->app->review->submit($mint->rawToken, [
            'action' => 'CORRECTION_REQUESTED',
            'order_id' => 'ord_2',
            'orderId' => 'ord_2',
            ChangeField::BARANGAY->value => 'San Antonio',
        ], self::NOW + self::HOUR);

        $requests = $this->app->changeRequests->forOrder('ord_1');
        self::assertCount(1, $requests);
        self::assertSame('ord_1', $requests[0]->orderId);
        self::assertSame([], $this->app->changeRequests->forOrder('ord_2'));
    }

    // ------------------------------------------------- what the customer sees

    #[Test]
    public function the_customer_view_carries_no_internal_data(): void
    {
        // §17.3: show only what is needed to verify. The class is the control -
        // a field that is not on it cannot be rendered, whatever a template
        // asks for.
        $properties = array_map(
            static fn (\ReflectionProperty $p): string => strtolower($p->getName()),
            (new \ReflectionClass(\Rts\Domain\Review\CustomerOrderView::class))->getProperties(),
        );

        foreach (['risk', 'score', 'lifecycle', 'state', 'intervention', 'note', 'customerid', 'waybill'] as $forbidden) {
            foreach ($properties as $property) {
                self::assertStringNotContainsString($forbidden, $property, "leaked: $property");
            }
        }
    }

    #[Test]
    public function the_customer_view_masks_the_phone_number(): void
    {
        $view = $this->app->review->view($this->mint()->rawToken, self::NOW + self::HOUR)->view;

        self::assertStringNotContainsString('639000000101', $view->maskedPhone);
        self::assertStringContainsString('0101', $view->maskedPhone);
    }

    #[Test]
    public function the_customer_view_shows_no_unit_prices_or_skus(): void
    {
        $view = $this->app->review->view($this->mint()->rawToken, self::NOW + self::HOUR)->view;

        foreach ($view->items as $item) {
            self::assertSame(['name', 'qty'], array_keys($item));
        }
        // The total is shown - it is what the customer must produce at the door.
        self::assertSame('1250.00', $view->totalPayable);
    }

    #[Test]
    public function a_dispatched_order_says_so_rather_than_promising_a_change(): void
    {
        $this->order('ord_moving', 'cus_1', LifecycleState::IN_TRANSIT);
        $view = $this->app->review->view($this->mint('ord_moving')->rawToken, self::NOW + self::HOUR)->view;

        self::assertFalse($view->stillChangeable);
    }

    #[Test]
    public function a_correction_on_a_dispatched_order_is_still_recorded(): void
    {
        // The customer's ask does not evaporate because the parcel moved - but
        // the lifecycle is not rewound either, because the parcel really is in
        // transit and the state has to keep saying so.
        $this->order('ord_moving', 'cus_1', LifecycleState::IN_TRANSIT);

        $this->app->review->submit($this->mint('ord_moving')->rawToken, [
            'action' => 'CORRECTION_REQUESTED',
            ChangeField::BARANGAY->value => 'San Antonio',
        ], self::NOW + self::HOUR);

        self::assertCount(1, $this->app->changeRequests->forOrder('ord_moving'));
        self::assertSame(LifecycleState::IN_TRANSIT, $this->app->orders->find('ord_moving')->lifecycleState);
    }

    #[Test]
    public function a_proposal_identical_to_the_stored_value_is_not_a_change(): void
    {
        $this->app->review->submit($this->mint()->rawToken, [
            'action' => 'CORRECTION_REQUESTED',
            ChangeField::BARANGAY->value => 'Poblacion',
            ChangeField::PROVINCE->value => 'Laguna',
        ], self::NOW + self::HOUR);

        $requests = $this->app->changeRequests->forOrder('ord_1');
        self::assertCount(1, $requests);
        self::assertSame(ChangeField::PROVINCE, $requests[0]->field);
    }
}
