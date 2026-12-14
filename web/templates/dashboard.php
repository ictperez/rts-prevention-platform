<?php use Rts\Infrastructure\Http\Template as T;
$sending = !empty($gates['SMS_ALLOW_SEND']);
$chats = (int) ($navCounts['conversations'] ?? 0);
$highCritical = (int) (($riskCounts['CRITICAL'] ?? 0) + ($riskCounts['HIGH'] ?? 0));
$urgentN = count(array_filter($todo, static fn (array $t): bool => $t['urgency'] === 'urgent'));
$labels = ['urgent' => 'Urgent', 'today' => 'Today', 'later' => 'When you can']; ?>
<div class="page-head">
  <div>
    <h1>Today's work</h1>
  </div>
  <p class="sub">Orders likely to come back to us (RTS), and what to do about each one. The risk of every order is worked out again whenever something changes.</p>
</div>

<div class="notice <?= $sending ? 'warn' : 'okay' ?>">
  <?= T::icon($sending ? 'alert' : 'shield') ?>
  <strong>Texts are <?= $sending ? 'being sent' : 'not being sent' ?>.</strong>
  <?php if ($sending): ?>
    The phone gateway sends them. Who they can reach: <?= T::e($recipientScope) ?>
  <?php else: ?>
    Every text waits in the outbox until the owner switches sending on.
  <?php endif; ?>
  <a class="small" href="/safety">Safety switches</a>
</div>

<div class="card <?= $todo === [] ? 'accent' : ($urgentN > 0 ? 'badline' : 'warnline') ?>">
  <h2>Your to-do
    <?php if ($todo !== []): ?><span class="muted small"><?= count($todo) ?> item<?= count($todo) === 1 ? '' : 's' ?><?= $urgentN > 0 ? ', ' . $urgentN . ' urgent' : '' ?>, most urgent first</span><?php endif; ?>
  </h2>
  <?php if ($todo === []): ?>
    <p class="muted" style="margin:0"><?= T::icon('check') ?> All clear. No customer is waiting and no open order is flagged.</p>
  <?php else: ?>
    <ol class="todo">
      <?php foreach ($todo as $t): ?>
        <li class="todo-item u-<?= T::e($t['urgency']) ?>">
          <div class="todo-head">
            <span class="badge u-<?= T::e($t['urgency']) ?>"><?= T::e($labels[$t['urgency']] ?? '') ?></span>
            <a class="todo-title" href="<?= T::e($t['href']) ?>"><?= T::icon($t['icon']) ?> <?= T::e($t['title']) ?></a>
            <a class="btn small todo-cta top" href="<?= T::e($t['href']) ?>"><?= T::e($t['cta']) ?> <?= T::icon('arrow') ?></a>
          </div>
          <p class="todo-why"><?= T::e($t['why']) ?></p>
          <?php if ($t['items'] !== []): ?>
            <ul class="todo-list">
              <?php foreach ($t['items'] as $i): ?>
                <li><a href="<?= T::e($i['href']) ?>"><?= T::e($i['label']) ?></a> <span class="muted"><?= T::e($i['meta']) ?></span></li>
              <?php endforeach; ?>
              <?php if ($t['more'] > 0): ?><li class="muted"><a href="<?= T::e($t['href']) ?>">and <?= (int) $t['more'] ?> more</a></li><?php endif; ?>
            </ul>
          <?php endif; ?>
          <a class="btn small todo-cta bottom" href="<?= T::e($t['href']) ?>"><?= T::e($t['cta']) ?> <?= T::icon('arrow') ?></a>
        </li>
      <?php endforeach; ?>
    </ol>
  <?php endif; ?>
</div>

<div class="tiles">
  <a class="tile <?= $atRiskTotal > 0 ? 'alert' : '' ?>" href="/orders?attention=1&amp;sort=risk">
    <div class="n"><?= (int) $atRiskTotal ?></div><div class="k">Orders needing attention</div><span class="go">See them →</span></a>
  <a class="tile" href="/orders?risk%5B0%5D=CRITICAL&amp;risk%5B1%5D=HIGH&amp;sort=risk">
    <div class="n"><?= $highCritical ?></div><div class="k">High or critical risk</div><span class="go">See them →</span></a>
  <a class="tile" href="/conversations">
    <div class="n"><?= $chats ?></div><div class="k">Chats waiting for a reply</div><span class="go">Open chats →</span></a>
  <a class="tile" href="/orders">
    <div class="n"><?= (int) $recentTotal ?></div><div class="k">Orders since yesterday</div><span class="go">All orders →</span></a>
</div>

<div class="grid2">
  <div class="card flush">
    <h2>Needs attention <span class="muted small">open orders at Medium risk or above, worst first</span></h2>
    <?php if ($atRisk === []): ?>
      <div class="empty"><strong>Nothing flagged</strong>No open order is at Medium risk or above.</div>
    <?php else: ?>
      <div class="table-wrap"><table class="rtable click">
        <tr class="head"><th>Order</th><th>Risk</th><th>Status</th><th>To collect</th></tr>
        <?php foreach ($atRisk as $o): ?>
          <tr>
            <td class="lead"><a class="row" href="/orders/<?= T::e($o->orderId) ?>"><?= T::e($o->pancakeOrderId ?? $o->orderId) ?></a>
              <div class="muted tiny"><?= T::e($customers[$o->customerId] ?? '') ?></div></td>
            <td data-label="Risk"><?= T::risk($o->riskLevel) ?></td>
            <td data-label="Status"><span class="chip <?= T::statusTone($o->lifecycleState) ?>"><?= T::e(T::status($o->lifecycleState)) ?></span></td>
            <td data-label="To collect"><?= T::e($o->totalPayable()) ?></td>
          </tr>
        <?php endforeach; ?>
      </table></div>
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
        <div class="empty"><strong>No one waiting</strong>Customer replies that need a person show up here.</div>
      <?php else: ?>
        <table class="rtable click">
          <?php foreach ($conversations as $c): ?>
            <tr><td class="lead"><a class="row" href="/conversations/<?= T::e($c->conversationId) ?>"><?= T::e($customers[$c->customerId] ?? 'Customer') ?></a>
              <div class="muted tiny">last message <?= T::e(T::ago($c->lastInboundAtMillis ?? $c->updatedAtMillis, $now)) ?></div></td></tr>
          <?php endforeach; ?>
        </table>
      <?php endif; ?>
    </div>

    <div class="card">
      <h2>All orders by risk</h2>
      <div class="row-gap">
        <?php foreach (['CRITICAL', 'HIGH', 'MEDIUM', 'LOW', 'NONE'] as $level): ?>
          <a href="/orders?risk%5B0%5D=<?= T::e($level) ?>" title="Show these orders"><span class="risk r-<?= T::e($level) ?>"><?= T::e(T::words($level)) ?> · <?= (int) ($riskCounts[$level] ?? 0) ?></span></a>
        <?php endforeach; ?>
      </div>
      <hr>
      <h2>Texts by status</h2>
      <?php if ($messageCounts === []): ?>
        <p class="muted small">No texts yet.</p>
      <?php else: ?>
        <div class="row-gap">
          <?php foreach ($messageCounts as $status => $n): ?>
            <a href="/messages" class="chip"><?= T::e(T::words((string) $status)) ?> · <?= (int) $n ?></a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
      <p class="muted tiny" style="margin:10px 0 0">Sent through: <?= T::e($transport) ?></p>
    </div>
  </div>
</div>
