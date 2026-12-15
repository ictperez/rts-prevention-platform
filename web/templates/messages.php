<?php use Rts\Infrastructure\Http\Template as T;
$statusTone = static fn (string $s): string => match ($s) { 'DELIVERED', 'SENT' => 'ok', 'QUEUED' => 'warm', 'SEND_FAILED', 'EXPIRED', 'CANCELLED' => 'bad', default => '' };
$link = static function (array $changes) use ($tab, $search, $list): string {
    $q = array_filter(array_merge(['show' => $tab !== 'all' ? $tab : null, 'q' => $search !== '' ? $search : null, 'page' => $list['page'] > 1 ? $list['page'] : null], $changes),
        static fn ($v): bool => $v !== null && $v !== '' && $v !== 1);

    return '/messages' . ($q !== [] ? '?' . http_build_query($q) : '');
};
$rows = $list['rows']; ?>
<div class="page-head">
  <div>
    <h1>Messages</h1>
  </div>
</div>

<nav class="tabs" aria-label="Show">
  <?php foreach (\Rts\Application\MessageInbox::TABS as $key => $label): ?>
    <a class="<?= $tab === $key ? 'on' : '' ?>" <?= $tab === $key ? 'aria-current="page"' : '' ?> href="<?= T::e($link(['show' => $key !== 'all' ? $key : null, 'page' => null])) ?>"><?= T::e($label) ?><span class="n"><?= (int) ($list['counts'][$key] ?? 0) ?></span></a>
  <?php endforeach; ?>
</nav>

<div class="card">
  <form method="get" action="/messages" class="find-row" role="search">
    <?php if ($tab !== 'all'): ?><input type="hidden" name="show" value="<?= T::e($tab) ?>"><?php endif; ?>
    <label class="field" for="msg-q">Find a customer</label>
    <div class="row-gap" style="flex-wrap:nowrap">
      <input id="msg-q" type="search" name="q" value="<?= T::e($search) ?>" placeholder="Name, order number, or last 4 digits of the phone" style="flex:1;min-width:0">
      <button class="btn primary" type="submit"><?= T::icon('search') ?>Search</button>
      <?php if ($search !== ''): ?><a class="btn" href="<?= T::e($link(['q' => null, 'page' => null])) ?>">Clear</a><?php endif; ?>
    </div>
  </form>
</div>

<?php if ($outbox !== null):
  $Q = \Rts\Application\QueuedTexts::class;
  $onPhone = count(array_filter($outbox['rows'], static fn (array $r): bool => $r['why'] === $Q::ON_PHONE || $r['why'] === $Q::WITH_PHONE));
  $whyTone = static fn (string $w): string => match ($w) { $Q::ON_PHONE, $Q::WITH_PHONE, $Q::READY => 'info', $Q::OLD => 'bad', default => 'warm' };
  $phone = $outbox['phone']; ?>
<div class="card flush">
<?php if ($outbox['rows'] === []): ?>
  <div class="empty"><?= $search !== '' ? '<strong>No match</strong>Try another name or order number.' : '<strong>Outbox is empty</strong>Every text has gone.' ?></div>
<?php else: ?>
  <form method="post" action="/messages/outbox">
    <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($link([])) ?>"><input type="hidden" name="q" value="<?= T::e($search) ?>">
    <div class="batch-bar">
      <label class="check small phone-only"><input type="checkbox" data-tick-all <?= $outbox['selectAll'] ? 'checked' : '' ?>> Select all</label>
      <noscript><a class="btn small" href="<?= T::e($link(['sel' => $outbox['selectAll'] ? null : 'all'])) ?>"><?= $outbox['selectAll'] ? 'Clear ticks' : 'Select all' ?></a></noscript>
      <?php if ($outbox['total'] > count($outbox['rows'])): ?>
        <label class="check small"><input type="checkbox" name="every" value="1"> All <?= (int) $outbox['total'] ?> in the Outbox</label>
      <?php endif; ?>
      <span class="grow"></span>
      <?php if ($canSend): ?><button class="btn primary small" type="submit" name="do" value="send"><?= T::icon('send') ?>Send now</button><?php endif; ?>
      <?php if ($canStop): ?><button class="btn small" type="submit" name="do" value="stop">Don't send</button><?php endif; ?>
    </div>
    <?php if ($phone !== null && !$phone['online']): ?>
      <p class="batch-note st-bad"><?= $phone['at'] === null ? 'No sending phone is connected.' : 'The phone last checked in ' . T::e(T::ago((int) $phone['at'], $now)) . '.' ?> Open the gateway app on the phone: texts only go while it runs.</p>
    <?php elseif ($onPhone > 0): ?>
      <p class="batch-note muted small">“On the phone” texts send by themselves: the phone sends up to <?= (int) $outbox['pace']['parts'] ?> SMS parts every <?= (int) $outbox['pace']['minutes'] ?> minutes (about <?= intdiv((int) $outbox['pace']['parts'], 2) ?> texts) to keep the SIM safe.</p>
    <?php endif; ?>
    <div class="table-wrap"><table class="rtable msg-table outbox-table">
      <tr class="head"><th class="tick"><input type="checkbox" class="tick-all" data-tick-all aria-label="Select all texts on this page" <?= $outbox['selectAll'] ? 'checked' : '' ?>></th><th>Customer</th><th>Order</th><th>Text</th><th>Status</th><th>Made</th></tr>
      <?php foreach ($outbox['rows'] as $r): $id = (string) $r['message_id']; ?>
        <tr>
          <td class="tick"><input type="checkbox" name="ids[]" value="<?= T::e($id) ?>" id="t-<?= T::e($id) ?>" <?= $outbox['selectAll'] ? 'checked' : '' ?> aria-label="Tick this text"></td>
          <td class="lead"><?php if ($r['customer_id'] !== null): ?><a href="<?= T::e($link(['c' => (string) $r['customer_id'], 'sel' => null])) ?>"><?= T::e((string) ($r['customer_name'] ?? 'Customer')) ?></a><?php else: ?><span class="muted">no customer</span><?php endif; ?>
            <div class="muted tiny"><?= T::e(\Rts\Domain\Order\PhoneNumber::mask((string) $r['to_e164'])) ?></div></td>
          <td data-label="Order" class="nowrap"><?php if ($r['order_id'] !== null): ?><a href="/orders/<?= T::e((string) $r['order_id']) ?>"><?= T::e((string) ($r['pancake_order_id'] ?? $r['order_id'])) ?></a>
            <?php $risk = \Rts\Domain\Order\RiskLevel::tryFrom((string) ($r['rts_risk_level'] ?? '')); if ($risk !== null): ?><?= T::risk($risk) ?><?php endif; ?>
            <?php else: ?><span class="muted">none</span><?php endif; ?></td>
          <td data-label="Text" class="msg-preview"><label for="t-<?= T::e($id) ?>"><?= T::e(mb_strimwidth((string) $r['body'], 0, 60, '…')) ?></label></td>
          <td data-label="Status"><span class="chip <?= $whyTone($r['why']) ?>"><?= T::e($Q::describe($r['why'])) ?></span></td>
          <td data-label="Made" class="muted small nowrap"><?= T::e(T::ago((int) $r['created_at'], $now)) ?></td>
        </tr>
      <?php endforeach; ?>
    </table></div>
  </form>
  <div class="pager">
    <span class="muted small"><?= (int) $outbox['total'] ?> text<?= $outbox['total'] === 1 ? '' : 's' ?> waiting · page <?= (int) $outbox['page'] ?> of <?= (int) $outbox['pages'] ?></span>
    <span class="row-gap">
      <?php if ($outbox['page'] > 1): ?><a class="btn small" href="<?= T::e($link(['page' => $outbox['page'] - 1])) ?>">← Previous</a><?php endif; ?>
      <?php if ($outbox['page'] < $outbox['pages']): ?><a class="btn small" href="<?= T::e($link(['page' => $outbox['page'] + 1])) ?>">Next →</a><?php endif; ?>
    </span>
  </div>
