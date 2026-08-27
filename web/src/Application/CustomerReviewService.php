<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Change\ChangeField;
use Rts\Domain\Change\ChangeSource;
use Rts\Domain\Change\OrderChangeRequest;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\Transition;
use Rts\Domain\Order\TransitionSource;
use Rts\Domain\Repository\ChangeRequestRepository;
use Rts\Domain\Repository\CustomerRepository;
use Rts\Domain\Repository\OrderRepository;
use Rts\Domain\Repository\ReviewSubmissionRepository;
use Rts\Domain\Review\CustomerOrderView;
use Rts\Domain\Review\ReviewSubmission;
use Rts\Domain\Review\ReviewToken;
use Rts\Domain\Review\SubmissionAction;
use Rts\Domain\Review\SubmissionInput;
use Rts\Domain\Review\SubmissionValidator;
use Rts\Domain\Review\TokenValidity;

/**
 * The customer-facing review flow (CLAUDE.md §6.4, §17).
 *
 * > The form is a **correction tool, not a confirmation gate**. It exists
 * > primarily for customers who need to change something.
 *
 * The rule this class enforces, and the only one that really matters here:
 *
 *     customer input  →  proposal
 *     proposal        →  approval
 *     approved        →  order mutation
 *
 * **Never customer input → order mutation.** This service writes
 * `OrderReviewSubmissions` and `OrderChangeRequests` and moves the lifecycle
 * state, and it does not touch the order's address, phone, recipient or items.
 * It has no way to: applying a change lives in {@see ChangeRequestService},
 * behind an approval.
 *
 * A confirmation is different, and deliberately so. `ORDER_REVIEWED` is not a
 * change to the order's data - it is the customer saying the data is already
 * right - so §5.1 makes it a lifecycle transition the customer can cause, and
 * §10.3 lets it clear `NOT_CONFIRMED`. Nothing about the parcel moves.
 */
final class CustomerReviewService
{
    public function __construct(
        private readonly ReviewTokenService $tokens,
        private readonly OrderRepository $orders,
        private readonly CustomerRepository $customers,
        private readonly ReviewSubmissionRepository $submissions,
        private readonly ChangeRequestRepository $changes,
        private readonly OrderService $orderService,
        private readonly ?RiskAssessmentService $risk = null,
        private readonly SubmissionValidator $validator = new SubmissionValidator(),
    ) {
    }

    /**
     * Opens the form.
     *
     * Viewing never consumes the token, and a denial returns no order data at
     * all - not a masked field, not an order number. A page that rendered even
     * the order id for an expired token would confirm to a stranger that the
     * token had once been real.
     */
    public function view(string $rawToken, int $nowMillis): ReviewOutcome
    {
        [$token, $validity] = $this->tokens->resolve($rawToken, $nowMillis, forSubmission: false);

        if ($token === null || !$validity->isValid()) {
            return ReviewOutcome::denied($validity);
        }

        $order = $this->orders->find($token->orderId);
        if ($order === null) {
            // The token names an order that is not there. Fail closed rather
            // than render an empty form.
            return ReviewOutcome::denied(TokenValidity::MALFORMED);
        }

        $this->tokens->recordView($token, $nowMillis);

        return ReviewOutcome::viewable($token, $this->viewOf($order));
    }

    /**
     * Handles a submission.
     *
     * @param array<string,mixed> $post raw request body - untrusted, validated here
     */
    public function submit(
        string $rawToken,
        array $post,
        int $nowMillis,
        string $ipHash = '',
        string $userAgentHash = '',
        string $correlationId = '',
    ): ReviewOutcome {
        [$token, $validity] = $this->tokens->resolve($rawToken, $nowMillis, forSubmission: true);

        if ($token === null || !$validity->isValid()) {
            return ReviewOutcome::denied($validity);
        }

        $order = $this->orders->find($token->orderId);
        if ($order === null) {
            return ReviewOutcome::denied(TokenValidity::MALFORMED);
        }

        $view = $this->viewOf($order);
        $validation = $this->validator->validate($post);

        if (!$validation->isValid()) {
            // Invalid input does **not** consume the token. A customer who
            // mistypes a phone number must be able to try again; consuming here
            // would turn a typo into a lost correction and a returned parcel.
            return ReviewOutcome::invalidInput($token, $view, $validation);
        }

        $input = $validation->input;
        $correlationId = $correlationId !== '' ? $correlationId : 'corr_' . bin2hex(random_bytes(6));

        $requestIds = $input->action === SubmissionAction::CORRECTION_REQUESTED
            ? $this->createChangeRequests($order, $input, $nowMillis, $correlationId)
            : [];

        $submission = new ReviewSubmission(
            submissionId: 'sub_' . bin2hex(random_bytes(8)),
            orderId: $order->orderId,
            tokenId: $token->tokenId,
            action: $input->action,
            submittedAtMillis: $nowMillis,
            ipHash: $ipHash,
            userAgentHash: $userAgentHash,
            correlationId: $correlationId,
            requestIds: $requestIds,
        );
        $this->submissions->save($submission);

        // Single-use: consumed once the submission is recorded, so a replayed
        // POST cannot create a second set of requests.
        $this->tokens->consume($token, $nowMillis);

        $this->moveLifecycle($order, $input, $nowMillis, $correlationId);

        // Rescore: a confirmation clears NOT_CONFIRMED, and a pending
        // correction raises its own signal.
        $this->risk?->assess($this->orders->find($order->orderId) ?? $order, $nowMillis);

        return ReviewOutcome::accepted(
            $token,
            $view,
            $submission->submissionId,
            $requestIds,
            $input->action === SubmissionAction::CONFIRMED,
        );
    }

