<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Gates;
use Rts\Domain\Change\AuditResult;
use Rts\Domain\Change\ChangeField;
use Rts\Domain\Change\ChangeSource;
use Rts\Domain\Change\ChangeStatus;
use Rts\Domain\Change\ReviewRoute;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * The authorization chain (CLAUDE.md §6.4, §6.5, §14.4).
 *
 *     customer input  →  proposal
 *     proposal        →  approval
 *     approved        →  order mutation
 *
 * **Never customer input → order mutation.** Every test here asserts something
 * that did *not* happen, and they run with the gates open where a gate could
 * otherwise be doing the work.
 */
final class ChangeAuthorizationTest extends TestCase
{
    private const NOW = 1_700_000_000_000;
    private const HOUR = 3_600_000;

    private App $app;

    protected function setUp(): void
    {
        $this->app = $this->makeApp();
    }

    private function makeApp(?Gates $gates = null): App
    {
        $db = Database::inMemory();
        $db->migrate();
        $app = new App($db, $gates ?? Gates::allClosed(), new FakeSmsTransport(self::NOW));
        $app->customers->save(new Customer('cus_1', 'Maria Santos', '+639000000101'));
        $app->orders->save(new Order(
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

        return $app;
    }

    /** @param array<string,string> $extra */
    private function submitCorrection(App $app, array $extra): \Rts\Application\ReviewOutcome
    {
        $mint = $app->reviewTokenService->mint('ord_1', self::NOW, 'corr_test');

        return $app->review->submit(
            $mint->rawToken,
            ['action' => 'CORRECTION_REQUESTED'] + $extra,
            self::NOW + self::HOUR,
        );
    }

    // ------------------------------------- customer input never mutates

    #[Test]
    public function a_customer_submission_does_not_change_the_order(): void
    {
        // Gates open: the protection is the authorization model, not a switch.
        $app = $this->makeApp(Gates::withSmsSendingOpenForTests());
        $before = $app->orders->find('ord_1');

        $this->submitCorrection($app, [
            ChangeField::ADDRESS_LINE->value => '999 Somewhere Else',
            ChangeField::BARANGAY->value => 'San Antonio',
            ChangeField::CITY_MUNICIPALITY->value => 'Quezon City',
            ChangeField::PROVINCE->value => 'Laguna',
        ]);

        $after = $app->orders->find('ord_1');
        self::assertSame($before->addressLine, $after->addressLine);
        self::assertSame($before->barangay, $after->barangay);
        self::assertSame($before->cityMunicipality, $after->cityMunicipality);
        self::assertSame($before->province, $after->province);
    }

    #[Test]
    public function a_customer_submission_does_not_change_the_customer_record(): void
    {
        $app = $this->makeApp(Gates::withSmsSendingOpenForTests());

        $this->submitCorrection($app, [
            ChangeField::CONTACT_NUMBER->value => '0917 123 4567',
            ChangeField::RECIPIENT_NAME->value => 'Someone Else',
        ]);

        $customer = $app->customers->find('cus_1');
        self::assertSame('+639000000101', $customer->phoneE164);
        self::assertSame('Maria Santos', $customer->name);
    }

    #[Test]
    public function a_customer_cancellation_does_not_cancel_anything(): void
    {
        $app = $this->makeApp(Gates::withSmsSendingOpenForTests());

        $this->submitCorrection($app, [ChangeField::CANCELLATION->value => '1']);

        // Recorded as an urgent proposal, and nothing else.
        $requests = $app->changeRequests->forOrder('ord_1');
        self::assertCount(1, $requests);
        self::assertSame(ChangeField::CANCELLATION, $requests[0]->field);
        self::assertSame('URGENT', $requests[0]->priority);
        self::assertSame(ChangeStatus::PENDING, $requests[0]->status);
        self::assertNotNull($app->orders->find('ord_1'));
    }

    #[Test]
    public function every_customer_request_starts_pending(): void
    {
        $this->submitCorrection($this->app, [
            ChangeField::ADDRESS_LINE->value => 'Unit 9, 42 New Street',
            ChangeField::BARANGAY->value => 'San Antonio',
            ChangeField::CONTACT_NUMBER->value => '0917 123 4567',
            ChangeField::RECIPIENT_NAME->value => 'Ana Cruz',
        ]);

        foreach ($this->app->changeRequests->forOrder('ord_1') as $request) {
            self::assertSame(ChangeStatus::PENDING, $request->status, $request->field->value);
            self::assertSame(ChangeSource::CUSTOMER_FORM, $request->source);
            self::assertNull($request->decidedBy);
        }
    }

    #[Test]
    public function nothing_is_approved_automatically_not_even_an_ai_safe_field(): void
    {
        // §6.5 marks address *detail* "eligible for AI safe-correction later".
        // Later, behind AI_ALLOW_ACTIONS, over a tool surface that does not
        // exist. The route is a classification; the approval is still a person.
        $this->submitCorrection($this->app, [
            ChangeField::ADDRESS_LINE->value => 'Unit 9, 42 New Street (green gate)',
        ]);

        $request = $this->app->changeRequests->forOrder('ord_1')[0];

        self::assertSame(ReviewRoute::AI_SAFE, $request->reviewRoute);
        self::assertSame(ChangeStatus::PENDING, $request->status);
        self::assertTrue($request->reviewRoute->requiresHuman(aiActionsAllowed: false));
    }

    // ----------------------------------------- an unapproved request cannot apply

    #[Test]
    public function a_pending_request_cannot_be_applied(): void
    {
        $this->submitCorrection($this->app, [ChangeField::BARANGAY->value => 'San Antonio']);
        $request = $this->app->changeRequests->forOrder('ord_1')[0];

        $result = $this->app->changes->apply($request->requestId, 'agent_1', self::NOW + (2 * self::HOUR));

        self::assertFalse($result->applied);
        self::assertStringContainsString('only an approved request may be applied', $result->detail);
        self::assertSame('Poblacion', $this->app->orders->find('ord_1')->barangay);
        self::assertSame([], $this->app->changeAudit->forOrder('ord_1'));
    }

    #[Test]
    public function a_rejected_request_cannot_be_applied(): void
    {
        $this->submitCorrection($this->app, [ChangeField::BARANGAY->value => 'San Antonio']);
        $request = $this->app->changeRequests->forOrder('ord_1')[0];

        $this->app->changes->reject($request->requestId, 'agent_1', self::NOW + self::HOUR, 'could not verify');
        $result = $this->app->changes->apply($request->requestId, 'agent_1', self::NOW + (2 * self::HOUR));

        self::assertFalse($result->applied);
        self::assertSame('Poblacion', $this->app->orders->find('ord_1')->barangay);
    }

    #[Test]
    public function a_rejected_request_cannot_then_be_approved(): void
    {
        $this->submitCorrection($this->app, [ChangeField::BARANGAY->value => 'San Antonio']);
        $request = $this->app->changeRequests->forOrder('ord_1')[0];
        $this->app->changes->reject($request->requestId, 'agent_1', self::NOW + self::HOUR, 'no');

        $this->expectException(\DomainException::class);
        $this->app->changes->approve($request->requestId, 'agent_2', self::NOW + (2 * self::HOUR));
    }

    // ------------------------------------------------ the approved path works

    #[Test]
    public function an_approved_request_applies_and_changes_the_order(): void
    {
        $this->submitCorrection($this->app, [ChangeField::BARANGAY->value => 'San Antonio']);
        $request = $this->app->changeRequests->forOrder('ord_1')[0];

        $this->app->changes->approve($request->requestId, 'supervisor_1', self::NOW + (2 * self::HOUR), 'verified');
        $result = $this->app->changes->apply($request->requestId, 'agent_1', self::NOW + (3 * self::HOUR));

        self::assertTrue($result->applied);
        self::assertSame(AuditResult::SUCCESS, $result->result);
        self::assertSame('San Antonio', $this->app->orders->find('ord_1')->barangay);
        self::assertSame(ChangeStatus::APPLIED, $this->app->changeRequests->find($request->requestId)->status);
    }

    #[Test]
    public function an_approved_contact_change_updates_the_customer(): void
    {
        $this->submitCorrection($this->app, [ChangeField::CONTACT_NUMBER->value => '0917 123 4567']);
        $request = $this->app->changeRequests->forOrder('ord_1')[0];

        $this->app->changes->approve($request->requestId, 'supervisor_1', self::NOW + (2 * self::HOUR));
        $this->app->changes->apply($request->requestId, 'agent_1', self::NOW + (3 * self::HOUR));

        self::assertSame('+639171234567', $this->app->customers->find('cus_1')->phoneE164);
    }

    #[Test]
    public function applying_twice_is_refused(): void
    {
        // A second apply would write an audit row whose "before" is the value
        // the first one produced, and the history would describe a change
        // nobody made.
        $this->submitCorrection($this->app, [ChangeField::BARANGAY->value => 'San Antonio']);
        $request = $this->app->changeRequests->forOrder('ord_1')[0];
        $this->app->changes->approve($request->requestId, 'supervisor_1', self::NOW + (2 * self::HOUR));
        $this->app->changes->apply($request->requestId, 'agent_1', self::NOW + (3 * self::HOUR));

        $second = $this->app->changes->apply($request->requestId, 'agent_1', self::NOW + (4 * self::HOUR));

        self::assertFalse($second->applied);
        self::assertCount(1, $this->app->changeAudit->forRequest($request->requestId));
    }

    #[Test]
    public function a_cancellation_is_never_applied_here(): void
    {
        // Cancelling stops the order in Pancake. It is worked as a
        // HOLD_DISPATCH intervention behind PANCAKE_ALLOW_WRITES, not applied
        // as a field edit.
        $this->submitCorrection($this->app, [ChangeField::CANCELLATION->value => '1']);
        $request = $this->app->changeRequests->forOrder('ord_1')[0];
        $this->app->changes->approve($request->requestId, 'supervisor_1', self::NOW + (2 * self::HOUR));

        $result = $this->app->changes->apply($request->requestId, 'agent_1', self::NOW + (3 * self::HOUR));

        self::assertFalse($result->applied);
        self::assertSame(AuditResult::SKIPPED_GATE, $result->result);
        self::assertNotNull($this->app->orders->find('ord_1'));
        self::assertSame(LifecycleState::ORDER_CORRECTION_REQUESTED, $this->app->orders->find('ord_1')->lifecycleState);
    }

    // ---------------------------------------------------------------- audit

    #[Test]
    public function the_audit_records_the_real_before_and_after(): void
    {
        $this->submitCorrection($this->app, [ChangeField::BARANGAY->value => 'San Antonio']);
        $request = $this->app->changeRequests->forOrder('ord_1')[0];
        $this->app->changes->approve($request->requestId, 'supervisor_1', self::NOW + (2 * self::HOUR));
        $this->app->changes->apply($request->requestId, 'agent_1', self::NOW + (3 * self::HOUR));

        $audit = $this->app->changeAudit->forOrder('ord_1');
        self::assertCount(1, $audit);
        self::assertSame('Poblacion', $audit[0]->before);
        self::assertSame('San Antonio', $audit[0]->after);
        self::assertSame(ChangeField::BARANGAY, $audit[0]->field);
        self::assertSame('agent_1', $audit[0]->actorId);
        self::assertSame('supervisor_1', $audit[0]->approvedBy);
        self::assertSame($request->requestId, $audit[0]->requestId);
        self::assertSame(self::NOW + (3 * self::HOUR), $audit[0]->appliedAtMillis);
    }

    #[Test]
    public function the_audit_records_that_pancake_was_not_written(): void
    {
        // PANCAKE_ALLOW_WRITES is closed. The audit says so rather than
        // implying the seller's system now agrees.
        $this->submitCorrection($this->app, [ChangeField::BARANGAY->value => 'San Antonio']);
        $request = $this->app->changeRequests->forOrder('ord_1')[0];
        $this->app->changes->approve($request->requestId, 'supervisor_1', self::NOW + (2 * self::HOUR));
        $this->app->changes->apply($request->requestId, 'agent_1', self::NOW + (3 * self::HOUR));

        self::assertStringContainsString(
            'PANCAKE_ALLOW_WRITES is closed',
            $this->app->changeAudit->forOrder('ord_1')[0]->error,
        );
    }

    #[Test]
    public function the_audit_repository_offers_no_way_to_change_a_row(): void
    {
        // §16.3.3: no process, human or AI, may edit or delete a row here. The
        // way to keep that promise is to build nothing that could.
        $methods = array_map(
            static fn (\ReflectionMethod $m): string => $m->getName(),
            (new \ReflectionClass(\Rts\Domain\Repository\ChangeAuditRepository::class))->getMethods(),
        );

        self::assertContains('append', $methods);
        foreach (['save', 'update', 'delete', 'remove', 'purge', 'clear'] as $mutator) {
            self::assertNotContains($mutator, $methods);
        }
    }

    #[Test]
    public function an_audit_row_cannot_be_silently_overwritten(): void
    {
        $this->submitCorrection($this->app, [ChangeField::BARANGAY->value => 'San Antonio']);
        $request = $this->app->changeRequests->forOrder('ord_1')[0];
        $this->app->changes->approve($request->requestId, 'supervisor_1', self::NOW + (2 * self::HOUR));
        $this->app->changes->apply($request->requestId, 'agent_1', self::NOW + (3 * self::HOUR));

        $original = $this->app->changeAudit->forOrder('ord_1')[0];

        // Appending a row with the same id raises rather than replacing: the
        // second caller did not witness the first change.
        $this->expectException(\PDOException::class);
        $this->app->changeAudit->append(new \Rts\Domain\Change\OrderChangeAudit(
            auditId: $original->auditId,
            orderId: 'ord_1',
            requestId: $request->requestId,
            field: ChangeField::BARANGAY,
            before: 'fabricated',
            after: 'fabricated',
            actorType: 'STAFF',
            actorId: 'attacker',
            approvedBy: 'nobody',
            approvalRef: '',
            appliedAtMillis: self::NOW + (9 * self::HOUR),
            result: AuditResult::SUCCESS,
        ));
    }

    #[Test]
    public function the_audit_record_is_readonly(): void
    {
        $properties = (new \ReflectionClass(\Rts\Domain\Change\OrderChangeAudit::class))->getProperties();

        self::assertNotSame([], $properties);
        foreach ($properties as $property) {
            self::assertTrue($property->isReadOnly(), $property->getName() . ' must be readonly');
        }
    }

    #[Test]
    public function a_correction_never_disappears_without_history(): void
    {
        // The whole point of the audit: the address on the order changed, and
        // there is a row saying who changed it, from what, to what, and on
        // whose approval.
        $this->submitCorrection($this->app, [ChangeField::BARANGAY->value => 'San Antonio']);
        $request = $this->app->changeRequests->forOrder('ord_1')[0];
        $this->app->changes->approve($request->requestId, 'supervisor_1', self::NOW + (2 * self::HOUR));
        $this->app->changes->apply($request->requestId, 'agent_1', self::NOW + (3 * self::HOUR));

        $order = $this->app->orders->find('ord_1');
        $audit = $this->app->changeAudit->forOrder('ord_1');

        self::assertSame('San Antonio', $order->barangay);
        self::assertCount(1, $audit);
        self::assertSame($order->barangay, $audit[0]->after);
    }

    #[Test]
    public function an_ordinary_save_cannot_change_an_address(): void
    {
        // The narrow door: `save()` leaves the address columns alone, so the
        // only code that can move a parcel is code that has already written an
        // audit row.
        $order = $this->app->orders->find('ord_1');

        $this->app->orders->save(new Order(
            orderId: $order->orderId,
            customerId: $order->customerId,
            lifecycleState: $order->lifecycleState,
            riskLevel: $order->riskLevel,
            codAmount: $order->codAmount,
            currency: $order->currency,
            addressLine: 'SNEAKY 999',
            barangay: 'SNEAKY',
            cityMunicipality: 'SNEAKY',
            province: 'SNEAKY',
            createdAtMillis: $order->createdAtMillis,
            items: $order->items,
        ));

        $after = $this->app->orders->find('ord_1');
        self::assertSame('Poblacion', $after->barangay);
        self::assertSame('Unit 1, 123 Sample Street', $after->addressLine);
    }
}
