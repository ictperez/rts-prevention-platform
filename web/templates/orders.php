<?php use Rts\Infrastructure\Http\Template as T; ?>
<h1>Orders</h1>
<p class="sub">Lifecycle state and risk are separate fields: where the parcel is, and how likely it is to come back.</p>

<div class="card">
<?php if ($orders === []): ?>
  <p class="muted">No orders. On a development copy, <code>php bin/console seed</code> loads demo data; never run it on the live server.</p>
<?php else: ?>
  <table>
    <tr><th>Order</th><th>Customer</th><th>Lifecycle</th><th>Risk</th><th>Score</th><th>COD</th><th>Destination</th></tr>
    <?php foreach ($orders as $o): ?>
      <tr>
        <td><a class="row" href="/orders/<?= T::e($o->orderId) ?>"><?= T::e($o->orderId) ?></a></td>
        <td><?= T::e($customers[$o->customerId] ?? $o->customerId) ?></td>
        <td class="state"><?= T::e($o->lifecycleState->value) ?></td>
        <td><span class="pill r-<?= T::e($o->riskLevel->value) ?>"><?= T::e($o->riskLevel->value) ?></span></td>
        <td><?= T::e(number_format($o->riskScore, 1)) ?></td>
        <td><?= T::e($o->totalPayable()) ?></td>
        <td class="muted"><?= T::e($o->shortAddress()) ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
<?php endif; ?>
</div>
