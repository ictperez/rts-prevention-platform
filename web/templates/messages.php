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

<?php if ($tab === 'queued'):
  $Q = \Rts\Application\QueuedTexts::class;
  $waitingTotal = array_sum($why);
  $sendable = ($why[$Q::READY] ?? 0) + ($why[$Q::OLD] ?? 0); ?>
<div class="card outbox-why">
  <h2>Why these are waiting</h2>
  <?php if ($waitingTotal === 0): ?>
    <p class="muted">Nothing is waiting to go.</p>
  <?php else: ?>
    <ul class="why-list">
      <?php foreach ([$Q::WITH_PHONE, $Q::READY, $Q::OLD, $Q::NO_PHONE, $Q::TEST_MODE, $Q::SENDING_OFF] as $key): if (($why[$key] ?? 0) === 0) { continue; } ?>
        <li><strong><?= (int) $why[$key] ?></strong> <?= T::e($Q::describe($key)) ?></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
  <?php if ($phone !== null): ?>
    <p class="<?= $phone['online'] ? 'muted' : 'st-bad' ?>"><?= $phone['at'] === null
      ? 'No sending phone is connected. Open the gateway app on the phone and check it is switched on.'
      : ($phone['online'] ? 'Last check-in from the phone: ' . T::e(T::time((int) $phone['at'])) . '.'
        : 'Last check-in from the phone: ' . T::e(T::time((int) $phone['at'])) . '. Open the gateway app on the phone: texts only go while it is running and online.') ?></p>
  <?php endif; ?>
  <?php if ($canSend && $sendable > 0): ?>
    <form method="post" action="/messages/send-waiting" class="inline">
      <?= T::csrf() ?><input type="hidden" name="back" value="/messages?show=queued">
      <button class="btn primary" type="submit"><?= T::icon('send') ?>Send waiting texts now</button>
    </form>
    <p class="muted small">Gives them to the phone now instead of at the next sync. Automatic texts over a day old go in today's wording, and only if they still fit the order; replies over a day old are marked expired.</p>
  <?php endif; ?>
</div>
<?php endif; ?>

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
