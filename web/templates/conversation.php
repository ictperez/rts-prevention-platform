<?php use Rts\Infrastructure\Http\Template as T; ?>
<h1>Conversation</h1>
<p class="sub"><?= T::e($customer?->name ?? $conversation->customerId) ?>
   · <?= T::e($customer?->maskedPhone() ?? '') ?>
   <?php if ($conversation->orderId !== null): ?>
     · <a class="row" href="/orders/<?= T::e($conversation->orderId) ?>"><?= T::e($conversation->orderId) ?></a>
   <?php endif; ?>
</p>

<?php if ($order !== null): ?>
<div class="card">
  <h2>The order, beside the thread</h2>
  <p class="muted" style="margin-top:0">Context is what makes a reply effective. A message read
     without the order's state behind it is a guess.</p>
  <table>
    <tr>
      <td><strong>Lifecycle</strong><div class="state"><?= T::e($order->lifecycleState->value) ?></div></td>
      <td><strong>Risk</strong><div><span class="pill r-<?= T::e($order->riskLevel->value) ?>">
        <?= T::e($order->riskLevel->value) ?> · <?= number_format($order->riskScore, 1) ?></span></div></td>
      <td><strong>Payable</strong><div><?= T::e($order->currency) ?> <?= T::e($order->totalPayable()) ?></div></td>
      <td><strong>Why</strong>
        <?php if ($assessment === null || $assessment->reasons === []): ?>
          <div class="muted">no active signals</div>
        <?php else: ?>
          <ul class="reasons" style="margin:4px 0 0 16px; padding:0">
            <?php foreach ($assessment->explanations() as $line): ?>
              <li><?= T::e($line) ?></li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </td>
    </tr>
  </table>
</div>
<?php endif; ?>

<div class="card">
  <h2>Thread</h2>
  <?php if ($messages === []): ?>
    <p class="muted">No messages recorded.</p>
  <?php else: ?>
    <?php foreach ($messages as $m): ?>
      <div style="border-left:3px solid <?= $m->isInbound() ? 'var(--warn)' : 'var(--line)' ?>;
                  padding:8px 0 8px 12px; margin-bottom:14px">
        <div class="muted" style="font-size:12px">
          <?= T::e($m->isInbound() ? 'CUSTOMER' : 'PLATFORM') ?>
          · <?= T::e(date('Y-m-d H:i', intdiv($m->createdAtMillis, 1000))) ?>
          <?php if ($m->templateId !== null): ?> · <?= T::e($m->templateId) ?><?php endif; ?>
        </div>
        <p style="margin:6px 0"><?= T::e($m->body) ?></p>

        <?php if ($m->classification !== null): $c = $m->classification; ?>
          <div style="background:#f2f4f7; padding:10px; border-radius:6px; font-size:13px">
            <div>
              <span class="pill r-<?= $c->requiresHuman() ? 'MEDIUM' : 'LOW' ?>">
                <?= T::e($c->primaryIntent->value) ?></span>
              <span class="muted"><?= number_format($c->confidence, 2) ?>
                · <?= T::e($c->method->value) ?>
                · <?= T::e($c->classifierVersion) ?></span>
            </div>
            <div class="muted" style="margin-top:6px">
              <?= T::e($c->primaryIntent->describe()) ?>
            </div>
            <?php if (count($c->intents) > 1): ?>
              <div class="muted">also: <?= T::e(implode(', ', array_slice($c->intentValues(), 1))) ?></div>
            <?php endif; ?>
            <div class="muted" style="margin-top:6px">
              normalized: <span class="state"><?= T::e($c->normalizedBody) ?></span>
            </div>
            <?php if ($c->matchedKeywords !== []): ?>
              <div class="muted">matched: <?= T::e(implode(' · ', $c->matchedKeywords)) ?></div>
            <?php endif; ?>
            <?php if ($c->matchedPatterns !== []): ?>
              <div class="muted">patterns: <?= T::e(implode(' · ', $c->matchedPatterns)) ?></div>
            <?php endif; ?>
            <?php if (!$c->entities->isEmpty()): ?>
              <div class="muted" style="margin-top:6px">
                <strong>proposed, not applied:</strong>
                <?php foreach ($c->entities->toArray() as $k => $v): ?>
                  <?php if ($v !== null): ?><div><?= T::e($k) ?>: <?= T::e((string) $v) ?></div><?php endif; ?>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
            <div class="muted" style="margin-top:6px"><?= T::e($c->reasoning) ?></div>
          </div>

          <div style="margin-top:8px; font-size:13px">
            <strong>Action taken:</strong> <span class="state"><?= T::e($m->actionTaken) ?></span>
            <?php if ($m->interventionId !== null): ?>
              · <a class="row" href="/interventions"><?= T::e($m->interventionId) ?></a>
            <?php endif; ?>
            <?php if ($m->resultingRiskLevel !== null): ?>
              · risk now <span class="pill r-<?= T::e($m->resultingRiskLevel) ?>">
                <?= T::e($m->resultingRiskLevel) ?></span>
            <?php endif; ?>
          </div>
          <?php if ($m->refusals !== []): ?>
            <div style="margin-top:6px; font-size:13px">
              <strong>Refused, and why:</strong>
              <ul class="reasons" style="margin:4px 0 0 16px; padding:0">
                <?php foreach ($m->refusals as $r): ?>
                  <li class="muted"><?= T::e($r) ?></li>
                <?php endforeach; ?>
              </ul>
            </div>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>
</div>

<div class="card">
  <h2>Interventions from this order</h2>
  <?php if ($interventions === []): ?>
    <p class="muted">None.</p>
  <?php else: ?>
    <table>
      <tr><th>Type</th><th>Status</th><th>Risk at creation</th><th>Because</th><th>Outcome</th></tr>
      <?php foreach ($interventions as $i): ?>
        <tr>
          <td class="state"><?= T::e($i->type->value) ?></td>
          <td><span class="pill o-<?= $i->status->value === 'RESOLVED' ? 'SUCCESS' : 'FAILED' ?>">
            <?= T::e($i->status->value) ?></span></td>
          <td><span class="pill r-<?= T::e($i->riskLevelAtCreation->value) ?>">
            <?= T::e($i->riskLevelAtCreation->value) ?></span></td>
          <td class="muted"><?= T::e($i->classificationIntent ?? implode(', ', array_map('strval', $i->triggerReasons))) ?></td>
          <td class="muted"><?= T::e($i->outcome !== '' ? $i->outcome : '—') ?></td>
        </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</div>
