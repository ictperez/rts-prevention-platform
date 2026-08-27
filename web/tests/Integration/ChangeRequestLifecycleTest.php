<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Gates;
use Rts\Domain\Change\ChangeField;
use Rts\Domain\Change\ChangeStatus;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * Change request records and their lifecycle (DATA_MODEL.md §4.8).
 */
final class ChangeRequestLifecycleTest extends TestCase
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
        $this->app->orders->save(new Order(
            orderId: 'ord_1',
            customerId: 'cus_1',
            lifecycleState: LifecycleState::ORDER_CREATED,
            riskLevel: RiskLevel::NONE,
            codAmount: '1250.00',
            currency: 'PHP',
            addressLine: 'Unit 1, 123 Sample Street',
            barangay: 'Poblacion',
            cityMunicipality: 'Makati',
            province: 'Metro Manila',
            createdAtMillis: self::NOW,
            items: [['sku' => 'S1', 'name' => 'Earbuds', 'qty' => 1, 'unitPrice' => '1250.00']],
        ));
    }

    /** @param array<string,string> $fields */
    private function submit(array $fields, int $atMillis = self::NOW + self::HOUR): \Rts\Application\ReviewOutcome
    {
        $mint = $this->app->reviewTokenService->mint('ord_1', self::NOW, 'corr');

        return $this->app->review->submit(
            $mint->rawToken,
            ['action' => 'CORRECTION_REQUESTED'] + $fields,
            $atMillis,
        );
    }

    // --------------------------------------------------------- the record

    #[Test]
    public function a_request_captures_the_before_and_the_proposed_after(): void
    {
        $this->submit([ChangeField::BARANGAY->value => 'San Antonio']);
        $request = $this->app->changeRequests->forOrder('ord_1')[0];

        self::assertSame('Poblacion', $request->currentValue);
        self::assertSame('San Antonio', $request->requestedValue);
        self::assertSame(ChangeField::BARANGAY, $request->field);
        self::assertSame('ord_1', $request->orderId);
        self::assertSame('cus_1', $request->customerId);
        self::assertSame(self::NOW + self::HOUR, $request->createdAtMillis);
        self::assertNotSame('', $request->correlationId);
    }

    #[Test]
    public function the_before_value_is_frozen_and_not_re_read_at_approval_time(): void
    {
        // An approver a day later needs to see what the customer was actually
        // looking at. If the order moved in between, the difference is a fact
        // worth noticing, not one to silently overwrite.
        $this->submit([ChangeField::BARANGAY->value => 'San Antonio']);
        $request = $this->app->changeRequests->forOrder('ord_1')[0];

        $this->app->orders->applyApprovedFieldChange('ord_1', ChangeField::BARANGAY, 'Somewhere Else');

        self::assertSame('Poblacion', $this->app->changeRequests->find($request->requestId)->currentValue);
    }

    #[Test]
    public function a_note_travels_with_the_request(): void
    {
        $this->submit([
            ChangeField::BARANGAY->value => 'San Antonio',
            'note' => 'Green gate beside the sari-sari store',
        ]);

        self::assertStringContainsString(
            'Green gate beside the sari-sari store',
            $this->app->changeRequests->forOrder('ord_1')[0]->sourceRef,
        );
    }

    #[Test]
    public function each_field_gets_its_own_route_and_priority(): void
    {
        // §6.5: address detail is eligible for AI safe-correction later; a
        // different barangay changes the shipping zone and is human review.
        $this->submit([
            ChangeField::ADDRESS_LINE->value => 'Unit 9, 42 New Street',
            ChangeField::BARANGAY->value => 'San Antonio',
            ChangeField::CANCELLATION->value => '1',
        ]);

        $byField = [];
        foreach ($this->app->changeRequests->forOrder('ord_1') as $request) {
            $byField[$request->field->value] = $request;
        }

        self::assertSame('AI_SAFE', $byField[ChangeField::ADDRESS_LINE->value]->reviewRoute->value);
        self::assertSame('HUMAN', $byField[ChangeField::BARANGAY->value]->reviewRoute->value);
        self::assertSame('NORMAL', $byField[ChangeField::ADDRESS_LINE->value]->priority);
        self::assertSame('HIGH', $byField[ChangeField::BARANGAY->value]->priority);
        self::assertSame('URGENT', $byField[ChangeField::CANCELLATION->value]->priority);
    }

    // ------------------------------------------------- multiple changes

    #[Test]
    public function several_changes_in_one_submission_become_several_requests(): void
    {
        // Approved one at a time: a barangay correction and a recipient change
        // have different blast radii, and bundling them would force an operator
        // to accept both or neither.
        $outcome = $this->submit([
            ChangeField::ADDRESS_LINE->value => 'Unit 9, 42 New Street',
            ChangeField::BARANGAY->value => 'San Antonio',
            ChangeField::CONTACT_NUMBER->value => '0917 123 4567',
            ChangeField::RECIPIENT_NAME->value => 'Ana Cruz',
        ]);

        self::assertCount(4, $outcome->requestIds);
        self::assertCount(4, $this->app->changeRequests->forOrder('ord_1'));
    }

    #[Test]
    public function one_request_can_be_approved_while_another_is_rejected(): void
    {
        $this->submit([
            ChangeField::BARANGAY->value => 'San Antonio',
            ChangeField::RECIPIENT_NAME->value => 'Ana Cruz',
        ]);

        $byField = [];
        foreach ($this->app->changeRequests->forOrder('ord_1') as $request) {
            $byField[$request->field->value] = $request;
        }

        $this->app->changes->approve($byField['BARANGAY']->requestId, 'sup', self::NOW + (2 * self::HOUR));
        $this->app->changes->reject($byField['RECIPIENT_NAME']->requestId, 'sup', self::NOW + (2 * self::HOUR), 'no');

        self::assertSame(
            ChangeStatus::APPROVED,
            $this->app->changeRequests->find($byField['BARANGAY']->requestId)->status,
        );
        self::assertSame(
            ChangeStatus::REJECTED,
            $this->app->changeRequests->find($byField['RECIPIENT_NAME']->requestId)->status,
        );
    }

    // ------------------------------------------------- status transitions

    #[Test]
    public function the_only_path_to_applied_runs_through_approved(): void
    {
        self::assertTrue(ChangeStatus::PENDING->canTransitionTo(ChangeStatus::APPROVED));
        self::assertTrue(ChangeStatus::APPROVED->canTransitionTo(ChangeStatus::APPLIED));

        self::assertFalse(ChangeStatus::PENDING->canTransitionTo(ChangeStatus::APPLIED));
        self::assertFalse(ChangeStatus::REJECTED->canTransitionTo(ChangeStatus::APPLIED));
        self::assertFalse(ChangeStatus::APPLIED->canTransitionTo(ChangeStatus::APPROVED));
    }

    #[Test]
    public function applied_is_terminal(): void
    {
        foreach (ChangeStatus::cases() as $next) {
            self::assertFalse(ChangeStatus::APPLIED->canTransitionTo($next), $next->value);
        }
    }

    #[Test]
    public function a_failed_application_can_be_retried_without_re_approval(): void
    {
        // A write that failed on a closed gate or a downed dependency should be
        // retryable once the cause is fixed. Forcing a second approval would
        // lose the one already given.
        self::assertTrue(ChangeStatus::FAILED->canTransitionTo(ChangeStatus::APPLIED));
        self::assertTrue(ChangeStatus::FAILED->canTransitionTo(ChangeStatus::REJECTED));
        self::assertFalse(ChangeStatus::FAILED->canTransitionTo(ChangeStatus::APPROVED));
    }

    #[Test]
    public function approving_records_who_and_when(): void
    {
        $this->submit([ChangeField::BARANGAY->value => 'San Antonio']);
        $request = $this->app->changeRequests->forOrder('ord_1')[0];

        $this->app->changes->approve($request->requestId, 'supervisor_1', self::NOW + (2 * self::HOUR), 'called them');
        $stored = $this->app->changeRequests->find($request->requestId);

        self::assertSame('supervisor_1', $stored->decidedBy);
        self::assertSame(self::NOW + (2 * self::HOUR), $stored->decidedAtMillis);
        self::assertSame('called them', $stored->decisionNote);
    }

    #[Test]
    public function an_unknown_request_id_is_refused_rather_than_crashing(): void
    {
        self::assertNull($this->app->changes->approve('chg_nope', 'sup', self::NOW));
        self::assertNull($this->app->changes->reject('chg_nope', 'sup', self::NOW, 'x'));

        $result = $this->app->changes->apply('chg_nope', 'agent', self::NOW);
        self::assertFalse($result->applied);
        self::assertStringContainsString('no such change request', $result->detail);
    }

    // --------------------------------------------------------- duplicates

    #[Test]
    public function the_same_proposal_twice_is_not_two_requests(): void
    {
        // A customer who reloads and resubmits has asked once.
        $this->submit([ChangeField::BARANGAY->value => 'San Antonio']);
        $this->submit([ChangeField::BARANGAY->value => 'San Antonio'], self::NOW + (2 * self::HOUR));

        self::assertCount(1, $this->app->changeRequests->forOrder('ord_1'));
    }

    #[Test]
    public function a_different_proposal_for_the_same_field_is_a_new_request(): void
    {
        // The customer changed their mind, which is a second ask.
        $this->submit([ChangeField::BARANGAY->value => 'San Antonio']);
        $this->submit([ChangeField::BARANGAY->value => 'Bagong Silang'], self::NOW + (2 * self::HOUR));

        self::assertCount(2, $this->app->changeRequests->forOrder('ord_1'));
    }

    #[Test]
    public function a_resolved_request_does_not_block_a_later_identical_one(): void
    {
        // Once rejected, the same correction may legitimately be asked again -
        // perhaps this time the operator can verify it.
        $this->submit([ChangeField::BARANGAY->value => 'San Antonio']);
        $first = $this->app->changeRequests->forOrder('ord_1')[0];
        $this->app->changes->reject($first->requestId, 'sup', self::NOW + (2 * self::HOUR), 'unverified');

        $this->submit([ChangeField::BARANGAY->value => 'San Antonio'], self::NOW + (3 * self::HOUR));

        self::assertCount(2, $this->app->changeRequests->forOrder('ord_1'));
    }

    // ------------------------------------------------------------- queue

    #[Test]
    public function the_queue_leads_with_urgency(): void
    {
        $this->submit([
            ChangeField::ADDRESS_LINE->value => 'Unit 9, 42 New Street',
            ChangeField::BARANGAY->value => 'San Antonio',
            ChangeField::CANCELLATION->value => '1',
        ]);

        $queue = $this->app->changes->queue();

        self::assertSame('URGENT', $queue[0]->priority);
        self::assertSame(ChangeField::CANCELLATION, $queue[0]->field);
        self::assertSame('HIGH', $queue[1]->priority);
    }

    #[Test]
    public function the_queue_holds_only_open_work(): void
    {
        $this->submit([ChangeField::BARANGAY->value => 'San Antonio']);
        $request = $this->app->changeRequests->forOrder('ord_1')[0];

        self::assertCount(1, $this->app->changes->queue());

        $this->app->changes->approve($request->requestId, 'sup', self::NOW + (2 * self::HOUR));
        self::assertCount(1, $this->app->changes->queue(), 'approved work is still work');

        $this->app->changes->apply($request->requestId, 'agent', self::NOW + (3 * self::HOUR));
        self::assertCount(0, $this->app->changes->queue());
    }

    #[Test]
    public function the_counts_by_status_are_reported(): void
    {
        $this->submit([
            ChangeField::BARANGAY->value => 'San Antonio',
            ChangeField::RECIPIENT_NAME->value => 'Ana Cruz',
        ]);
        $requests = $this->app->changeRequests->forOrder('ord_1');
        $this->app->changes->reject($requests[0]->requestId, 'sup', self::NOW + (2 * self::HOUR), 'no');

        $counts = $this->app->changeRequests->countsByStatus();

        self::assertSame(1, $counts['PENDING']);
        self::assertSame(1, $counts['REJECTED']);
    }
}
