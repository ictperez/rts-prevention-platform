<?php
use Rts\Domain\Change\ChangeField as F;
use Rts\Infrastructure\Http\Template as T;

/** @var \Rts\Domain\Review\CustomerOrderView $view */
/** @var ?\Rts\Domain\Review\ValidationResult $validation */
$err = static fn (string $field): ?string => $validation?->errorFor($field);
$old = static fn (string $field): string => (string) ($submitted[$field] ?? '');
?>
<div class="card">
  <h1>Your order <?= T::e($view->orderNumber) ?></h1>
  <p class="muted">Please check the details below. <strong>If everything is correct you do not
     need to do anything</strong> — this page is here in case something needs fixing.</p>
</div>

<div class="card">
  <h2>What is arriving</h2>
  <dl>
    <?php foreach ($view->items as $item): ?>
      <div class="row">
        <dt><?= T::e($item['name']) ?></dt>
        <dd>&times; <?= (int) $item['qty'] ?></dd>
      </div>
    <?php endforeach; ?>
    <?php if ($view->items === []): ?>
      <div class="row"><dt>Items</dt><dd class="muted">not listed</dd></div>
    <?php endif; ?>
    <div class="row">
      <dt>To pay on delivery</dt>
      <dd class="total"><?= T::e($view->currency) ?> <?= T::e($view->totalPayable) ?></dd>
    </div>
  </dl>
</div>

<div class="card">
  <h2>Where it is going</h2>
  <dl>
    <div class="row"><dt>Recipient</dt><dd><?= T::e($view->recipientName) ?></dd></div>
    <div class="row"><dt>Contact</dt><dd><?= T::e($view->maskedPhone) ?></dd></div>
    <div class="row"><dt>Address</dt><dd><?= T::e($view->fullAddress()) ?></dd></div>
  </dl>
</div>

<?php if (!$view->stillChangeable): ?>
  <div class="card">
    <p class="note" style="margin:0">This parcel is already on its way. You can still tell us
       about a problem and we will do our best, but we may not be able to change it before it
       arrives.</p>
  </div>
<?php endif; ?>

<?php if ($err('form') !== null): ?>
  <div class="card"><p class="stop" style="margin:0"><?= T::e($err('form')) ?></p></div>
<?php endif; ?>

<form method="post" action="/review/<?= T::e($rawToken) ?>" novalidate>
  <div class="card">
    <h2>Everything correct?</h2>
    <p class="muted">One tap and you are done.</p>
    <button type="submit" name="action" value="CONFIRMED" class="primary">
      Yes, everything is correct
    </button>
  </div>

  <div class="card">
    <h2>Something needs changing</h2>
    <p class="muted">Only fill in what is wrong. Leave the rest blank.</p>

    <label for="f_addr">House / unit and street</label>
    <input type="text" id="f_addr" name="<?= F::ADDRESS_LINE->value ?>" inputmode="text"
           autocomplete="address-line1" maxlength="200"
           class="<?= $err(F::ADDRESS_LINE->value) !== null ? 'bad' : '' ?>"
           value="<?= T::e($old(F::ADDRESS_LINE->value)) ?>"
           placeholder="<?= T::e($view->addressLine) ?>">
    <?php if ($err(F::ADDRESS_LINE->value) !== null): ?>
      <p class="err"><?= T::e($err(F::ADDRESS_LINE->value)) ?></p>
    <?php endif; ?>

    <label for="f_brgy">Barangay</label>
    <input type="text" id="f_brgy" name="<?= F::BARANGAY->value ?>" maxlength="100"
           class="<?= $err(F::BARANGAY->value) !== null ? 'bad' : '' ?>"
           value="<?= T::e($old(F::BARANGAY->value)) ?>"
           placeholder="<?= T::e($view->barangay) ?>">

    <label for="f_city">City or municipality</label>
    <input type="text" id="f_city" name="<?= F::CITY_MUNICIPALITY->value ?>" maxlength="100"
           autocomplete="address-level2"
           class="<?= $err(F::CITY_MUNICIPALITY->value) !== null ? 'bad' : '' ?>"
           value="<?= T::e($old(F::CITY_MUNICIPALITY->value)) ?>"
           placeholder="<?= T::e($view->cityMunicipality) ?>">

    <label for="f_prov">Province</label>
    <input type="text" id="f_prov" name="<?= F::PROVINCE->value ?>" maxlength="100"
           autocomplete="address-level1"
           class="<?= $err(F::PROVINCE->value) !== null ? 'bad' : '' ?>"
           value="<?= T::e($old(F::PROVINCE->value)) ?>"
           placeholder="<?= T::e($view->province) ?>">

    <label for="f_phone">Contact number</label>
    <input type="tel" id="f_phone" name="<?= F::CONTACT_NUMBER->value ?>" inputmode="tel"
           autocomplete="tel" maxlength="20"
           class="<?= $err(F::CONTACT_NUMBER->value) !== null ? 'bad' : '' ?>"
           value="<?= T::e($old(F::CONTACT_NUMBER->value)) ?>"
           placeholder="0917 123 4567">
    <?php if ($err(F::CONTACT_NUMBER->value) !== null): ?>
      <p class="err"><?= T::e($err(F::CONTACT_NUMBER->value)) ?></p>
    <?php endif; ?>

    <label for="f_name">Who will receive it</label>
    <input type="text" id="f_name" name="<?= F::RECIPIENT_NAME->value ?>" maxlength="120"
           autocomplete="name"
           class="<?= $err(F::RECIPIENT_NAME->value) !== null ? 'bad' : '' ?>"
           value="<?= T::e($old(F::RECIPIENT_NAME->value)) ?>"
           placeholder="<?= T::e($view->recipientName) ?>">

    <label for="f_items">Items or quantity</label>
    <input type="text" id="f_items" name="<?= F::ITEMS->value ?>" maxlength="500"
           class="<?= $err(F::ITEMS->value) !== null ? 'bad' : '' ?>"
           value="<?= T::e($old(F::ITEMS->value)) ?>"
           placeholder="Tell us what should be different">

    <label for="f_note">Anything else we should know</label>
    <textarea id="f_note" name="note" maxlength="1000"
              class="<?= $err('note') !== null ? 'bad' : '' ?>"
              placeholder="A landmark, a gate code, the best time to deliver…"><?= T::e($old('note')) ?></textarea>
    <?php if ($err('note') !== null): ?><p class="err"><?= T::e($err('note')) ?></p><?php endif; ?>

    <details>
      <summary>I want to cancel this order</summary>
      <label class="check" for="f_cancel">
        <input type="checkbox" id="f_cancel" name="<?= F::CANCELLATION->value ?>" value="1">
        <span>Please cancel this order. We will look at your request and get back to you —
              it is not cancelled until we confirm it.</span>
      </label>
    </details>

    <p class="muted" style="margin-top:16px">We will review what you send and get back to you.
       Nothing changes until we have.</p>

    <button type="submit" name="action" value="CORRECTION_REQUESTED" class="secondary"
            style="margin-top:8px">
      Send my correction
    </button>
  </div>
</form>