<?php endif; ?>
</div>
<?php else: ?>
<div class="card flush">
<?php if ($rows === []): ?>
  <div class="empty"><?= $search !== '' ? '<strong>No match</strong>Try another name or order number.'
    : ($tab === 'attention' ? '<strong>All answered</strong>No customer is waiting for a reply.' : '<strong>Nothing here</strong>') ?></div>
<?php else: ?>
  <div class="table-wrap"><table class="rtable click msg-table">
    <tr class="head"><th>Customer</th><th>Order</th><th>Last text</th><th>Status</th><th>When</th></tr>
    <?php foreach ($rows as $r): $c = $r['customer']; ?>
      <tr class="<?= $r['bucket'] === 'attention' ? 'unread' : '' ?>">
        <td class="lead"><a class="row" href="<?= T::e($link(['c' => $c->customerId])) ?>"><?= T::e($c->name) ?></a>
          <div class="muted tiny"><?= T::e($c->maskedPhone()) ?></div></td>
        <td data-label="Order" class="nowrap">
          <?php if ($r['order'] !== null): ?><a href="/orders/<?= T::e($r['order']['orderId']) ?>"><?= T::e($r['order']['number']) ?></a> <?= T::risk($r['order']['risk']) ?>
          <?php else: ?><span class="muted">none</span><?php endif; ?></td>
        <td data-label="Last text" class="msg-preview"><?= $r['fromCustomer'] ? '<span class="from">Customer:</span> ' : '<span class="muted">You:</span> ' ?><?= T::e(mb_strimwidth($r['preview'], 0, 60, '…')) ?></td>
        <td data-label="Status"><span class="row-gap" style="gap:4px">
          <?php if ($r['bucket'] === 'attention'): ?><span class="chip warm">Needs reply</span>
          <?php elseif ($r['bucket'] === 'waiting'): ?><span class="chip info">Waiting on customer</span><?php endif; ?>
          <?php if ($r['queued'] > 0): ?><span class="chip warm"><?= (int) $r['queued'] ?> in Outbox</span>
          <?php elseif ($r['lastStatus'] !== ''): ?><span class="chip <?= $statusTone($r['lastStatus']) ?>"><?= T::e(T::words($r['lastStatus'])) ?></span><?php endif; ?>
          <?php if ($c->suppressed): ?><span class="chip bad">opted out</span><?php endif; ?>
        </span></td>
        <td data-label="When" class="muted small nowrap"><?= T::e(T::ago($r['lastAt'], $now)) ?></td>
      </tr>
    <?php endforeach; ?>
  </table></div>
  <div class="pager">
    <span class="muted small"><?= (int) $list['total'] ?> customer<?= $list['total'] === 1 ? '' : 's' ?> · page <?= (int) $list['page'] ?> of <?= (int) $list['pages'] ?></span>
    <span class="row-gap">
      <?php if ($list['page'] > 1): ?><a class="btn small" href="<?= T::e($link(['page' => $list['page'] - 1])) ?>">← Previous</a><?php endif; ?>
      <?php if ($list['page'] < $list['pages']): ?><a class="btn small" href="<?= T::e($link(['page' => $list['page'] + 1])) ?>">Next →</a><?php endif; ?>
    </span>
  </div>
<?php endif; ?>
</div>

<?php endif; ?>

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
