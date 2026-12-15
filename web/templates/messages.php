<?php use Rts\Infrastructure\Http\Template as T;
$canAct = isset($staffRole) && $staffRole->canAct();
$sending = !empty($gates['SMS_ALLOW_SEND']);
$link = static fn (array $extra): string => '/messages?' . http_build_query(array_filter(
    ['show' => $tab !== 'all' ? $tab : null, 'q' => $search !== '' ? $search : null] + $extra,
    static fn ($v): bool => $v !== null && $v !== '',
));
$stateWords = ['OPEN' => 'Needs reply', 'PENDING_STAFF' => 'Needs reply', 'PENDING_CUSTOMER' => 'Waiting on customer', 'RESOLVED' => 'Done'];
$statusTone = static fn (string $s): string => match ($s) { 'DELIVERED', 'SENT' => 'ok', 'QUEUED' => 'warm', 'SEND_FAILED', 'EXPIRED', 'CANCELLED' => 'bad', default => '' };
$customer = $thread['customer'] ?? null;
$conversation = $thread['active'] ?? null;
$back = $customer !== null ? $link(['c' => $customer->customerId, 'conv' => $conversation?->conversationId]) : '/messages'; ?>
<div class="page-head">
  <div>
    <h1>Messages</h1>
  </div>
</div>

