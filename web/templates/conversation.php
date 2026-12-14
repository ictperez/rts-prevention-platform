<?php use Rts\Infrastructure\Http\Template as T;
$canAct = isset($staffRole) && $staffRole->canAct();
$sending = !empty($gates['SMS_ALLOW_SEND']);
$back = '/conversations/' . $conversation->conversationId;
$resolved = $conversation->state->value === 'RESOLVED'; ?>
<div class="page-head">
  <div>
    <div class="muted small"><a href="/conversations">← Conversations</a></div>
    <h1><?= T::e($customer?->name ?? 'Customer') ?></h1>
  </div>
  <p class="sub row-gap">
    <span class="muted"><?= T::e($customer?->maskedPhone() ?? '') ?></span>
    <?php if ($customer?->suppressed): ?><span class="chip bad">opted out of texts</span><?php endif; ?>
    <span class="chip <?= $conversation->state->needsAttention() ? 'warm' : ($resolved ? 'ok' : 'info') ?>"><?= T::e(['OPEN' => 'Needs reply', 'PENDING_STAFF' => 'Needs reply', 'PENDING_CUSTOMER' => 'Waiting on customer', 'RESOLVED' => 'Done'][$conversation->state->value] ?? '') ?></span>
    <?php if ($conversation->assignee !== null): ?><span class="muted small">handled by <?= T::e($conversation->assignee) ?></span><?php endif; ?>
  </p>
</div>

<div class="grid2">
<div>
  <?php if ($canAct): ?>
  <div class="card">
    <h2>Actions</h2>
    <div class="row-gap">
      <?php if ($order !== null && !$order->lifecycleState->isTerminal()): ?>
        <form class="inline" method="post" action="/orders/<?= T::e($order->orderId) ?>/request-confirmation">
          <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>">
          <button class="btn primary" type="submit">📩 Ask to confirm</button>
        </form>
        <form class="inline" method="post" action="/orders/<?= T::e($order->orderId) ?>/record-confirmation">
          <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>"><input type="hidden" name="how" value="sms">
          <button class="btn good" type="submit">✓ Customer confirmed</button>
        </form>
      <?php endif; ?>
      <form class="inline" method="post" action="/conversations/<?= T::e($conversation->conversationId) ?>/state">
        <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>">
        <?php if ($resolved): ?>
          <input type="hidden" name="resolved" value="0"><button class="btn" type="submit">↺ Reopen</button>
        <?php else: ?>
          <input type="hidden" name="resolved" value="1"><button class="btn" type="submit">✔ Mark done</button>
        <?php endif; ?>
      </form>
      <?php if ($order !== null): ?><a class="btn" href="/orders/<?= T::e($order->orderId) ?>">📦 Open order</a><?php endif; ?>
    </div>
    <?php if ($customer !== null && !$customer->suppressed): ?>
      <details class="more">
        <summary>Customer asked to stop receiving texts</summary>
        <div>
          <form method="post" action="/customers/<?= T::e($customer->customerId) ?>/opt-out">
            <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>">
            <label class="check"><input type="checkbox" name="confirm" value="yes"> Yes, the customer asked us to stop. This cannot be undone by staff.</label>
            <div style="margin-top:8px"><button class="btn danger small" type="submit">Opt out this customer</button></div>
          </form>
        </div>
      </details>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <div class="card">
    <h2>Messages</h2>
    <?php if ($thread === []): ?>
      <p class="muted">No messages recorded.</p>
    <?php else: ?>
      <div class="thread">
      <?php foreach ($thread as $item): ?>
        <?php if ($item['in']): $m = $item['message']; ?>
          <div class="bubble in">
            <?= T::e($m->body) ?>
            <div class="meta">Customer · <?= T::e(T::time($m->createdAtMillis)) ?>
              <?php if ($m->classification !== null): ?> · <span class="state"><?= T::e($m->classification->primaryIntent->value) ?></span><?php endif; ?></div>
            <?php if ($m->classification !== null): $c = $m->classification; ?>
              <div class="small" style="margin-top:6px"><?= T::e($c->primaryIntent->describe()) ?></div>
              <?php if ($m->refusals !== []): ?>
                <div class="small" style="margin-top:6px"><strong>Refused, and why:</strong>
                  <ul class="reasons small"><?php foreach ($m->refusals as $r): ?><li class="muted"><?= T::e($r) ?></li><?php endforeach; ?></ul></div>
              <?php endif; ?>
              <details class="more"><summary>How the platform read this</summary>
                <div>
                  <div><span class="pill r-<?= $c->requiresHuman() ? 'MEDIUM' : 'LOW' ?>"><?= T::e($c->primaryIntent->value) ?></span>
                    <span class="muted"><?= number_format($c->confidence, 2) ?> · <?= T::e($c->method->value) ?> · <?= T::e($c->classifierVersion) ?></span></div>
                  <?php if (count($c->intents) > 1): ?><div class="muted">also: <?= T::e(implode(', ', array_slice($c->intentValues(), 1))) ?></div><?php endif; ?>
                  <div class="muted">normalized: <span class="state"><?= T::e($c->normalizedBody) ?></span></div>
                  <?php if ($c->matchedKeywords !== []): ?><div class="muted">matched: <?= T::e(implode(' · ', $c->matchedKeywords)) ?></div><?php endif; ?>
                  <?php if (!$c->entities->isEmpty()): ?>
                    <div class="muted"><strong>proposed, not applied:</strong>
                      <?php foreach ($c->entities->toArray() as $k => $v): ?><?php if ($v !== null): ?><div><?= T::e($k) ?>: <?= T::e((string) $v) ?></div><?php endif; ?><?php endforeach; ?></div>
                  <?php endif; ?>
                  <div class="muted"><?= T::e($c->reasoning) ?></div>
                  <div style="margin-top:6px"><strong>Action taken:</strong> <span class="state"><?= T::e($m->actionTaken) ?></span>
                    <?php if ($m->resultingRiskLevel !== null): ?> · risk now <span class="risk r-<?= T::e($m->resultingRiskLevel) ?>"><?= T::e($m->resultingRiskLevel) ?></span><?php endif; ?></div>
                </div>
              </details>
            <?php endif; ?>
          </div>
        <?php else: $row = $item['row']; $held = in_array($row['status'], ['QUEUED', 'CANCELLED', 'EXPIRED', 'SEND_FAILED'], true); ?>
          <div class="bubble out <?= $held ? 'held' : '' ?>">
            <?= T::e($row['body']) ?>
            <div class="meta"><?= str_starts_with((string) $row['message_id'], 'msg_STAFF_') ? 'Staff reply' : (str_starts_with((string) $row['message_id'], 'msg_CONFIRM_') ? 'Confirmation request' : 'Automatic text') ?>
              · <?= T::e(T::time((int) $row['created_at'])) ?> · <?= T::e(strtolower((string) $row['status'])) ?></div>
          </div>
        <?php endif; ?>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php if ($canAct && $customer !== null && !$customer->suppressed): ?>
      <form method="post" action="/conversations/<?= T::e($conversation->conversationId) ?>/reply" class="reply-box">
        <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>">
        <label class="field" for="reply">Reply</label>
        <textarea id="reply" name="text" maxlength="290" rows="3" placeholder="Type a reply. Your store name is added at the start. No links."></textarea>
        <div class="row-gap" style="margin-top:8px">
          <span class="muted tiny"><?= $sending ? 'Sends through the phone gateway, subject to who sending may reach.' : 'Sending is closed: the reply will wait in the outbox.' ?></span>
          <button class="btn primary" type="submit" style="margin-left:auto">Send reply</button>
        </div>
      </form>
    <?php endif; ?>
  </div>
