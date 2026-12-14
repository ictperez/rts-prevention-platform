<?php use Rts\Infrastructure\Http\Template as T; use Rts\Domain\Order\AddressCheck;
$canAct = isset($staffRole) && $staffRole->canAct();
$open = !$order->lifecycleState->isTerminal();
$elevated = in_array($order->riskLevel->value, ['MEDIUM', 'HIGH', 'CRITICAL'], true);
$sending = !empty($gates['SMS_ALLOW_SEND']);
$lastConfirmRequest = null;
foreach ($outbox as $m) {
    if (str_starts_with((string) $m['message_id'], 'msg_CONFIRM_')) { $lastConfirmRequest = $m; break; }
}
$openCases = array_values(array_filter($interventions, static fn ($i): bool => $i->isOpen()));
$back = '/orders/' . $order->orderId; ?>
<div class="page-head">
  <div>
    <div class="muted small"><a href="/orders">← Orders</a></div>
    <h1>Order <?= T::e($order->pancakeOrderId ?? $order->orderId) ?></h1>
  </div>
  <p class="sub row-gap">
    <span class="chip <?= T::statusTone($order->lifecycleState) ?>"><?= T::e(T::status($order->lifecycleState)) ?></span>
    <?= T::risk($order->riskLevel) ?> <span class="muted small">score <?= T::e(number_format($order->riskScore, 1)) ?></span>
    <?php if ($storeName !== null): ?><span class="chip info"><?= T::e($storeName) ?></span><?php endif; ?>
    <span class="state"><?= T::e($order->lifecycleState->value) ?></span>
  </p>
</div>

<?php if ($canAct && $open): ?>
<div class="card">
  <h2>Actions</h2>
  <?php if ($elevated): ?>
    <p class="small">This order is flagged <strong><?= T::e(strtolower($order->riskLevel->value)) ?></strong>. Ask the customer to confirm.
       A reply of <strong>OO</strong> or <strong>YES</strong> marks it confirmed and brings the risk back to None.</p>
  <?php else: ?>
    <p class="small muted">Not flagged. You can still ask the customer to confirm if something looks off.</p>
  <?php endif; ?>
  <div class="row-gap">
    <form class="inline" method="post" action="/orders/<?= T::e($order->orderId) ?>/request-confirmation">
      <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>">
      <button class="btn <?= $elevated ? 'primary' : '' ?>" type="submit">📩 Ask customer to confirm (SMS)</button>
    </form>
    <?php if ($conversation !== null): ?>
      <a class="btn" href="/conversations/<?= T::e($conversation->conversationId) ?>">💬 Open conversation</a>
    <?php endif; ?>
  </div>
  <?php if ($lastConfirmRequest !== null): ?>
    <p class="muted small" style="margin-top:8px">Last confirmation request: <?= T::e(T::time((int) $lastConfirmRequest['created_at'])) ?>
      · <?= T::e(strtolower((string) $lastConfirmRequest['status'])) ?></p>
  <?php endif; ?>
  <?php if (!$sending): ?>
    <p class="muted small" style="margin-top:8px">Sending is closed on the server, so a text you send now waits in the outbox.</p>
  <?php endif; ?>
  <details class="more">
    <summary>The customer confirmed by call or another way</summary>
    <div>
      <form method="post" action="/orders/<?= T::e($order->orderId) ?>/record-confirmation" class="row-gap">
        <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>">
        <select name="how" style="max-width:220px">
          <option value="call">On a phone call</option>
          <option value="sms">By text (to a staff phone)</option>
          <option value="chat">By chat (Messenger etc.)</option>
          <option value="other">Other</option>
        </select>
        <button class="btn good" type="submit">✓ Record confirmation</button>
      </form>
      <p class="muted tiny" style="margin:8px 0 0">Recorded with your name. Brings the risk back to None, except when the customer said
        they did not order, asked to cancel, a correction is waiting, or the address is missing a part.</p>
    </div>
  </details>
</div>
<?php endif; ?>

