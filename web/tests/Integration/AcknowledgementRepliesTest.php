<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Gates;
use Rts\Domain\Automation\DefaultAutomations;
use Rts\Domain\Conversation\ConversationState;
use Rts\Domain\Inbound\Acknowledgement;
use Rts\Domain\Messaging\InboundMessage;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Risk\ReasonCode;
use Rts\Domain\Staff\StaffRole;
use Rts\Domain\Staff\StaffUser;
use Rts\Domain\Template\OrderConfirmationTemplate;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * "Ok", "noted", "salamat po" to the first text (owner, 2026-12-15): filed,
 * kept out of Needs reply and the to-do, and not read as confirming the
 * details. A question, however spelt, still goes to a person.
 */
final class AcknowledgementRepliesTest extends TestCase
{
    private const NOW = 1_700_000_000_000;
    private const HOUR = 3_600_000;

    private App $app;
    private int $at = self::NOW;

    protected function setUp(): void
    {
        $db = Database::inMemory();
        $db->migrate();
        $this->app = new App($db, Gates::withSmsSendingOpenForTests(), new FakeSmsTransport(self::NOW));
        $this->app->templates->save(OrderConfirmationTemplate::default(self::NOW));
        $this->app->automations->save(DefaultAutomations::awarenessOnOrderCreated(self::NOW));
        $this->app->customers->save(new Customer('cus_1', 'Maria Santos', '+639000000101'));
        $this->app->orderService->recordNewOrder(new Order(
            orderId: 'ord_1', customerId: 'cus_1', lifecycleState: LifecycleState::ORDER_CREATED, riskLevel: RiskLevel::NONE,
            codAmount: '1250.00', currency: 'PHP', addressLine: 'Unit 1', barangay: 'Poblacion', cityMunicipality: 'Makati',
            province: 'Metro Manila', createdAtMillis: self::NOW,
            items: [['sku' => 'S1', 'name' => 'Earbuds', 'qty' => 1, 'unitPrice' => '1250.00']],
        ), self::NOW, 'intake_ord_1');
    }

    private function send(string $body): ConversationState
    {
        $this->at += self::HOUR;
        $result = $this->app->inbound->process(new InboundMessage('dmsg_' . bin2hex(random_bytes(6)), '+639000000101', $body, $this->at), $this->at);

        return $this->app->conversations->find((string) $result->conversationId)->state;
    }

    /** @return iterable<array{string}> */
    public static function acknowledgements(): iterable
    {
        foreach (['Ok', 'okay po', 'OKKK!!', 'k', 'kk', 'oki', 'okey', 'Noted po maam', 'nted', 'salamaaat po', 'slmt',
            'ty', 'tnx sir', 'thank you po', 'sige po salamat', 'got it', '👍', 'noted, thank you'] as $b) {
            yield $b => [$b];
        }
    }

    #[Test]
    #[DataProvider('acknowledgements')]
    public function an_acknowledgement_needs_no_reply_and_confirms_nothing(string $body): void
    {
        self::assertSame(ConversationState::RESOLVED, $this->send($body));
        self::assertNotContains(
            ReasonCode::CUSTOMER_CONFIRMED_DETAILS->value,
            array_column($this->app->conversations->riskSignalsForOrder('ord_1'), 'code'),
            'the first text asks nothing, so "ok" is not a confirmation',
        );
        self::assertSame(0, $this->app->inbox->list('attention', '')['counts']['attention']);
    }

    /** @return iterable<array{string}> */
    public static function questions(): iterable
    {
        foreach (['ok po kailan dadating?', 'ok kelan', 'ok kln', 'ok wen', 'ok san', 'noted pano', 'ok magkno', 'ok hm',
            'ok?', 'kailan po', 'ok po pero mali address', 'cancel po'] as $b) {
            yield $b => [$b];
        }
    }

    #[Test]
    #[DataProvider('questions')]
    public function anything_else_still_needs_a_reply(string $body): void
    {
        self::assertSame(ConversationState::PENDING_STAFF, $this->send($body));
    }

    #[Test]
    public function a_yes_to_the_first_text_still_confirms_and_needs_no_reply(): void
    {
        self::assertSame(ConversationState::RESOLVED, $this->send('tama po'));
        self::assertContains(
            ReasonCode::CUSTOMER_CONFIRMED_DETAILS->value,
            array_column($this->app->conversations->riskSignalsForOrder('ord_1'), 'code'),
        );
    }

    #[Test]
    public function a_question_after_an_acknowledgement_or_mark_done_comes_back_to_needs_reply(): void
    {
        self::assertSame(ConversationState::RESOLVED, $this->send('ok po'));
        self::assertSame(ConversationState::PENDING_STAFF, $this->send('kailan po darating'));
        // An earlier question still waiting keeps the thread in Needs reply.
        self::assertSame(ConversationState::PENDING_STAFF, $this->send('salamat'));
    }

    #[Test]
    public function the_words_themselves(): void
    {
        self::assertTrue(Acknowledgement::isPlain('Good'));
        self::assertFalse(Acknowledgement::isPlain('tama po'), 'a confirmation, read by the classifier');
        self::assertFalse(Acknowledgement::isPlain(''));
        self::assertFalse(Acknowledgement::isPlain('ok ok ok ok ok ok ok ok ok'), 'too long to be only that');
        self::assertTrue(Acknowledgement::asksSomething('hm po'));
    }

    #[Test]
    public function staff_can_text_a_customer_who_has_not_texted_back(): void
    {
        $agent = new StaffUser('stf_a', 'agent@example.test', '', StaffRole::AGENT, true, self::NOW);
        self::assertNull($this->app->conversations->findFor('cus_1', 'ord_1'));

        $refused = $this->app->staffActions->replyToCustomer($agent, 'cus_1', '   ', self::NOW + self::HOUR);
        self::assertFalse($refused->ok);
        self::assertNull($this->app->conversations->findFor('cus_1', 'ord_1'), 'nothing is made for a refused text');

        $result = $this->app->staffActions->replyToCustomer($agent, 'cus_1', 'Hello po, quick question about your order.', self::NOW + self::HOUR);
        self::assertTrue($result->ok, $result->message);
        $thread = $this->app->conversations->findFor('cus_1', 'ord_1');
        self::assertNotNull($thread);
        self::assertSame(ConversationState::PENDING_CUSTOMER, $thread->state);

        $viewer = new StaffUser('stf_v', 'viewer@example.test', '', StaffRole::VIEWER, true, self::NOW);
        self::assertFalse($this->app->staffActions->replyToCustomer($viewer, 'cus_1', 'hi', self::NOW)->ok);
    }
}
