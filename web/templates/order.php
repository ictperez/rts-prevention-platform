<?php use Rts\Infrastructure\Http\Template as T; use Rts\Domain\Risk\ReasonCode;
$canAct = isset($staffRole) && $staffRole->canAct();
$open = !$order->lifecycleState->isTerminal();
$elevated = in_array($order->riskLevel->value, ['MEDIUM', 'HIGH', 'CRITICAL'], true);
$sending = !empty($gates['SMS_ALLOW_SEND']);
$lastConfirmRequest = null;
foreach ($outbox as $m) {
    if (str_starts_with((string) $m['message_id'], 'msg_CONFIRM_')) { $lastConfirmRequest = $m; break; }
}
$addressIssue = $addressFindings !== [];
$lastAddressCheck = $addressChecks[0] ?? null;
$openCases = array_values(array_filter($interventions, static fn ($i): bool => $i->isOpen()));
$back = '/orders/' . $order->orderId;
$reasons = $assessment?->reasons ?? [];
// One plain step per reason, most serious first (reasons arrive sorted by points).
$steps = [];
foreach ($reasons as $r) {
    $step = ReasonCode::tryFrom((string) $r['code'])?->nextStep() ?? '';
    if ($step !== '' && !in_array($step, $steps, true)) {
        $steps[] = $step;
    }
}
?>
<div class="crumb"><a href="/orders"><?= T::icon('back') ?>All orders</a></div>
<div class="page-head">
  <div>
    <h1>Order <?= T::e($order->pancakeOrderId ?? $order->orderId) ?></h1>
  </div>
  <p class="sub row-gap">
    <span class="chip <?= T::statusTone($order->lifecycleState) ?>" title="Status in Pancake"><?= T::e(T::status($order->lifecycleState)) ?></span>
    <span title="Risk that this order comes back (score <?= T::e(number_format($order->riskScore, 1)) ?>)"><?= T::risk($order->riskLevel) ?> risk</span>
    <?php if ($storeName !== null): ?><span class="chip" title="Store"><?= T::e($storeName) ?></span><?php endif; ?>
    <?php if (($customer?->name ?? '') !== ''): ?><span><?= T::icon('users') ?> <?= T::e($customer->name) ?></span><?php endif; ?>
    <span><strong><?= T::e($order->totalPayable()) ?></strong> <span class="muted">to collect</span></span>
  </p>
</div>