<div class="grid2">
  <div>
    <div class="card">
      <h2>Why this order is scored as it is</h2>
      <p class="muted small">Derived from this order's own data: address, contact number, delivery receipts, customer replies and its timeline.</p>
      <?php if ($assessment === null || $assessment->reasons === []): ?>
        <p class="muted">No active risk signals.</p>
      <?php else: ?>
        <ul class="reasons">
          <?php foreach ($assessment->reasons as $r): ?>
            <li><strong><?= T::e($r['explain']) ?></strong>
              <?php if (($r['detail'] ?? '') !== ''): ?><div class="muted small"><?= T::e($r['detail']) ?></div><?php endif; ?>
              <span class="muted tiny mono"><?= T::e($r['code']) ?> · +<?= T::e($r['points']) ?></span></li>
          <?php endforeach; ?>
        </ul>
        <p class="muted tiny" style="margin-top:10px">Model <code><?= T::e($assessment->modelVersion) ?></code> · placeholder weights, not yet calibrated.</p>
      <?php endif; ?>
    </div>

    <div class="card">
      <h2>Address check</h2>
      <?php if ($addressFindings === []): ?>
        <p class="small"><span class="chip ok">✓ Looks findable</span> Street line, barangay, city and province are all there.</p>
      <?php else: ?>
        <ul class="reasons">
          <?php foreach ($addressFindings as $f): ?>
            <li><span class="chip <?= $f['kind'] === 'missing' ? 'bad' : 'warm' ?>"><?= $f['kind'] === 'missing' ? 'Missing' : 'Unclear' ?></span> <?= T::e($f['message']) ?></li>
          <?php endforeach; ?>
        </ul>
        <p class="muted tiny" style="margin-top:8px">Checks only what the customer typed, never which area it is in.</p>
      <?php endif; ?>
    </div>
  </div>

  <div class="card">
    <h2>Order details</h2>
    <dl class="kv">
      <dt>Customer</dt><dd><?= T::e($customer?->name ?? $order->customerId) ?>
        <?php if ($customer !== null): ?><span class="muted"><?= T::e($customer->maskedPhone()) ?></span>
          <?php if ($customer->suppressed): ?><span class="chip bad">opted out</span><?php endif; ?><?php endif; ?></dd>
      <dt>Pay on delivery</dt><dd><strong><?= T::e($order->totalPayable()) ?></strong></dd>
      <dt>Items</dt><dd><?php foreach ($order->items as $item): ?><div><?= (int) $item['qty'] ?> × <?= T::e($item['name']) ?></div><?php endforeach; ?>
        <?php if ($order->items === []): ?><span class="muted">none recorded</span><?php endif; ?></dd>
      <dt>Street line</dt><dd><?= T::e($order->addressLine !== '' ? $order->addressLine : '—') ?></dd>
      <dt>Barangay</dt><dd><?= T::e($order->barangay !== '' ? $order->barangay : '—') ?></dd>
      <dt>City</dt><dd><?= T::e($order->cityMunicipality !== '' ? $order->cityMunicipality : '—') ?></dd>
      <dt>Province</dt><dd><?= T::e($order->province !== '' ? $order->province : '—') ?></dd>
      <dt>J&amp;T waybill</dt><dd><?= T::e($order->waybillNo ?? 'not shipped yet') ?></dd>
      <dt>Placed</dt><dd><?= T::e(T::time($order->createdAtMillis, true)) ?></dd>
      <dt>Store</dt><dd><?= $storeName !== null ? T::e($storeName) : '<span class="muted">not linked</span>' ?>
        <?php if ($sourceKeys !== []): ?><div class="muted tiny mono"><?= T::e(implode(' · ', $sourceKeys)) ?></div><?php endif; ?></dd>
      <dt>Platform id</dt><dd class="mono"><?= T::e($order->orderId) ?></dd>
    </dl>
  </div>
</div>

