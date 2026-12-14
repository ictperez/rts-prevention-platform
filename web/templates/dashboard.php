<?php use Rts\Infrastructure\Http\Template as T;
$sending = !empty($gates['SMS_ALLOW_SEND']); ?>
<div class="page-head">
  <h1>Dashboard</h1>
  <p class="sub">Orders likely to come back, and why. Risk is recalculated from each order's own data on every change.</p>
</div>

<div class="notice <?= $sending ? 'warn' : 'okay' ?>">
  <strong>SMS sending is <?= $sending ? 'OPEN' : 'CLOSED' ?>.</strong>
  <?php if ($sending): ?>
    Texts can leave the phone gateway. Who they can reach: <?= T::e($recipientScope) ?>
  <?php else: ?>
    Texts are saved in the outbox and not sent.
  <?php endif; ?>
  <span class="muted small">Transport: <?= T::e($transport) ?></span>
</div>

<div class="tiles">
  <a class="tile <?= $atRiskTotal > 0 ? 'alert' : '' ?>" href="/orders?attention=1&amp;sort=risk">
    <div class="n"><?= (int) $atRiskTotal ?></div><div class="k">Orders needing attention</div></a>
  <a class="tile" href="/orders?risk%5B0%5D=CRITICAL&amp;risk%5B1%5D=HIGH&amp;sort=risk">
    <div class="n"><?= (int) (($riskCounts['CRITICAL'] ?? 0) + ($riskCounts['HIGH'] ?? 0)) ?></div><div class="k">High or critical risk</div></a>
  <a class="tile" href="/conversations">
    <div class="n"><?= (int) ($navCounts['conversations'] ?? 0) ?></div><div class="k">Chats waiting for a reply</div></a>
  <a class="tile" href="/orders">
    <div class="n"><?= (int) $recentTotal ?></div><div class="k">Orders since yesterday</div></a>
</div>

<div class="grid2">
  <div class="card flush">
    <h2>Needs attention <span class="muted small">risk Medium or above, still open</span></h2>
    <?php if ($atRisk === []): ?>
      <div class="empty">Nothing at Medium risk or above. 🎉</div>
    <?php else: ?>
      <table class="rtable">
        <tr class="head"><th>Order</th><th>Risk</th><th>Status</th><th>COD</th></tr>
        <?php foreach ($atRisk as $o): ?>
          <tr>
            <td class="lead"><a class="row" href="/orders/<?= T::e($o->orderId) ?>"><?= T::e($o->pancakeOrderId ?? $o->orderId) ?></a>
              <div class="muted tiny"><?= T::e($customers[$o->customerId] ?? '') ?> · <span class="mono"><?= T::e($o->orderId) ?></span></div></td>
            <td data-label="Risk"><?= T::risk($o->riskLevel) ?> <span class="muted tiny"><?= T::e(number_format($o->riskScore, 0)) ?></span></td>
            <td data-label="Status"><span class="chip <?= T::statusTone($o->lifecycleState) ?>"><?= T::e(T::status($o->lifecycleState)) ?></span></td>
            <td data-label="COD"><?= T::e($o->totalPayable()) ?></td>
          </tr>
        <?php endforeach; ?>
      </table>
      <?php if ($atRiskTotal > count($atRisk)): ?>
        <div class="pager"><span class="muted small">Showing <?= count($atRisk) ?> of <?= (int) $atRiskTotal ?></span>
          <a class="btn small" href="/orders?attention=1&amp;sort=risk">See all</a></div>
      <?php endif; ?>
    <?php endif; ?>
  </div>

  <div>
    <div class="card flush">
      <h2>Chats waiting for you</h2>
      <?php if ($conversations === []): ?>
        <div class="empty">No customer is waiting for a reply.</div>
      <?php else: ?>
        <table class="rtable">
          <?php foreach ($conversations as $c): ?>
            <tr><td class="lead"><a class="row" href="/conversations/<?= T::e($c->conversationId) ?>"><?= T::e($customers[$c->customerId] ?? 'Customer') ?></a>
              <div class="muted tiny">last message <?= T::e(T::ago($c->lastInboundAtMillis ?? $c->updatedAtMillis, $now)) ?></div></td></tr>
          <?php endforeach; ?>
        </table>
      <?php endif; ?>
    </div>

    <div class="card">
      <h2>Orders by risk</h2>
      <div class="row-gap">
        <?php foreach (['CRITICAL', 'HIGH', 'MEDIUM', 'LOW', 'NONE'] as $level): ?>
          <a href="/orders?risk%5B0%5D=<?= T::e($level) ?>"><span class="risk r-<?= T::e($level) ?>"><?= T::e(ucfirst(strtolower($level))) ?> · <?= (int) ($riskCounts[$level] ?? 0) ?></span></a>
        <?php endforeach; ?>
      </div>
      <hr>
      <h2>Outbox</h2>
      <?php if ($messageCounts === []): ?>
        <p class="muted small">Nothing queued.</p>
      <?php else: ?>
        <div class="row-gap">
          <?php foreach ($messageCounts as $status => $n): ?>
            <span class="chip"><?= T::e(ucfirst(strtolower(str_replace('_', ' ', $status)))) ?> · <?= (int) $n ?></span>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>
