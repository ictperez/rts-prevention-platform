<?php use Rts\Infrastructure\Http\Template as T;
$tabs = ['attention' => 'Needs reply', 'waiting' => 'Waiting on customer', 'done' => 'Done', 'all' => 'All']; ?>
<div class="page-head">
  <div>
    <span class="eyebrow">Daily work</span>
    <h1>Conversations</h1>
  </div>
  <p class="sub">Texts from customers. Answer the ones under <strong>Needs reply</strong> first: a reply like "wala ako sa bahay bukas" warns us the delivery will fail, hours before it does.</p>
</div>

<nav class="tabs" aria-label="Show">
  <?php foreach ($tabs as $key => $label): ?>
    <a class="<?= $filter === $key ? 'on' : '' ?>" <?= $filter === $key ? 'aria-current="page"' : '' ?> href="/conversations?show=<?= T::e($key) ?>"><?= T::e($label) ?><span class="n"><?= (int) ($counts[$key] ?? 0) ?></span></a>
  <?php endforeach; ?>
</nav>

<div class="card flush">
<?php if ($conversations === []): ?>
  <div class="empty"><?= $filter === 'attention' ? '<strong>All answered</strong>No customer is waiting for a reply.' : '<strong>Nothing here</strong>' ?></div>
<?php else: ?>
  <div class="table-wrap"><table class="rtable click">
    <tr class="head"><th>Customer</th><th>Order</th><th>Last message</th><th>State</th></tr>
    <?php foreach ($conversations as $c): $o = $c->orderId !== null ? ($orders[$c->orderId] ?? null) : null; ?>
      <tr>
        <td class="lead"><a class="row" href="/conversations/<?= T::e($c->conversationId) ?>"><?= T::e($customers[$c->customerId] ?? 'Customer') ?></a>
          <?php if ($c->assignee !== null): ?><div class="muted tiny">handled by <?= T::e($c->assignee) ?></div><?php endif; ?></td>
        <td data-label="Order">
          <?php if ($o !== null): ?>
            <a href="/orders/<?= T::e($o->orderId) ?>"><?= T::e($o->pancakeOrderId ?? $o->orderId) ?></a> <?= T::risk($o->riskLevel) ?>
          <?php elseif ($c->orderId !== null): ?><span class="mono"><?= T::e($c->orderId) ?></span>
          <?php else: ?><span class="muted">not linked</span><?php endif; ?>
        </td>
        <td data-label="Last message" class="muted small"><?= T::e(T::ago($c->lastInboundAtMillis ?? $c->updatedAtMillis, $now)) ?></td>
        <td data-label="State"><span class="chip <?= $c->state->needsAttention() ? 'warm' : ($c->state->value === 'RESOLVED' ? 'ok' : 'info') ?>">
          <?= T::e(['OPEN' => 'Needs reply', 'PENDING_STAFF' => 'Needs reply', 'PENDING_CUSTOMER' => 'Waiting on customer', 'RESOLVED' => 'Done'][$c->state->value] ?? $c->state->value) ?></span></td>
      </tr>
    <?php endforeach; ?>
  </table></div>
<?php endif; ?>
</div>

<div class="card">
  <details class="section" <?= $quarantined !== [] ? 'open' : '' ?>>
  <summary>Texts from unknown numbers (<?= count($quarantined) ?>)</summary>
  <p class="muted small">Texts from numbers that match no customer. Kept, never thrown away: it may be someone whose order is under another number. Search the order by name on Orders.</p>
  <?php if ($quarantined === []): ?>
    <p class="muted">None.</p>
  <?php else: ?>
    <div class="table-wrap"><table class="rtable">
      <tr class="head"><th>Received</th><th>From</th><th>Message</th></tr>
      <?php foreach ($quarantined as $m): ?>
        <tr>
          <td class="muted small"><?= T::e(T::time((int) $m['received_at'])) ?></td>
          <td data-label="From" class="state"><?= T::e(\Rts\Domain\Order\PhoneNumber::mask((string) $m['from_e164'])) ?></td>
          <td data-label="Message"><?= T::e((string) $m['body']) ?></td>
        </tr>
      <?php endforeach; ?>
    </table></div>
  <?php endif; ?>
  </details>
</div>
