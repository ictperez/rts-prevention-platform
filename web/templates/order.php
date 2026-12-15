<?php use Rts\Infrastructure\Http\Template as T; use Rts\Domain\Risk\ReasonCode;
$canAct = isset($staffRole) && $staffRole->canAct();
$open = !$order->lifecycleState->isTerminal();
$elevated = in_array($order->riskLevel->value, ['MEDIUM', 'HIGH', 'CRITICAL'], true);
$sending = !empty($gates['SMS_ALLOW_SEND']);
$openCases = array_values(array_filter($interventions, static fn ($i): bool => $i->isOpen()));
$back = '/orders/' . $order->orderId;
$reasons = $assessment?->reasons ?? [];
// One short step per reason, most serious first, each with the action that does it.
$steps = [];
$seen = [];
foreach ($reasons as $r) {
    $code = ReasonCode::tryFrom((string) $r['code']);
    $step = $code?->nextStep() ?? '';
    if ($step === '' || isset($seen[$step])) {
        continue;
    }
    $seen[$step] = true;
    $do = match ($code->stepAction()) {
        'ask:order' => [$back . '?do=ask&ask=order#actions', 'Ask to confirm order'],
        'ask:address' => [$back . '?do=ask&ask=address#actions', 'Ask to confirm address'],
        'changes' => ['/changes', 'Open corrections'],
        'messages' => $conversationLink !== null ? [$conversationLink, 'Open messages'] : null,
        default => null,
    };
    $askKind = str_starts_with((string) $code->stepAction(), 'ask:') ? substr((string) $code->stepAction(), 4) : null;
    if ($askKind !== null && ($customer === null || $customer->suppressed || !$open || empty($actions['askOn'][$askKind]))) {
        $do = null; // no text to send: the step stands on its own
    }
    $steps[] = [$step, $do];
}
// Why it is flagged, as hover flags beside the details they are about.
$riskTip = array_map(static fn (array $r): string => (string) $r['explain'] . (($r['detail'] ?? '') !== '' ? ': ' . $r['detail'] : ''), $reasons);
$codes = array_map(static fn (array $r): string => (string) $r['code'], $reasons);
$rowTips = [];
if (array_intersect($codes, ['INCOMPLETE_ADDRESS', 'ADDRESS_UNCLEAR']) !== []) {
    foreach ($addressFindings as $f) {
        $row = match ($f['message']) {
            'No barangay' => 'barangay',
            'No city or municipality' => 'city',
            'No province' => 'province',
            default => 'street',
        };
        $rowTips[$row][] = $f['message'];
    }
}
if (in_array('ADDRESS_CORRECTION_PENDING', $codes, true)) {
    $rowTips['street'][] = 'The customer sent a new address: it is waiting in Corrections';
}
foreach ($reasons as $r) {
    if (in_array($r['code'], ['INVALID_PHONE', 'CONTACT_CORRECTION_PENDING', 'RECIPIENT_CORRECTION_PENDING', 'DID_NOT_ORDER', 'CANCELLATION_REQUESTED'], true)) {
        $rowTips['customer'][] = (string) $r['explain'];
    }
}
$flag = static function (array $tips, string $tone = ''): string {
    if ($tips === []) {
        return '';
    }
    $text = implode("\n", $tips);

    return '<span class="flag ' . $tone . '" tabindex="0" role="img" aria-label="' . T::e($text) . '" data-tip="' . T::e($text) . '">' . T::icon('alert') . '</span>';
};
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
  <h2>What to do</h2>
  <?php if (!$open): ?>
    <p class="muted">Nothing. This order is finished (<?= T::e(strtolower(T::status($order->lifecycleState))) ?>).</p>
  <?php elseif ($steps === []): ?>
    <p class="muted">Nothing. The order is not flagged.</p>
  <?php else: ?>
    <ul class="todo-steps">
      <?php foreach ($steps as [$step, $do]): ?>
        <li><span><?= T::e($step) ?><?php if ($canAct && $do !== null): ?> &nbsp;<a href="<?= T::e($do[0]) ?>"><?= T::e($do[1]) ?></a><?php endif; ?></span></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>

  <?php if ($canAct && $actions !== null && $customer !== null): ?>
    <?php $extra = '';
      if ($conversationLink !== null) {
          $extra .= '<a class="btn" href="' . T::e($conversationLink) . '">' . T::icon('chat') . 'Open messages</a>';
      }
      foreach ($reasons as $r) {
          if (str_ends_with((string) $r['code'], '_CORRECTION_PENDING')) {
              $extra .= '<a class="btn" href="/changes">' . T::icon('edit') . 'Open corrections</a>';
              break;
          }
      }
      echo T::render('_actions', ['actions' => $actions, 'customer' => $customer, 'getPath' => $back, 'getHidden' => [],
          'back' => $back, 'extra' => $extra, 'markHow' => 'call', 'sending' => $sending]); ?>
  <?php elseif ($open && !$canAct): ?>
    <p class="muted small">Your account can look but not act. An admin can change your role on Staff accounts.</p>
  <?php endif; ?>