</div>

<div>
  <?php if ($order !== null): ?>
  <div class="card">
    <h2>The order</h2>
    <dl class="kv">
      <dt>Order</dt><dd><a href="/orders/<?= T::e($order->orderId) ?>"><?= T::e($order->pancakeOrderId ?? $order->orderId) ?></a>
        <?php if ($storeName !== null): ?> <span class="chip info"><?= T::e($storeName) ?></span><?php endif; ?></dd>
      <dt>Status</dt><dd><span class="chip <?= T::statusTone($order->lifecycleState) ?>"><?= T::e(T::status($order->lifecycleState)) ?></span></dd>
      <dt>Risk</dt><dd><?= T::risk($order->riskLevel) ?> <span class="muted small"><?= number_format($order->riskScore, 1) ?></span></dd>
      <dt>Pay on delivery</dt><dd><?= T::e($order->totalPayable()) ?></dd>
      <dt>Items</dt><dd><?= T::e($order->itemSummary()) ?></dd>
      <dt>Address</dt><dd><?= T::e(trim($order->addressLine . ', ' . $order->shortAddress(), ', ')) ?></dd>
    </dl>
    <hr>
    <h3>Why it is flagged</h3>
    <?php if ($assessment === null || $assessment->reasons === []): ?>
      <p class="muted small">No active signals.</p>
    <?php else: ?>
      <ul class="reasons small"><?php foreach ($assessment->explanations() as $line): ?><li><?= T::e($line) ?></li><?php endforeach; ?></ul>
    <?php endif; ?>
  </div>
  <?php else: ?>
  <div class="card"><p class="muted">This conversation is not linked to an order. The customer may have several open orders, or none.</p></div>
  <?php endif; ?>

  <?php if ($interventions !== []): ?>
  <div class="card">
    <h2>Cases from this order</h2>
    <?php foreach ($interventions as $i): ?>
      <div style="border-top:1px solid var(--line); padding:8px 0" class="small">
        <span class="state"><?= T::e($i->type->value) ?></span>
        <span class="pill o-<?= $i->isOpen() ? 'FAILED' : 'SUCCESS' ?>"><?= T::e($i->status->value) ?></span>
        <div class="muted"><?= T::e($i->classificationIntent ?? implode(', ', array_map('strval', $i->triggerReasons))) ?><?= $i->outcome !== '' ? ' · ' . T::e($i->outcome) : '' ?></div>
        <?php if ($canAct && $i->isOpen()): ?>
          <form method="post" action="/interventions/<?= T::e($i->interventionId) ?>/close" class="row-gap" style="margin-top:6px">
            <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>">
            <button class="btn small good" name="outcome" value="resolved">Resolved</button>
            <button class="btn small danger" name="outcome" value="failed">Not resolved</button>
          </form>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>
</div>
