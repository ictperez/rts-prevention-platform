<?php use Rts\Infrastructure\Http\Template as T; ?>
<div class="card">
  <h1>Thank you</h1>
  <?php if ($confirmed): ?>
    <p class="good">You confirmed the details for order <?= T::e($view->orderNumber) ?>.
       There is nothing else you need to do.</p>
  <?php else: ?>
    <?php /*
      The wording here is the specification's, near enough verbatim (§10.1):
      the platform never says an order is cancelled, an address is updated, or a
      delivery is rescheduled, because none of those has happened. A customer
      who believes their order is cancelled and then receives it will refuse the
      parcel - producing exactly the return this whole platform exists to stop.
    */ ?>
    <p class="good">We have received your request for order <?= T::e($view->orderNumber) ?>
       and are processing it.</p>
    <p class="muted">Someone will look at it and get back to you. Nothing has been changed yet —
       we will confirm once it has.</p>
  <?php endif; ?>
</div>