<div class="card">
  <h2>What to do next</h2>
  <?php if (!$open): ?>
    <p class="muted">Nothing. This order is finished (<?= T::e(strtolower(T::status($order->lifecycleState))) ?>).</p>
  <?php elseif ($steps === []): ?>
    <p class="muted">Nothing right now. The order is not flagged. If something looks off, you can still ask the customer to confirm.</p>
  <?php else: ?>
    <ol class="steps">
      <?php foreach ($steps as $step): ?><li><?= T::e($step) ?></li><?php endforeach; ?>
    </ol>
  <?php endif; ?>

  <?php if ($canAct && $open): ?>
    <div class="row-gap" style="margin-top:6px">
      <?php if ($addressIssue && !empty($addressTextOn)): ?>
      <form class="inline" method="post" action="/orders/<?= T::e($order->orderId) ?>/address-check">
        <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>">
        <button class="btn primary" type="submit"><?= T::icon('send') ?>Ask customer to confirm the address</button>
      </form>
      <?php endif; ?>
      <?php if (!empty($confirmTextOn)): ?>
      <form class="inline" method="post" action="/orders/<?= T::e($order->orderId) ?>/request-confirmation">
        <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>">
        <button class="btn <?= $elevated && !$addressIssue ? 'primary' : '' ?>" type="submit"><?= T::icon('send') ?>Ask customer to confirm by text</button>
      </form>
      <?php endif; ?>
      <?php if ($conversation !== null): ?>
        <a class="btn" href="<?= T::e(\Rts\Application\Controllers::threadLink($conversation->customerId, $conversation->conversationId)) ?>"><?= T::icon('chat') ?>Open messages</a>
      <?php endif; ?>
      <?php foreach ($reasons as $r): if (str_ends_with((string) $r['code'], '_CORRECTION_PENDING')): ?>
        <a class="btn" href="/changes"><?= T::icon('edit') ?>Open corrections</a>
      <?php break; endif; endforeach; ?>
    </div>
    <?php if (empty($confirmTextOn)): ?>
    <p class="help" style="margin:10px 0 0"><strong>The confirmation text is switched off,</strong> so it cannot be sent from here.
      <?php if (!empty($canConfigure)): ?><a href="/templates">Switch on “Confirmation request (sent by staff)” in SMS templates</a>.<?php else: ?>A supervisor can switch it on in SMS templates.<?php endif; ?></p>
    <?php else: ?>
    <p class="help" style="margin:10px 0 0">The text asks the customer to reply <strong>OO</strong> or <strong>YES</strong>; that reply brings the risk back to None.
      At most 3 per order, 12 hours apart.
      <?php if ($lastConfirmRequest !== null): ?>Last asked <?= T::e(T::time((int) $lastConfirmRequest['created_at'])) ?> (<?= T::e(strtolower((string) $lastConfirmRequest['status'])) ?>).<?php endif; ?>
      <?php if (!$sending): ?><br><strong>Sending is switched off on the server,</strong> so a text you send now waits in the outbox.<?php endif; ?></p>
    <?php endif; ?>
    <details class="more">
      <summary>The customer already confirmed by phone or chat</summary>
      <div>
        <form method="post" action="/orders/<?= T::e($order->orderId) ?>/record-confirmation" class="row-gap">
          <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>">
          <label for="how" style="font-weight:600">How?</label>
          <select id="how" name="how" style="max-width:240px">
            <option value="call">On a phone call</option>
            <option value="sms">By text (to a staff phone)</option>
            <option value="chat">By chat (Messenger etc.)</option>
            <option value="other">Other</option>
          </select>
          <button class="btn good" type="submit"><?= T::icon('check') ?>Record confirmation</button>
        </form>
        <p class="muted tiny" style="margin:8px 0 0">Saved with your name. Brings the risk back to None, except when the customer said
          they did not order, asked to cancel, a correction is waiting, or the address is missing a part.</p>
      </div>
    </details>
  <?php elseif ($open): ?>
    <p class="muted small" style="margin-top:8px">Your account can look but not act. An admin can change your role on Staff accounts.</p>
  <?php endif; ?>
</div>

