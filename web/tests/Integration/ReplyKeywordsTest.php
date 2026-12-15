<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Gates;
use Rts\Application\InboundResult;
use Rts\Domain\Automation\DefaultAutomations;
use Rts\Domain\Conversation\ConversationState;
use Rts\Domain\Inbound\Intent;
use Rts\Domain\Inbound\KeywordMeaning;
use Rts\Domain\Messaging\InboundMessage;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Staff\StaffRole;
use Rts\Domain\Staff\StaffUser;
use Rts\Domain\Template\OrderConfirmationTemplate;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/** Owner, 2026-12-15: "add keyword creation". */
final class ReplyKeywordsTest extends TestCase
{
    private const NOW = 1_700_000_000_000;
    private const HOUR = 3_600_000;

    private Database $db;
    private int $at = self::NOW;

    protected function setUp(): void
    {
        $this->db = Database::inMemory();
        $this->db->migrate();
        $app = $this->app();
        $app->templates->save(OrderConfirmationTemplate::default(self::NOW));
        $app->automations->save(DefaultAutomations::awarenessOnOrderCreated(self::NOW));
        $app->customers->save(new Customer('cus_1', 'Maria Santos', '+639000000101'));
        $app->orderService->recordNewOrder(new Order(
            orderId: 'ord_1', customerId: 'cus_1', lifecycleState: LifecycleState::ORDER_CREATED, riskLevel: RiskLevel::NONE,
            codAmount: '1250.00', currency: 'PHP', addressLine: 'Unit 1', barangay: 'Poblacion', cityMunicipality: 'Makati',
            province: 'Metro Manila', createdAtMillis: self::NOW,
            items: [['sku' => 'S1', 'name' => 'Earbuds', 'qty' => 1, 'unitPrice' => '1250.00']],
        ), self::NOW, 'intake_ord_1');
    }

    /** A fresh App, as each request gets: keywords are read when it starts. */
    private function app(): App
    {
        return new App($this->db, Gates::withSmsSendingOpenForTests(), new FakeSmsTransport(self::NOW));
    }

    private static function staff(StaffRole $role): StaffUser
    {
        return new StaffUser('stf_' . $role->value, strtolower($role->value) . '@example.test', 'x', $role, true, self::NOW);
    }

    private function add(string $phrase, KeywordMeaning $meaning, StaffRole $role = StaffRole::SUPERVISOR): \Rts\Application\ActionResult
    {
        return $this->app()->staffActions->addKeyword(self::staff($role), $phrase, $meaning->value, self::NOW);
    }

    private function reply(string $body): InboundResult
    {
        $this->at += self::HOUR;

        return $this->app()->inbound->process(new InboundMessage('dmsg_' . bin2hex(random_bytes(6)), '+639000000101', $body, $this->at), $this->at);
    }

    private function state(InboundResult $r): ConversationState
    {
        return $this->app()->conversations->find((string) $r->conversationId)->state;
    }

    #[Test]
    public function a_new_phrase_is_understood_in_any_spelling_from_the_next_reply(): void
    {
        self::assertSame(Intent::OTHER, $this->reply('naka duty po ako')->classification->primaryIntent);
        self::assertTrue($this->add('Naka Duty', KeywordMeaning::UNAVAILABLE)->ok);

        $r = $this->reply('NAKA DÚTYYY po ako');
        self::assertSame(Intent::CUSTOMER_UNAVAILABLE, $r->classification->primaryIntent);
        self::assertStringContainsString('+staff1-', $r->classification->classifierVersion, 'the reading names the words it used');
        self::assertSame(1, (int) $this->db->pdo->query("SELECT COUNT(*) FROM staff_audit WHERE action = 'ADD_KEYWORD'")->fetchColumn());
    }

    #[Test]
    public function no_answer_needed_and_question_words_steer_needs_reply(): void
    {
        self::assertTrue($this->add('ayos', KeywordMeaning::NO_REPLY_NEEDED)->ok);
        self::assertSame(ConversationState::RESOLVED, $this->state($this->reply('ayos po')));

        self::assertTrue($this->add('nasa daan na', KeywordMeaning::QUESTION)->ok);
        self::assertSame(ConversationState::PENDING_STAFF, $this->state($this->reply('ok nasa daan na')));
    }

    #[Test]
    public function stop_texting_counts_only_as_the_whole_reply(): void
    {
        self::assertTrue($this->add('wag nyo na ako itext', KeywordMeaning::OPT_OUT)->ok);
        self::assertNotSame(Intent::OPT_OUT, $this->reply('sabi ko wag nyo na ako itext kung delivered na')->classification->primaryIntent);
        self::assertFalse($this->app()->customers->find('cus_1')->suppressed);
        self::assertSame(Intent::OPT_OUT, $this->reply('Wag nyo na ako itext!')->classification->primaryIntent);
        self::assertTrue($this->app()->customers->find('cus_1')->suppressed);
    }

    #[Test]
    public function built_in_words_cannot_be_changed_and_only_supervisors_add(): void
    {
        self::assertFalse($this->add('naka duty', KeywordMeaning::UNAVAILABLE, StaffRole::AGENT)->ok);
        $cancel = $this->add('cancel', KeywordMeaning::NO_REPLY_NEEDED);
        self::assertFalse($cancel->ok);
        self::assertStringContainsString('cancel', strtolower($cancel->message));
        self::assertFalse($this->add('kailan', KeywordMeaning::NO_REPLY_NEEDED)->ok, 'a question word always needs an answer');
        self::assertFalse($this->add('ok', KeywordMeaning::NO_REPLY_NEEDED)->ok, 'already filed as needing no answer');
        self::assertFalse($this->add('stop', KeywordMeaning::CANCEL)->ok, 'already read as an opt-out');
        self::assertFalse($this->add('x', KeywordMeaning::CANCEL)->ok, 'too short');
        self::assertFalse($this->add('www.example.com', KeywordMeaning::CANCEL)->ok);
        self::assertFalse($this->add('huwag na lang', KeywordMeaning::CALL)->ok, 'already read as a cancellation');
        self::assertTrue($this->add('pass muna', KeywordMeaning::CANCEL)->ok);
        self::assertFalse($this->add('PASS MUNA', KeywordMeaning::CALL)->ok, 'already on the list');

        $id = $this->app()->replyKeywords->all()[0]['id'];
        self::assertFalse($this->app()->staffActions->removeKeyword(self::staff(StaffRole::AGENT), $id, self::NOW)->ok);
        self::assertTrue($this->app()->staffActions->removeKeyword(self::staff(StaffRole::SUPERVISOR), $id, self::NOW)->ok);
        self::assertSame([], $this->app()->replyKeywords->all());
    }
}
