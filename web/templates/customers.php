<?php use Rts\Infrastructure\Http\Template as T; ?>
<div class="page-head">
  <h1>Customers</h1>
  <p class="sub">Numbers are masked here and in every log. A full number is never displayed.</p>
</div>
<div class="card">
<?php if ($customers === []): ?>
  <p class="muted">No customers yet.</p>
<?php else: ?>
  <table class="rtable">
    <tr><th>Name</th><th>Number</th><th>Messaging</th></tr>
    <?php foreach ($customers as $c): ?>
      <tr>
        <td><?= T::e($c->name) ?></td>
        <td class="muted"><?= T::e($c->maskedPhone()) ?></td>
        <td><?= $c->suppressed ? '<span class="pill r-HIGH">SUPPRESSED</span>' : '<span class="pill r-LOW">allowed</span>' ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
<?php endif; ?>
</div>