<div class="grid2">
  <div>
    <div class="card">
      <h2>Why it is flagged</h2>
      <?php if ($reasons === []): ?>
        <p class="muted">Nothing is raising the risk of this order.</p>
      <?php else: ?>
        <ul class="reasons">
          <?php foreach ($reasons as $r): ?>
            <li><strong><?= T::e($r['explain']) ?></strong>
              <?php if (($r['detail'] ?? '') !== ''): ?><div class="muted small"><?= T::e($r['detail']) ?></div><?php endif; ?>
              <span class="muted tiny" title="Reason code and how much it adds to the risk score"><span class="mono"><?= T::e($r['code']) ?></span> · +<?= T::e($r['points']) ?> points</span></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <p class="muted tiny" style="margin:10px 0 0">Based only on this order: its address, contact number, delivery reports, the customer's replies and its timeline.
        <?php if ($assessment !== null): ?>Score <?= T::e(number_format($order->riskScore, 1)) ?>, model <code><?= T::e($assessment->modelVersion) ?></code> (weights not yet calibrated).<?php endif; ?></p>
    </div>

    <div class="card" id="address-check">
      <h2>Address check</h2>
      <?php if ($addressFindings === []): ?>
        <p class="small"><span class="chip ok"><?= T::icon('check') ?>Looks findable</span> Street line, barangay, city and province are all there.</p>
      <?php else: ?>
        <ul class="reasons">
          <?php foreach ($addressFindings as $f): ?>
            <li><span class="chip <?= $f['kind'] === 'missing' ? 'bad' : 'warm' ?>"><?= $f['kind'] === 'missing' ? 'Missing' : 'Unclear' ?></span> <?= T::e($f['message']) ?></li>
          <?php endforeach; ?>
        </ul>
        <p class="muted tiny" style="margin-top:8px">Checks only what the customer typed, never which area it is in.</p>
      <?php endif; ?>
      <?php if ($open && ($addressIssue || $addressChecks !== [])): ?>
        <h3 class="small" style="margin:14px 0 6px">Text asking the customer to confirm the address</h3>
        <?php if (empty($addressTextOn)): ?>
          <p class="help" style="margin:0"><strong>The address check text is switched off.</strong>
            <?php if (!empty($canConfigure)): ?><a href="/templates">Switch on “Address check (sent by staff)” in SMS templates</a>.<?php else: ?>A supervisor can switch it on in SMS templates.<?php endif; ?></p>
        <?php else: ?>
          <?php if ($addressPreview !== null && $addressPreview->ok): ?>
            <div class="bubble out" style="max-width:100%"><?= T::e($addressPreview->body) ?><div class="meta">What the customer gets · <?= (int) ($addressPreview->segments?->segments ?? 0) ?> SMS part(s)</div></div>
          <?php elseif ($addressPreview !== null): ?>
            <p class="flash err small"><?= T::e(\Rts\Application\FirstTexts::plain($addressPreview->failureReason)) ?></p>
          <?php endif; ?>
          <?php if ($canAct): ?>
          <form method="post" action="/orders/<?= T::e($order->orderId) ?>/address-check" style="margin-top:8px">
            <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>">
            <button class="btn <?= $addressIssue ? 'primary' : '' ?>" type="submit"><?= T::icon('send') ?>Ask customer to confirm the address</button>
          </form>
          <?php endif; ?>
          <p class="help" style="margin:8px 0 0">A reply of <strong>OO</strong> or <strong>YES</strong> clears an unclear address. If they reply with a new address, fix it in Pancake POS; the next sync reads it.
            At most 3 per order, 12 hours apart.
            <?php if ($lastAddressCheck !== null): ?>Last sent <?= T::e(T::time((int) $lastAddressCheck['created_at'])) ?> (<?= T::e(strtolower((string) $lastAddressCheck['status'])) ?>), <?= count($addressChecks) ?> of 3.<?php endif; ?></p>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>

  <div class="card">
    <h2>Order details</h2>
    <dl class="kv">
      <dt>Customer</dt><dd><?= T::e($customer?->name ?? $order->customerId) ?>
        <?php if ($customer !== null): ?><div class="muted"><?= T::e($customer->maskedPhone()) ?></div>
          <?php if ($customer->suppressed): ?><span class="chip bad" title="The customer asked not to be texted">opted out of texts</span><?php endif; ?><?php endif; ?></dd>
      <dt>To collect (COD)</dt><dd><strong><?= T::e($order->totalPayable()) ?></strong></dd>
      <dt>Items</dt><dd><?php foreach ($order->items as $item): ?><div><?= (int) $item['qty'] ?> × <?= T::e($item['name']) ?></div><?php endforeach; ?>
        <?php if ($order->items === []): ?><span class="muted">none recorded</span><?php endif; ?></dd>
      <dt>Street line</dt><dd><?= T::e($order->addressLine !== '' ? $order->addressLine : '—') ?></dd>
      <dt>Barangay</dt><dd><?= T::e($order->barangay !== '' ? $order->barangay : '—') ?></dd>
      <dt>City</dt><dd><?= T::e($order->cityMunicipality !== '' ? $order->cityMunicipality : '—') ?></dd>
      <dt>Province</dt><dd><?= T::e($order->province !== '' ? $order->province : '—') ?></dd>
      <dt>Texts in</dt><dd><?= T::e(\Rts\Domain\Template\TextLanguage::label($textLanguage['language'])) ?> <span class="muted tiny">· <?= T::e($textLanguage['reason']) ?><?php if ($customer !== null): ?> · <a href="/customers/<?= T::e(rawurlencode($customer->customerId)) ?>">change for this customer</a><?php endif; ?></span></dd>
      <dt>J&amp;T waybill</dt><dd><?= T::e($order->waybillNo ?? 'not shipped yet') ?></dd>
      <dt>Placed</dt><dd><?= T::e(T::time($order->createdAtMillis, true)) ?></dd>
      <dt>Store</dt><dd><?= $storeName !== null ? T::e($storeName) : '<span class="muted">not linked yet</span>' ?>
        <?php if ($sourceKeys !== []): ?><div class="muted tiny">Page: <?= T::e(implode(', ', array_map(T::source(...), $sourceKeys))) ?></div><?php endif; ?>
        <?php if ($storeName === null && $sourceKeys !== []): ?><div class="tiny"><a href="/stores">Link this page to a store</a></div><?php endif; ?></dd>
      <dt>Status code</dt><dd class="state"><?= T::e($order->lifecycleState->value) ?></dd>
      <dt>Platform id</dt><dd class="mono"><?= T::e($order->orderId) ?></dd>
    </dl>
  </div>
