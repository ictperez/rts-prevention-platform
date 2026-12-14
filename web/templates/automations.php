<?php use Rts\Infrastructure\Http\Template as T; ?>
<div class="page-head">
  <div>
    <span class="eyebrow">Setup</span>
    <h1>Automations</h1>
  </div>
  <p class="sub">The rules that send texts on their own: <strong>when</strong> an order reaches a status, <strong>if</strong> the conditions hold,
    <strong>then</strong> do the actions. Rules are settings, not code, so they cannot run anything else. Every text still passes the safety switches.</p>
</div>

<div class="card">
<?php if ($automations === []): ?>
  <p class="muted">No automations stored. Run <code>php bin/console install</code>.</p>
<?php else: ?>
  <?php foreach ($automations as $a): ?>
    <div style="border-bottom:1px solid var(--line); padding-bottom:14px; margin-bottom:14px">
      <div>
        <strong style="font-size:16px"><?= T::e($a->name) ?></strong>
        <span class="chip <?= $a->enabled ? 'ok' : 'mute' ?>"><?= $a->enabled ? 'On' : 'Off' ?></span>
        <span class="muted">v<?= (int) $a->version ?> · priority <?= (int) $a->priority ?> ·
          trigger <span class="state"><?= T::e($a->trigger->value) ?></span></span>
      </div>
      <p class="muted" style="margin:6px 0"><?= T::e($a->description) ?></p>
      <div class="table-wrap"><table class="rtable">
        <tr class="head"><th>If</th><th>Then</th></tr>
        <tr>
          <td data-label="If">
            <?php if ($a->conditions === []): ?>
              <span class="muted">no conditions — fires on every <?= T::e($a->trigger->value) ?></span>
            <?php else: ?>
              <?php foreach ($a->conditions as $c): ?>
                <div class="state"><?= T::e($c->describe()) ?></div>
              <?php endforeach; ?>
            <?php endif; ?>
          </td>
          <td data-label="Then">
            <?php foreach ($a->actions as $action): ?>
              <div class="state"><?= T::e($action->describe()) ?></div>
            <?php endforeach; ?>
          </td>
        </tr>
      </table></div>
      <details class="more"><summary>Technical details</summary><div class="small muted">
        Idempotency key: <code><?= T::e($a->idempotencyKeyTemplate) ?></code> —
        a repeated key is recorded as <code>SKIPPED_DUPLICATE</code>, never re-executed.<br>
        Review a change before enabling it: <code>php bin/console dry-run &lt;order_id&gt;
        <?= T::e($a->trigger->value) ?></code>
      </div></details>
    </div>
  <?php endforeach; ?>
<?php endif; ?>
</div>

<div class="card flush">
  <h2>Recent runs</h2>
  <p class="muted small">Every run is recorded, including the ones that did nothing. This answers both "why did this customer get this text?" and "why didn't they?".</p>
  <?php if ($runs === []): ?>
    <div class="empty">No runs recorded yet.</div>
  <?php else: ?>
    <div class="table-wrap"><table class="rtable">
      <tr class="head"><th>When</th><th>Outcome</th><th>Automation</th><th>Order</th><th>Conditions</th><th>Actions</th></tr>
      <?php foreach ($runs as $run): ?>
        <tr>
          <td class="lead muted small"><?= T::e(T::time($run->startedAtMillis)) ?></td>
          <td data-label="Outcome"><span class="pill o-<?= T::e($run->outcome->value) ?>"><?= T::e(T::words($run->outcome->value)) ?></span></td>
          <td data-label="Automation" class="state"><?= T::e($run->automationId) ?> v<?= (int) $run->automationVersion ?></td>
          <td data-label="Order"><a class="row" href="/orders/<?= T::e($run->orderId) ?>"><?= T::e($run->orderId) ?></a></td>
          <td data-label="Conditions">
            <?php foreach ($run->conditionResults as $c): ?>
              <div class="state"><?= T::e($c->describe()) ?></div>
            <?php endforeach; ?>
            <?php if ($run->conditionResults === []): ?><span class="muted">—</span><?php endif; ?>
          </td>
          <td data-label="Actions">
            <?php foreach ($run->actionResults as $r): ?>
              <div class="state"><?= T::e($r->type) ?>: <?= T::e($r->detail) ?></div>
            <?php endforeach; ?>
            <?php if ($run->error !== ''): ?>
              <div class="muted"><?= T::e($run->error) ?></div>
            <?php endif; ?>
            <?php if ($run->actionResults === [] && $run->error === ''): ?><span class="muted">—</span><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </table></div>
  <?php endif; ?>
</div>
