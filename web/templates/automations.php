<?php use Rts\Infrastructure\Http\Template as T; ?>
<div class="page-head">
  <h1>Automations</h1>
  <p class="sub">A rule is a record: a trigger, conditions that are inert data, and actions the engine
   asks an executor to perform. Nothing here is code, so behaviour can be tuned without a deploy —
   and nothing here can become code, so configuration cannot execute.</p>
</div>

<div class="card">
<?php if ($automations === []): ?>
  <p class="muted">No automations stored. Run <code>php bin/console install</code>.</p>
<?php else: ?>
  <?php foreach ($automations as $a): ?>
    <div style="border-bottom:1px solid var(--line); padding-bottom:14px; margin-bottom:14px">
      <div>
        <strong><?= T::e($a->name) ?></strong>
        <span class="pill <?= $a->enabled ? 'r-LOW' : 'r-HIGH' ?>"><?= $a->enabled ? 'enabled' : 'DISABLED' ?></span>
        <span class="muted">v<?= (int) $a->version ?> · priority <?= (int) $a->priority ?> ·
          trigger <span class="state"><?= T::e($a->trigger->value) ?></span></span>
      </div>
      <p class="muted" style="margin:6px 0"><?= T::e($a->description) ?></p>
      <table class="rtable">
        <tr><th>When</th><th>Then</th></tr>
        <tr>
          <td>
            <?php if ($a->conditions === []): ?>
              <span class="muted">no conditions — fires on every <?= T::e($a->trigger->value) ?></span>
            <?php else: ?>
              <?php foreach ($a->conditions as $c): ?>
                <div class="state"><?= T::e($c->describe()) ?></div>
              <?php endforeach; ?>
            <?php endif; ?>
          </td>
          <td>
            <?php foreach ($a->actions as $action): ?>
              <div class="state"><?= T::e($action->describe()) ?></div>
            <?php endforeach; ?>
          </td>
        </tr>
      </table>
      <p class="muted" style="font-size:13px; margin-top:8px">
        Idempotency key: <code><?= T::e($a->idempotencyKeyTemplate) ?></code> —
        a repeated key is recorded as <code>SKIPPED_DUPLICATE</code>, never re-executed.<br>
        Review a change before enabling it: <code>php bin/console dry-run &lt;order_id&gt;
        <?= T::e($a->trigger->value) ?></code>
      </p>
    </div>
  <?php endforeach; ?>
<?php endif; ?>
</div>

<div class="card">
  <h2>Recent runs</h2>
  <p class="muted" style="margin-top:0">Every run is logged, including the ones that did nothing.
     “Why did this customer get this message?” and “why didn’t they?” are the same question asked
     from opposite sides, and both are answered here.</p>
  <?php if ($runs === []): ?>
    <p class="muted">No runs recorded yet.</p>
  <?php else: ?>
    <table class="rtable">
      <tr><th>When</th><th>Outcome</th><th>Automation</th><th>Order</th><th>Conditions</th><th>Actions</th></tr>
      <?php foreach ($runs as $run): ?>
        <tr>
          <td class="muted"><?= T::e(date('Y-m-d H:i', intdiv($run->startedAtMillis, 1000))) ?></td>
          <td><span class="pill o-<?= T::e($run->outcome->value) ?>"><?= T::e($run->outcome->value) ?></span></td>
          <td class="state"><?= T::e($run->automationId) ?> v<?= (int) $run->automationVersion ?></td>
          <td><a class="row" href="/orders/<?= T::e($run->orderId) ?>"><?= T::e($run->orderId) ?></a></td>
          <td>
            <?php foreach ($run->conditionResults as $c): ?>
              <div class="state"><?= T::e($c->describe()) ?></div>
            <?php endforeach; ?>
            <?php if ($run->conditionResults === []): ?><span class="muted">—</span><?php endif; ?>
          </td>
          <td>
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
    </table>
  <?php endif; ?>
</div>