</div>

<?php if ($interventions !== []): ?>
<div class="card">
  <h2>Cases <span class="muted small"><?= count($openCases) ?> open</span></h2>
  <?php foreach ($interventions as $i): ?>
    <div style="border-top:1px solid var(--line); padding:12px 0">
      <div class="row-gap"><strong><?= T::e($i->type->describe()) ?></strong>
        <span class="pill o-<?= $i->isOpen() ? 'FAILED' : 'SUCCESS' ?>"><?= T::e(T::words($i->status->value)) ?></span></div>
      <div class="muted small">Opened <?= T::e(T::time($i->createdAtMillis)) ?> at <?= T::e(strtolower($i->riskLevelAtCreation->value)) ?> risk ·
        <?= T::e($i->classificationIntent !== null ? T::words($i->classificationIntent) : implode(', ', array_map(static fn ($r): string => T::words((string) $r), $i->triggerReasons))) ?>
        <?php if ($i->outcome !== ''): ?> · outcome: <?= T::e($i->outcome) ?><?php endif; ?></div>
      <?php $cancelJob = $i->isOpen() && in_array($i->classificationIntent, ['CANCELLATION_REQUEST', 'DID_NOT_ORDER'], true) && $i->type->mutatesOrderBook(); ?>
      <?php if ($cancelJob): ?>
        <p class="small" style="margin:8px 0 0"><span class="chip bad"><?= T::icon('alert') ?>Cancel in Pancake POS</span>
          The customer <?= $i->classificationIntent === 'DID_NOT_ORDER' ? 'says they did not order this' : 'asked to cancel' ?>. Cancel the order in Pancake POS before it ships; the platform does not change Pancake.
          This closes by itself once the sync reads the order as cancelled, or press Done.</p>
      <?php endif; ?>
      <?php if ($canAct && $i->isOpen()): ?>
        <form method="post" action="/interventions/<?= T::e($i->interventionId) ?>/close" class="row-gap" style="margin-top:8px">
          <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>">
          <input type="text" name="note" placeholder="What happened (optional)" aria-label="What happened" style="max-width:340px">
          <button class="btn small good" name="outcome" value="resolved"><?= T::icon('check') ?><?= $cancelJob ? 'Done: cancelled in Pancake' : 'Done, sorted' ?></button>
          <button class="btn small danger" name="outcome" value="failed">Could not sort it</button>
        </form>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="card">
  <details class="section" open>
    <summary>Texts to the customer (<?= count($outbox) ?>)</summary>
    <?php if (isset($firstText)): ?>
      <p class="small" style="margin:4px 0 12px"><strong>First text:</strong>
        <span class="chip <?= $firstText['state'] === 'sent' ? 'ok' : ($firstText['state'] === 'waiting' ? 'warm' : 'bad') ?>"><?= T::e($firstText['label']) ?></span>
        <?php if ($firstText['detail'] !== ''): ?><span class="muted"><?= T::e($firstText['detail']) ?></span><?php endif; ?>
        <?php if ($firstText['state'] === 'none' && $canAct && $conversationLink !== null): ?> <a href="<?= T::e($conversationLink . '&' . http_build_query(['tpl' => \Rts\Domain\Template\OrderConfirmationTemplate::TEMPLATE_ID, 'ord' => $order->orderId])) ?>#send-text">Send it by hand</a><?php endif; ?></p>
    <?php endif; ?>
    <?php if ($outbox === []): ?>
      <p class="muted">No texts for this order yet.</p>
    <?php else: ?>
      <div class="thread">
        <?php foreach (array_reverse($outbox) as $m): $held = in_array($m['status'], ['QUEUED', 'CANCELLED', 'EXPIRED', 'SEND_FAILED'], true); ?>
          <div class="bubble out <?= $held ? 'held' : '' ?>">
            <?= T::e($m['body']) ?>
            <div class="meta"><?= T::e(T::time((int) $m['created_at'])) ?> · <?= T::e(T::words((string) $m['status'])) ?>
              · <?= (int) $m['segments'] ?> part(s)</div>
          </div>
        <?php endforeach; ?>
      </div>
      <p class="muted tiny" style="margin:10px 0 0">A dashed bubble is a text that has not left, or will not leave, the phone gateway.</p>
    <?php endif; ?>
  </details>
