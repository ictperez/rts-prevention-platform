<?php use Rts\Infrastructure\Http\Template as T; ?>
<div class="page-head">
  <div>
    <h1>Customers</h1>
  </div>
</div>
<div class="card flush">
<?php if ($customers === []): ?>
  <div class="empty"><strong>No customers yet</strong>Customers appear with their first order from Pancake.</div>
<?php else: ?>
  <div class="table-wrap"><table class="rtable">
    <tr class="head"><th>Name</th><th>Number</th><th>Texts</th></tr>
    <?php foreach ($customers as $c): ?>
      <tr>
        <td class="lead"><?= T::e($c->name) ?></td>
        <td data-label="Number" class="muted"><?= T::e($c->maskedPhone()) ?></td>
        <td data-label="Texts"><?= $c->suppressed ? '<span class="chip bad">Opted out: never texted</span>' : '<span class="chip ok">Can be texted</span>' ?></td>
      </tr>
    <?php endforeach; ?>
  </table></div>
<?php endif; ?>
</div>