<div class="inbox<?= $thread !== null ? ' has-thread' : '' ?>">
  <aside class="inbox-side">
    <div class="card flush inbox-list">
      <div class="inbox-tools">
        <nav class="inbox-tabs" aria-label="Show">
          <?php foreach (\Rts\Application\MessageInbox::TABS as $key => $label): ?>
            <a class="<?= $tab === $key ? 'on' : '' ?>" <?= $tab === $key ? 'aria-current="page"' : '' ?>
               href="<?= T::e('/messages' . (($qs = http_build_query(array_filter(['show' => $key !== 'all' ? $key : null, 'q' => $search !== '' ? $search : null]))) !== '' ? '?' . $qs : '')) ?>"><?= T::e($label) ?><span class="n"><?= (int) ($tabCounts[$key] ?? 0) ?></span></a>
          <?php endforeach; ?>
        </nav>
        <form method="get" action="/messages" class="inbox-search" role="search">
          <?php if ($tab !== 'all'): ?><input type="hidden" name="show" value="<?= T::e($tab) ?>"><?php endif; ?>
          <input type="search" name="q" value="<?= T::e($search) ?>" placeholder="Name, order no. or last 4 digits" aria-label="Find a customer">
          <button class="btn small" type="submit">Find</button>
        </form>
      </div>
      <?php if ($rows === []): ?>
        <div class="empty"><?= $search !== '' ? '<strong>No match</strong>Try another name or order number.'
          : ($tab === 'attention' ? '<strong>All answered</strong>No customer is waiting for a reply.' : '<strong>Nothing here</strong>') ?></div>
      <?php else: ?>
        <ul class="inbox-items">
        <?php foreach ($rows as $r): $c = $r['customer']; $on = $c->customerId === $chosen; ?>
          <li><a class="inbox-item<?= $on ? ' on' : '' ?><?= $r['bucket'] === 'attention' ? ' attention' : '' ?>" href="<?= T::e($link(['c' => $c->customerId])) ?>"<?= $on ? ' aria-current="true"' : '' ?>>
            <span class="who"><strong><?= T::e($c->name) ?></strong><span class="when"><?= T::e(T::ago($r['lastAt'], $now)) ?></span></span>
            <span class="preview"><?= $r['fromCustomer'] ? '' : '<span class="muted">You: </span>' ?><?= T::e(mb_strimwidth($r['preview'], 0, 90, '…')) ?></span>
            <span class="tags">
              <?php if ($r['bucket'] === 'attention'): ?><span class="chip warm">Needs reply</span>
              <?php elseif ($r['bucket'] === 'waiting'): ?><span class="chip info">Waiting on customer</span><?php endif; ?>
              <?php if ($r['queued'] > 0): ?><span class="chip warm"><?= (int) $r['queued'] ?> not sent yet</span>
              <?php elseif ($r['lastStatus'] !== ''): ?><span class="chip <?= $statusTone($r['lastStatus']) ?>"><?= T::e(T::words($r['lastStatus'])) ?></span><?php endif; ?>
              <?php if ($c->suppressed): ?><span class="chip bad">opted out</span><?php endif; ?>
            </span>
          </a></li>
        <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>

    <div class="card">
      <details class="section">
        <summary>Our texts by status</summary>
        <?php if ($counts === []): ?>
          <p class="muted">No texts yet.</p>
        <?php else: ?>
          <div class="row-gap" style="margin-top:8px">
            <?php foreach ($counts as $status => $n): ?><span class="chip <?= $statusTone((string) $status) ?>"><?= T::e(T::words((string) $status)) ?> · <?= (int) $n ?></span><?php endforeach; ?>
          </div>
          <ul class="small muted">
            <li><strong>Queued</strong>: made, but test mode or a switch keeps it from going, so it waits. A waiting text always has the current wording.</li>
            <li><strong>Sent</strong> / <strong>Delivered</strong>: the phone sent it; delivered means the network confirmed it reached the handset.</li>
            <li><strong>Send failed</strong> / <strong>Expired</strong> / <strong>Cancelled</strong>: it did not go out and will not.</li>
          </ul>
        <?php endif; ?>
      </details>
      <details class="section">
        <summary>Texts from unknown numbers (<?= count($quarantined) ?>)</summary>
        <p class="muted small">From numbers that match no customer. Kept: it may be someone whose order is under another number. Search the order by name on Orders.</p>
        <?php foreach ($quarantined as $m): ?>
          <div class="small" style="border-top:1px solid var(--line);padding:6px 0">
            <span class="muted"><?= T::e(\Rts\Domain\Order\PhoneNumber::mask((string) $m['from_e164'])) ?> · <?= T::e(T::time((int) $m['received_at'])) ?></span>
            <div><?= T::e((string) $m['body']) ?></div>
          </div>
        <?php endforeach; ?>
      </details>
    </div>
  </aside>

  <section class="inbox-main" aria-label="Texts with this customer">
  <?php if ($thread === null): ?>
    <div class="card"><div class="empty"><?php if ($chosen !== ''): ?><strong>Customer not found</strong><?php else: ?><strong>Pick a customer</strong>Their texts and ours show here, in order.<?php endif; ?></div></div>
  <?php else: ?>
    <div class="crumb inbox-back"><a href="<?= T::e(rtrim($link([]), '?')) ?>"><?= T::icon('back') ?>All messages</a></div>
    <div class="card">
      <div class="thread-head">
        <h2 style="margin:0"><a href="/customers/<?= T::e(rawurlencode($customer->customerId)) ?>"><?= T::e($customer->name) ?></a></h2>
        <p class="sub row-gap" style="margin:4px 0 0">
          <span class="muted"><?= T::e($customer->maskedPhone()) ?></span>
          <?php if ($customer->suppressed): ?><span class="chip bad">opted out of texts</span><?php endif; ?>
          <?php if ($conversation !== null): ?>
            <span class="chip <?= $conversation->state->needsAttention() ? 'warm' : ($conversation->state->value === 'RESOLVED' ? 'ok' : 'info') ?>"><?= T::e($stateWords[$conversation->state->value] ?? '') ?></span>
            <?php if ($conversation->assignee !== null): ?><span class="muted small">handled by <?= T::e($conversation->assignee) ?></span><?php endif; ?>
          <?php endif; ?>
        </p>
      </div>

      <?php if ($canAct): ?>
        <div class="row-gap thread-actions">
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
              <div class="meta"><?= str_starts_with($id, 'msg_STAFF_') ? 'Staff reply' : (str_starts_with($id, 'msg_CONFIRM_') ? 'Confirmation request' : 'Automatic text') ?>
                <?php if ($row['order_id'] !== null && $row['order_id'] !== ($order?->orderId)): ?>· another order<?php endif; ?>
                · <?= T::e(T::time((int) $row['created_at'])) ?> · <strong class="st-<?= T::e($statusTone($status)) ?>"><?= T::e(T::words($status)) ?></strong>
                <?php if ($status === 'CANCELLED' && (string) $row['detail'] !== ''): ?><span> (<?= T::e(mb_strimwidth((string) $row['detail'], 0, 60, '…')) ?>)</span><?php endif; ?></div>
            </div>
          <?php endif; ?>
        <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <?php if ($canAct && $conversation !== null && !$customer->suppressed): ?>
        <form method="post" action="/conversations/<?= T::e($conversation->conversationId) ?>/reply" class="reply-box">
          <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>">
          <label class="field" for="reply">Reply to the customer</label>
          <textarea id="reply" name="text" maxlength="290" rows="3" required placeholder="Type a reply in Tagalog or English. Do not promise anything that has not happened yet."></textarea>
          <div class="field-hint">The store name is added at the start; the whole text may be up to 300 characters. Links are not allowed: a reply with one is refused.</div>
          <div class="row-gap" style="margin-top:8px">
            <span class="muted tiny"><?= $sending ? 'Sends through the phone, subject to test mode or Live.' : 'Sending is off: the reply waits until it is switched on.' ?></span>
            <button class="btn primary" type="submit" style="margin-left:auto">Send reply</button>
          </div>
        </form>
      <?php elseif ($canAct && $conversation === null && !$customer->suppressed): ?>
        <p class="muted small" style="margin-top:12px">You can reply here once the customer texts back.</p>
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
  <?php endif; ?>
  </section>
</div>