</div>

<div class="card">
  <details class="section">
    <summary>Timeline (<?= count($events) ?>)</summary>
    <?php if ($events === []): ?>
      <p class="muted">No events recorded.</p>
    <?php else: ?>
      <div class="table-wrap"><table class="rtable">
        <tr class="head"><th>When</th><th>What</th><th>Detail</th><th>By</th></tr>
        <?php foreach ($events as $e): ?>
          <tr><td class="muted small"><?= T::e(T::time($e->occurredAtMillis)) ?></td>
            <td class="state"><?= T::e($e->type) ?></td><td class="small"><?= T::e($e->detail) ?></td>
            <td class="muted small"><?= T::e($e->source === 'STAFF' ? $e->actor : $e->source) ?></td></tr>
        <?php endforeach; ?>
      </table></div>
    <?php endif; ?>
  </details>
</div>

<div class="card">
  <details class="section">
    <summary>Automation runs (<?= count($runs) ?>)</summary>
    <p class="muted small">Why this order was, or was not, texted automatically.</p>
    <?php if ($runs === []): ?>
      <p class="muted">No automation has run against this order.</p>
    <?php else: ?>
      <div class="table-wrap"><table class="rtable">
        <tr class="head"><th>When</th><th>Outcome</th><th>Automation</th><th>Detail</th></tr>
        <?php foreach ($runs as $run): ?>
          <tr>
            <td class="muted small"><?= T::e(T::time($run->startedAtMillis)) ?></td>
            <td><span class="pill o-<?= T::e($run->outcome->value) ?>"><?= T::e(T::words($run->outcome->value)) ?></span></td>
            <td class="state"><?= T::e($run->automationId) ?> v<?= (int) $run->automationVersion ?> · <?= T::e($run->trigger->value) ?></td>
            <td>
              <?php foreach ($run->conditionResults as $c): ?><div class="state"><?= T::e($c->describe()) ?></div><?php endforeach; ?>
              <?php foreach ($run->actionResults as $r): ?><div class="state"><?= T::e($r->type) ?>: <?= T::e($r->detail) ?></div><?php endforeach; ?>
              <?php if ($run->error !== ''): ?><div class="muted"><?= T::e($run->error) ?></div><?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </table></div>
    <?php endif; ?>
  </details>
</div>
