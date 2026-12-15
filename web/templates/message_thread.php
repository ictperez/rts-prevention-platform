<?php use Rts\Infrastructure\Http\Template as T;
$canAct = isset($staffRole) && $staffRole->canAct();
$sending = !empty($gates['SMS_ALLOW_SEND']);
$stateWords = ['OPEN' => 'Needs reply', 'PENDING_STAFF' => 'Needs reply', 'PENDING_CUSTOMER' => 'Waiting on customer', 'RESOLVED' => 'Done'];
$statusTone = static fn (string $s): string => match ($s) { 'DELIVERED', 'SENT' => 'ok', 'QUEUED' => 'warm', 'SEND_FAILED', 'EXPIRED', 'CANCELLED' => 'bad', default => '' };
$listQuery = array_filter(['show' => $tab !== 'all' ? $tab : null, 'q' => $search !== '' ? $search : null, 'page' => $page > 1 ? $page : null], static fn ($v): bool => $v !== null);
$listLink = '/messages' . ($listQuery !== [] ? '?' . http_build_query($listQuery) : '');
$customer = $thread['customer'];
$conversation = $thread['active'];
$back = '/messages?' . http_build_query(array_filter(['c' => $customer->customerId, 'conv' => $conversation?->conversationId] + $listQuery, static fn ($v): bool => $v !== null && $v !== '')); ?>
<div class="crumb"><a href="<?= T::e($listLink) ?>"><?= T::icon('back') ?>All messages</a></div>
<div class="page-head">
  <div>
    <h1><?= T::e($customer->name) ?></h1>
  </div>
  <p class="sub row-gap">
    <span class="muted"><?= T::e($customer->maskedPhone()) ?></span>
    <?php if ($customer->suppressed): ?><span class="chip bad">opted out of texts</span><?php endif; ?>
    <?php if ($conversation !== null): ?>
      <span class="chip <?= $conversation->state->needsAttention() ? 'warm' : ($conversation->state->value === 'RESOLVED' ? 'ok' : 'info') ?>"><?= T::e($stateWords[$conversation->state->value] ?? '') ?></span>
      <?php if ($conversation->assignee !== null): ?><span class="muted small">handled by <?= T::e($conversation->assignee) ?></span><?php endif; ?>
    <?php endif; ?>
    <a class="small" href="/customers/<?= T::e(rawurlencode($customer->customerId)) ?>">Customer page</a>
  </p>
</div>