</div>

<div class="grid2">
  <div class="card">
    <h2>Order details</h2>
    <dl class="kv">
      <dt>Risk</dt><dd><?= T::risk($order->riskLevel) ?><?= $flag($riskTip, $order->riskLevel->value === 'CRITICAL' || $order->riskLevel->value === 'HIGH' ? '' : 'warm') ?></dd>
      <dt>Customer</dt><dd><?= T::e($customer?->name ?? $order->customerId) ?><?= $flag($rowTips['customer'] ?? []) ?>
        <?php if ($customer !== null): ?><div class="muted"><?= T::e($customer->maskedPhone()) ?></div>
          <?php if ($customer->suppressed): ?><span class="chip bad" title="The customer asked not to be texted">opted out of texts</span><?php endif; ?><?php endif; ?></dd>
      <dt>To collect (COD)</dt><dd><strong><?= T::e($order->totalPayable()) ?></strong></dd>
      <dt>Items</dt><dd><?php foreach ($order->items as $item): ?><div><?= (int) $item['qty'] ?> × <?= T::e($item['name']) ?></div><?php endforeach; ?>
        <?php if ($order->items === []): ?><span class="muted">none recorded</span><?php endif; ?></dd>
      <?php foreach (['street' => ['Street line', $order->addressLine], 'barangay' => ['Barangay', $order->barangay], 'city' => ['City', $order->cityMunicipality], 'province' => ['Province', $order->province]] as $key => [$name, $value]): ?>
        <dt class="<?= isset($rowTips[$key]) ? 'flagged' : '' ?>"><?= T::e($name) ?></dt><dd><?= T::e($value !== '' ? $value : '—') ?><?= $flag($rowTips[$key] ?? []) ?></dd>
      <?php endforeach; ?>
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

  <div class="card">
  <details class="section" open>
    <summary>Texts to the customer (<?= count($outbox) ?>)</summary>
    <?php if (isset($firstText)): ?>
      <p class="small" style="margin:4px 0 12px"><strong>First text:</strong>
        <span class="chip <?= $firstText['state'] === 'sent' ? 'ok' : ($firstText['state'] === 'waiting' ? 'warm' : 'bad') ?>"><?= T::e($firstText['label']) ?></span>
        <?php if ($firstText['detail'] !== ''): ?><span class="muted"><?= T::e($firstText['detail']) ?></span><?php endif; ?>
        <?php if ($firstText['state'] === 'none' && $canAct): ?> <a href="<?= T::e($back . '?' . http_build_query(['do' => 'text', 'tpl' => \Rts\Domain\Template\OrderConfirmationTemplate::TEMPLATE_ID, 'ord' => $order->orderId])) ?>#actions">Send it by hand</a><?php endif; ?></p>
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