    /**
     * Turns validated input into stored proposals.
     *
     * One request per field, because they are approved one at a time: a
     * customer who corrects a barangay and asks to change the recipient has
     * made two asks with different blast radii, and bundling them would force
     * an operator to accept both or neither.
     *
     * @return list<string>
     */
    private function createChangeRequests(
        Order $order,
        SubmissionInput $input,
        int $nowMillis,
        string $correlationId,
    ): array {
        $customer = $this->customers->find($order->customerId);
        $ids = [];

        foreach ($input->changedFields() as $field) {
            $requested = $field === ChangeField::CANCELLATION
                ? 'CANCEL'
                : ($input->changes[$field->value] ?? '');

            $current = $this->currentValueOf($order, $field, $customer?->name, $customer?->phoneE164);

            // A proposal identical to what is already stored is not a change.
            // Recording it would put work in a queue that has nothing to do.
            if ($field !== ChangeField::CANCELLATION && $requested === $current) {
                continue;
            }

            // A re-submitted form is not a second request for the same thing.
            if ($this->changes->hasOpenDuplicate($order->orderId, $field->value, $requested)) {
                continue;
            }

            $request = new OrderChangeRequest(
                requestId: 'chg_' . bin2hex(random_bytes(8)),
                orderId: $order->orderId,
                customerId: $order->customerId,
                field: $field,
                currentValue: $current,
                requestedValue: $requested,
                source: ChangeSource::CUSTOMER_FORM,
                sourceRef: $input->note !== '' ? 'note: ' . $input->note : '',
                reviewRoute: $field->defaultRoute(),
                priority: $field->priority(),
                createdAtMillis: $nowMillis,
                correlationId: $correlationId,
            );

            $this->changes->save($request);
            $ids[] = $request->requestId;
        }

        return $ids;
    }

    /**
     * The value the customer is proposing to replace.
     *
     * Captured now, from the order as it currently stands, so an approver a day
     * later sees what the customer was actually looking at.
     */
    private function currentValueOf(
        Order $order,
        ChangeField $field,
        ?string $recipientName,
        ?string $phone,
    ): string {
        return match ($field) {
            ChangeField::ADDRESS_LINE => $order->addressLine,
            ChangeField::BARANGAY => $order->barangay,
            ChangeField::CITY_MUNICIPALITY => $order->cityMunicipality,
            ChangeField::PROVINCE => $order->province,
            ChangeField::CONTACT_NUMBER => $phone ?? '',
            ChangeField::RECIPIENT_NAME => $recipientName ?? '',
            ChangeField::ITEMS => $order->itemSummary(),
            ChangeField::CANCELLATION => $order->lifecycleState->value,
        };
    }

    /**
     * Moves the lifecycle to reflect what the customer said.
     *
     * `ORDER_REVIEWED` and `ORDER_CORRECTION_REQUESTED` are both states §5.1
     * says the customer's own action produces. Neither changes any order
     * *data* - they record that the customer spoke, which is exactly what the
     * form is for.
     */
    private function moveLifecycle(
        Order $order,
        SubmissionInput $input,
        int $nowMillis,
        string $correlationId,
    ): void {
        $target = $input->action === SubmissionAction::CONFIRMED
            ? LifecycleState::ORDER_REVIEWED
            : LifecycleState::ORDER_CORRECTION_REQUESTED;

        // Only before dispatch. Past handover the parcel is with the courier
        // and the lifecycle says where it is; rewinding it to
        // ORDER_CORRECTION_REQUESTED would erase that. The change request is
        // still recorded either way - the customer's ask does not evaporate.
        if ($order->isDispatched()) {
            return;
        }

        $this->orderService->applyTransition($order, new Transition(
            $target,
            TransitionSource::CUSTOMER,
            'review_' . $correlationId,
            'customer',
            $nowMillis,
            $correlationId,
        ));
    }

    private function viewOf(Order $order): CustomerOrderView
    {
        return CustomerOrderView::of($order, $this->customers->find($order->customerId));
    }
}