<?php if ($openCases !== [] || $interventions !== []): ?>
<div class="card">
  <h2>Cases</h2>
  <?php foreach ($interventions as $i): ?>
    <div style="border-top:1px solid var(--line); padding:10px 0">
      <div class="row-gap"><strong class="state"><?= T::e($i->type->value) ?></strong>
        <span class="pill o-<?= $i->isOpen() ? 'FAILED' : 'SUCCESS' ?>"><?= T::e($i->status->value) ?></span>
        <span class="muted small">opened <?= T::e(T::time($i->createdAtMillis)) ?> at <?= T::e($i->riskLevelAtCreation->value) ?></span></div>
      <div class="muted small"><?= T::e($i->classificationIntent ?? implode(', ', array_map('strval', $i->triggerReasons))) ?>
        <?php if ($i->outcome !== ''): ?> · outcome: <?= T::e($i->outcome) ?><?php endif; ?></div>
      <?php if ($canAct && $i->isOpen()): ?>
        <form method="post" action="/interventions/<?= T::e($i->interventionId) ?>/close" class="row-gap" style="margin-top:8px">
          <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>">
          <input type="text" name="note" placeholder="What happened (optional)" style="max-width:320px">
          <button class="btn small good" name="outcome" value="resolved">Resolved</button>
          <button class="btn small danger" name="outcome" value="failed">Not resolved</button>
        </form>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="card">
  <details class="section" open>
    <summary>Texts to the customer (<?= count($outbox) ?>)</summary>
    <?php if ($outbox === []): ?>
      <p class="muted">No texts for this order.</p>
    <?php else: ?>
      <div class="thread">
        <?php foreach (array_reverse($outbox) as $m): $held = in_array($m['status'], ['QUEUED', 'CANCELLED', 'EXPIRED', 'SEND_FAILED'], true); ?>
          <div class="bubble out <?= $held ? 'held' : '' ?>">
            <?= T::e($m['body']) ?>
            <div class="meta"><?= T::e(T::time((int) $m['created_at'])) ?> · <?= T::e(strtolower((string) $m['status'])) ?>
              <?php if (($m['template_id'] ?? null) !== null): ?> · <?= T::e($m['template_id']) ?> v<?= T::e($m['template_version']) ?><?php endif; ?>
              · <?= (int) $m['segments'] ?> part(s)</div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </details>
</div>

<div class="card">
  <details class="section">
    <summary>Timeline (<?= count($events) ?>)</summary>
    <?php if ($events === []): ?>
      <p class="muted">No events recorded.</p>
    <?php else: ?>
      <table class="rtable">
        <tr class="head"><th>When</th><th>What</th><th>Detail</th><th>By</th></tr>
        <?php foreach ($events as $e): ?>
          <tr><td class="muted small"><?= T::e(T::time($e->occurredAtMillis)) ?></td>
            <td class="state"><?= T::e($e->type) ?></td><td class="small"><?= T::e($e->detail) ?></td>
            <td class="muted small"><?= T::e($e->source === 'STAFF' ? $e->actor : $e->source) ?></td></tr>
        <?php endforeach; ?>
      </table>
    <?php endif; ?>
  </details>
</div>

<div class="card">
  <details class="section">
    <summary>Automation runs (<?= count($runs) ?>)</summary>
    <p class="muted small">Why this order was, or was not, texted.</p>
    <?php if ($runs === []): ?>
      <p class="muted">No automation has run against this order.</p>
    <?php else: ?>
      <table class="rtable">
        <tr class="head"><th>When</th><th>Outcome</th><th>Automation</th><th>Detail</th></tr>
        <?php foreach ($runs as $run): ?>
          <tr>
            <td class="muted small"><?= T::e(T::time($run->startedAtMillis)) ?></td>
            <td><span class="pill o-<?= T::e($run->outcome->value) ?>"><?= T::e($run->outcome->value) ?></span></td>
            <td class="state"><?= T::e($run->automationId) ?> v<?= (int) $run->automationVersion ?> · <?= T::e($run->trigger->value) ?></td>
            <td>
              <?php foreach ($run->conditionResults as $c): ?><div class="state"><?= T::e($c->describe()) ?></div><?php endforeach; ?>
              <?php foreach ($run->actionResults as $r): ?><div class="state"><?= T::e($r->type) ?>: <?= T::e($r->detail) ?></div><?php endforeach; ?>
              <?php if ($run->error !== ''): ?><div class="muted"><?= T::e($run->error) ?></div><?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </table>
    <?php endif; ?>
  </details>
</div>