<div class="grid2 thread-page">
<div>
  <div class="card">
      <?php if ($canAct): ?>
        <div class="row-gap thread-actions" style="margin-top:0">
          <?php if ($order !== null && !$order->lifecycleState->isTerminal()): ?>
            <form class="inline" method="post" action="/orders/<?= T::e($order->orderId) ?>/request-confirmation">
              <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>">
              <button class="btn small primary" type="submit" title="Texts the customer asking them to reply OO or YES"><?= T::icon('send') ?>Ask to confirm</button>
            </form>
            <form class="inline" method="post" action="/orders/<?= T::e($order->orderId) ?>/record-confirmation">
              <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>"><input type="hidden" name="how" value="sms">
              <button class="btn small good" type="submit" title="The customer already said yes in this chat: record it and bring the risk back to None"><?= T::icon('check') ?>Customer confirmed</button>
            </form>
          <?php endif; ?>
          <?php if ($conversation !== null): ?>
            <form class="inline" method="post" action="/conversations/<?= T::e($conversation->conversationId) ?>/state">
              <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>">
              <?php if ($conversation->state->value === 'RESOLVED'): ?>
                <input type="hidden" name="resolved" value="0"><button class="btn small" type="submit">Reopen</button>
              <?php else: ?>
                <input type="hidden" name="resolved" value="1"><button class="btn small" type="submit" title="Nothing more to answer"><?= T::icon('check') ?>Mark done</button>
              <?php endif; ?>
            </form>
          <?php endif; ?>
          <?php if ($order !== null): ?><a class="btn small" href="/orders/<?= T::e($order->orderId) ?>"><?= T::icon('box') ?>Open order</a><?php endif; ?>
        </div>
      <?php endif; ?>

      <?php if ($thread['items'] === []): ?>
        <p class="muted">No texts recorded.</p>
      <?php else: ?>
        <div class="thread">
        <?php foreach ($thread['items'] as $item): ?>
          <?php if ($item['in']): $m = $item['message']; ?>
            <div class="bubble in">
              <?= T::e($m->body) ?>
              <div class="meta">Customer · <?= T::e(T::time($m->createdAtMillis)) ?></div>
              <?php if ($m->classification !== null): $c = $m->classification; ?>
                <div class="small" style="margin-top:6px"><span class="chip <?= $c->requiresHuman() ? 'warm' : 'teal' ?>"><?= T::e($c->primaryIntent->describe()) ?></span></div>
                <?php if ($m->refusals !== []): ?>
                  <div class="small" style="margin-top:6px"><strong>Not done automatically, because:</strong>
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
                      <?php if ($m->resultingRiskLevel !== null): ?> · risk now <span class="risk r-<?= T::e($m->resultingRiskLevel) ?>"><?= T::e(T::words($m->resultingRiskLevel)) ?></span><?php endif; ?></div>
                  </div>
                </details>
              <?php endif; ?>
            </div>
          <?php else: $row = $item['row']; $status = (string) $row['status']; $held = in_array($status, ['QUEUED', 'CANCELLED', 'EXPIRED', 'SEND_FAILED'], true);
            $id = (string) $row['message_id']; ?>
            <div class="bubble out <?= $held ? 'held' : '' ?>">
              <?= T::e($row['body']) ?>
              <div class="meta"><?= str_starts_with($id, 'msg_STAFF_') ? 'Staff reply' : (str_starts_with($id, 'msg_CONFIRM_') ? 'Confirmation request' : (str_starts_with($id, 'msg_ADDRCHECK_') ? 'Address check' : (str_starts_with($id, 'msg_HAND_') ? 'Saved text, sent by staff' : 'Automatic text'))) ?>
                <?php if ($row['order_id'] !== null && $row['order_id'] !== ($order?->orderId)): ?>· another order<?php endif; ?>
                · <?= T::e(T::time((int) $row['created_at'])) ?> · <strong class="st-<?= T::e($statusTone($status)) ?>"><?= T::e(T::words($status)) ?></strong>
                <?php if (in_array($status, ['CANCELLED', 'EXPIRED'], true) && (string) $row['detail'] !== ''): ?><span> (<?= T::e(mb_strimwidth((string) $row['detail'], 0, 60, '…')) ?>)</span><?php endif; ?>
                <?php if (isset($why[$id])): ?><span> (<?= T::e(\Rts\Application\QueuedTexts::describe($why[$id])) ?>)</span><?php endif; ?></div>
            </div>
          <?php endif; ?>
        <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <?php if ($canAct && !$customer->suppressed): ?>
        <form method="post" action="<?= $conversation !== null ? '/conversations/' . T::e($conversation->conversationId) . '/reply' : '/messages/customer/' . T::e($customer->customerId) . '/reply' ?>" class="reply-box">
          <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>">
          <label class="field" for="reply"><?= $conversation !== null ? 'Reply to the customer' : 'Text the customer' ?></label>
          <textarea id="reply" name="text" maxlength="290" rows="3" required placeholder="Type a reply in Tagalog or English. Do not promise anything that has not happened yet."></textarea>
          <div class="field-hint">The store name is added at the start; the whole text may be up to 300 characters. Links are not allowed: a reply with one is refused.</div>
          <div class="row-gap" style="margin-top:8px">
            <span class="muted tiny"><?= $sending ? 'Sends through the phone, subject to test mode or Live.' : 'Sending is off: the reply waits until it is switched on.' ?></span>
            <button class="btn primary" type="submit" style="margin-left:auto"><?= $conversation !== null ? 'Send reply' : 'Send text' ?></button>
          </div>
        </form>
      <?php endif; ?>

      <?php if ($canAct && !$customer->suppressed && $customerOrders !== [] && $savedTexts !== []):
        $hp = $handPreview ?? null;
        $pickedOrder = $hp['orderId'] ?? ($order?->orderId ?? $customerOrders[0]->orderId);
        $pickedText = $hp['templateId'] ?? array_key_first($savedTexts); ?>
        <details class="more" id="send-text" <?= $hp !== null ? 'open' : '' ?>>
          <summary>Send a saved text</summary>
          <div>
            <form method="get" action="/messages#send-text" class="send-text-pick">
              <input type="hidden" name="c" value="<?= T::e($customer->customerId) ?>">
              <?php if ($conversation !== null): ?><input type="hidden" name="conv" value="<?= T::e($conversation->conversationId) ?>"><?php endif; ?>
              <?php foreach ($listQuery as $k => $v): ?><input type="hidden" name="<?= T::e((string) $k) ?>" value="<?= T::e((string) $v) ?>"><?php endforeach; ?>
              <label><span class="field">Text</span>
                <select name="tpl">
                  <?php foreach ($savedTexts as $id => $t): ?>
                    <option value="<?= T::e($id) ?>" <?= $id === $pickedText ? 'selected' : '' ?>><?= T::e($t['name']) ?><?= $t['on'] ? '' : ' (off for automatic sending)' ?></option>
                  <?php endforeach; ?>
                </select></label>
              <label><span class="field">For order</span>
                <select name="ord">
                  <?php foreach ($customerOrders as $o): ?>
                    <option value="<?= T::e($o->orderId) ?>" <?= $o->orderId === $pickedOrder ? 'selected' : '' ?>><?= T::e(($o->pancakeOrderId ?? $o->orderId) . ' · ' . T::status($o->lifecycleState)) ?></option>
                  <?php endforeach; ?>
                </select></label>
              <button class="btn small" type="submit">Preview</button>
            </form>
            <?php if ($hp !== null): ?>
              <?php if ($hp['ok']): ?>
                <div class="thread" style="margin-top:12px"><div class="bubble out held"><?= T::e($hp['body']) ?>
                  <div class="meta">Preview · <?= (int) $hp['parts'] ?> part(s) · not sent yet</div></div></div>
                <form method="post" action="/orders/<?= T::e($hp['orderId']) ?>/send-text" class="row-gap" style="margin-top:8px">
                  <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>"><input type="hidden" name="template_id" value="<?= T::e($hp['templateId']) ?>">
                  <span class="muted tiny"><?= $sending ? 'Sends through the phone, subject to test mode or Live.' : 'Sending is off: the text waits until it is switched on.' ?></span>
                  <button class="btn primary" type="submit" style="margin-left:auto"><?= T::icon('send') ?>Send this text</button>
                </form>
              <?php else: ?>
                <p class="small" style="margin-top:10px"><span class="chip bad">Cannot be made</span> <?= T::e($hp['problem']) ?></p>
              <?php endif; ?>
            <?php endif; ?>
            <p class="field-hint">For when an automatic text did not go. Pick the text and the order, check the preview, then send. It goes through the phone like any text, and a text that is off for automatic sending can still be sent here.</p>
          </div>
        </details>
      <?php endif; ?>

      <?php if ($canAct && !$customer->suppressed): ?>
        <details class="more">
          <summary>Customer asked to stop receiving texts</summary>
          <div>
            <form method="post" action="/customers/<?= T::e($customer->customerId) ?>/opt-out">
              <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>">
              <label class="check"><input type="checkbox" name="confirm" value="yes" required> Yes, the customer asked us to stop. Staff cannot undo this.</label>
              <div style="margin-top:8px"><button class="btn danger small" type="submit">Opt out this customer</button></div>
            </form>
          </div>
        </details>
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
        <dt>Risk</dt><dd><?= T::risk($order->riskLevel) ?></dd>
        <dt>To collect (COD)</dt><dd><?= T::e($order->totalPayable()) ?></dd>
        <dt>Items</dt><dd><?= T::e($order->itemSummary()) ?></dd>
        <dt>Address</dt><dd><?= T::e(trim($order->addressLine . ', ' . $order->shortAddress(), ', ')) ?></dd>
      </dl>
      <?php if ($assessment !== null && $assessment->reasons !== []): ?>
        <details class="more"><summary>Why it is flagged</summary>
          <ul class="reasons small"><?php foreach ($assessment->explanations() as $line): ?><li><?= T::e($line) ?></li><?php endforeach; ?></ul>
        </details>
      <?php endif; ?>
      <?php foreach ($interventions as $i): ?>
        <div style="border-top:1px solid var(--line); padding:8px 0" class="small">
          <strong><?= T::e($i->type->describe()) ?></strong>
          <span class="pill o-<?= $i->isOpen() ? 'FAILED' : 'SUCCESS' ?>"><?= T::e(T::words($i->status->value)) ?></span>
          <div class="muted"><?= T::e($i->classificationIntent !== null ? T::words($i->classificationIntent) : implode(', ', array_map(static fn ($r): string => T::words((string) $r), $i->triggerReasons))) ?><?= $i->outcome !== '' ? ' · ' . T::e($i->outcome) : '' ?></div>
          <?php if ($canAct && $i->isOpen()): ?>
            <form method="post" action="/interventions/<?= T::e($i->interventionId) ?>/close" class="row-gap" style="margin-top:6px">
              <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>">
              <button class="btn small good" name="outcome" value="resolved">Done, sorted</button>
              <button class="btn small danger" name="outcome" value="failed">Could not sort it</button>
            </form>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if ($order === null): ?>
    <div class="card"><p class="muted">No order linked to these texts.</p></div>
    <?php endif; ?>
</div>
</div>
