<?php use Rts\Infrastructure\Http\Template as T; ?>
<h1>Conversations</h1>
<p class="sub">A customer who texts “wala ako sa bahay bukas” has just told the platform the parcel will
   fail — hours before it does. Inbound messages are the richest RTS signal there is.</p>

<div class="card">
<?php if ($conversations === []): ?>
  <p class="muted">No conversations yet.</p>
<?php else: ?>
  <table>
    <tr><th>State</th><th>Customer</th><th>Order</th><th>Last inbound</th><th>Awaiting</th><th></th></tr>
    <?php foreach ($conversations as $c): ?>
      <tr>
        <td><span class="pill <?= $c->state->needsAttention() ? 'r-MEDIUM' : 'r-LOW' ?>">
          <?= T::e($c->state->value) ?></span></td>
        <td><?= T::e($customers[$c->customerId] ?? $c->customerId) ?></td>
        <td>
          <?php if ($c->orderId !== null): ?>
            <a class="row" href="/orders/<?= T::e($c->orderId) ?>"><?= T::e($c->orderId) ?></a>
          <?php else: ?>
            <span class="muted">not linked to an order</span>
          <?php endif; ?>
        </td>
        <td class="muted">
          <?= $c->lastInboundAtMillis === null ? '—' : T::e(date('Y-m-d H:i', intdiv($c->lastInboundAtMillis, 1000))) ?>
        </td>
        <td class="muted"><?= T::e($c->awaitingReplyContext ?? '—') ?></td>
        <td><a class="row" href="/conversations/<?= T::e($c->conversationId) ?>">open →</a></td>
      </tr>
    <?php endforeach; ?>
  </table>
<?php endif; ?>
</div>

<div class="card">
  <h2>Quarantined senders</h2>
  <p class="muted" style="margin-top:0">Messages from numbers the platform could not match to a
     customer. <strong>Stored, never discarded</strong> — an unmatched message is still a live person
     trying to reach the seller, possibly about an order placed under a different number.</p>
  <?php if ($quarantined === []): ?>
    <p class="muted">None.</p>
  <?php else: ?>
    <table>
      <tr><th>Received</th><th>From</th><th>Message</th></tr>
      <?php foreach ($quarantined as $m): ?>
        <tr>
          <td class="muted"><?= T::e(date('Y-m-d H:i', intdiv((int) $m['received_at'], 1000))) ?></td>
          <td class="state"><?= T::e(\Rts\Domain\Order\PhoneNumber::mask((string) $m['from_e164'])) ?></td>
          <td><?= T::e((string) $m['body']) ?></td>
        </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</div>
