<?php
/**
 * The action bar of an order or a customer's messages (owner, 2026-12-15):
 * Ask to confirm, Send a saved text, Mark as confirmed, side by side. Each
 * opens its panel below without script (radio buttons and CSS); the two that
 * text show the text before it is sent.
 *
 * @var array<string,mixed> $actions from Controllers::orderActions
 * @var \Rts\Domain\Order\Customer $customer
 * @var string $getPath where the Preview forms go (GET)
 * @var array<string,string> $getHidden fields that keep the page as it is
 * @var string $back where a POST returns
 * @var string $extra more buttons, already escaped
 * @var string $markHow the "How?" chosen first
 * @var bool $sending
 */
use Rts\Infrastructure\Http\Template as T;
use Rts\Application\Controllers;

$a = $actions;
$canText = !$customer->suppressed;
$openOrders = $a['openOrders'];
$orders = $a['orders'];
$panel = $a['panel'];
$ap = $a['askPreview'];
$tp = $a['textPreview'];
$showAsk = $canText && $openOrders !== [] && ($a['askOn']['order'] || $a['askOn']['address']);
$showText = $canText && $orders !== [] && $a['savedTexts'] !== [];
$showMark = $openOrders !== [];
$label = static fn ($o): string => ($o->pancakeOrderId ?? $o->orderId) . ' · ' . T::status($o->lifecycleState);
$hidden = static function (array $fields): string {
    $html = '';
    foreach ($fields as $k => $v) {
        $html .= '<input type="hidden" name="' . T::e((string) $k) . '" value="' . T::e((string) $v) . '">';
    }

    return $html;
};
$orderField = static function (array $list, ?string $picked, string $name = 'ord') use ($label): string {
    if (count($list) === 1) {
        return '<input type="hidden" name="' . T::e($name) . '" value="' . T::e($list[0]->orderId) . '">';
    }
    $html = '<label><span class="field">Order</span><select name="' . T::e($name) . '">';
    foreach ($list as $o) {
        $html .= '<option value="' . T::e($o->orderId) . '"' . ($o->orderId === $picked ? ' selected' : '') . '>' . T::e($label($o)) . '</option>';
    }

    return $html . '</select></label>';
};
$sendNote = $sending ? 'Sends through the phone, in test mode or Live.' : 'Sending is off: the text waits until it is switched on.';
?>
<div class="acts" id="actions">
  <input class="act-radio" type="radio" name="acts" id="act-none" <?= $panel === null ? 'checked' : '' ?>>
  <?php if ($showAsk): ?><input class="act-radio" type="radio" name="acts" id="act-ask" <?= $panel === 'ask' ? 'checked' : '' ?>><?php endif; ?>
  <?php if ($showText): ?><input class="act-radio" type="radio" name="acts" id="act-text" <?= $panel === 'text' ? 'checked' : '' ?>><?php endif; ?>
  <?php if ($showMark): ?><input class="act-radio" type="radio" name="acts" id="act-mark" <?= $panel === 'mark' ? 'checked' : '' ?>><?php endif; ?>

  <div class="act-buttons">
    <?php if ($showAsk): ?><label class="btn" for="act-ask"><?= T::icon('send') ?>Ask to confirm</label><?php endif; ?>
    <?php if ($showText): ?><label class="btn" for="act-text"><?= T::icon('chat') ?>Send a saved text</label><?php endif; ?>
    <?php if ($showMark): ?><label class="btn" for="act-mark"><?= T::icon('check') ?>Mark as confirmed</label><?php endif; ?>
    <?= $extra ?>
  </div>

  <?php if ($showAsk): ?>
  <div class="act-panel p-ask">
    <label class="act-close" for="act-none" title="Close">Close</label>
    <form method="get" action="<?= T::e($getPath) ?>#actions" class="send-text-pick">
      <?= $hidden($getHidden + ['do' => 'ask']) ?>
      <label><span class="field">Ask</span>
        <select name="ask">
          <?php if ($a['askOn']['order']): ?><option value="order" <?= $a['askKind'] === 'order' ? 'selected' : '' ?>>Ask to confirm order</option><?php endif; ?>
          <?php if ($a['askOn']['address']): ?><option value="address" <?= $a['askKind'] === 'address' ? 'selected' : '' ?>>Ask to confirm address</option><?php endif; ?>
        </select></label>
      <?= $orderField($openOrders, $ap['orderId'] ?? $a['pickedOpen']) ?>
      <button class="btn small" type="submit">Preview</button>
    </form>
    <?php if ($ap !== null): ?>
      <?php if ($ap['ok']): ?>
        <div class="thread" style="margin-top:12px"><div class="bubble out held"><div class="sms"><?= T::e($ap['body']) ?></div>
          <div class="meta">Preview · <?= (int) $ap['parts'] ?> part(s) · not sent yet</div></div></div>
        <form method="post" action="/orders/<?= T::e($ap['orderId']) ?>/<?= $ap['kind'] === 'address' ? 'address-check' : 'request-confirmation' ?>" class="row-gap" style="margin-top:8px">
          <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>">
          <span class="muted tiny"><?= $ap['problem'] !== '' ? T::e($ap['problem']) : T::e($sendNote) ?><?= $ap['sent'] > 0 ? ' · asked ' . (int) $ap['sent'] . ' of 3, last ' . T::e(T::time($ap['last'])) : '' ?></span>
          <button class="btn primary" type="submit" style="margin-left:auto" <?= $ap['problem'] !== '' ? 'disabled' : '' ?>><?= T::icon('send') ?>Send</button>
        </form>
      <?php else: ?>
        <p class="small" style="margin-top:10px"><span class="chip bad">Cannot be sent</span> <?= T::e($ap['problem']) ?></p>
      <?php endif; ?>
    <?php endif; ?>
    <p class="field-hint">A reply of OO or YES confirms it. At most 3 of each per order, 12 hours apart.</p>
  </div>
  <?php endif; ?>

  <?php if ($showText): ?>
  <div class="act-panel p-text" id="send-text">
    <label class="act-close" for="act-none" title="Close">Close</label>
    <form method="get" action="<?= T::e($getPath) ?>#actions" class="send-text-pick">
      <?= $hidden($getHidden + ['do' => 'text']) ?>
      <label><span class="field">Text</span>
        <select name="tpl">
          <?php $pickedText = $tp['templateId'] ?? array_key_first($a['savedTexts']); foreach ($a['savedTexts'] as $id => $t): ?>
            <option value="<?= T::e($id) ?>" <?= $id === $pickedText ? 'selected' : '' ?>><?= T::e($t['name']) ?><?= $t['on'] ? '' : ' (off for automatic sending)' ?></option>
          <?php endforeach; ?>
        </select></label>
      <?= $orderField($orders, $tp['orderId'] ?? $a['picked']) ?>
      <button class="btn small" type="submit">Preview</button>
    </form>
    <?php if ($tp !== null): ?>
      <?php if ($tp['ok']): ?>
        <div class="thread" style="margin-top:12px"><div class="bubble out held"><div class="sms"><?= T::e($tp['body']) ?></div>
          <div class="meta">Preview · <?= (int) $tp['parts'] ?> part(s) · not sent yet</div></div></div>
        <form method="post" action="/orders/<?= T::e($tp['orderId']) ?>/send-text" class="row-gap" style="margin-top:8px">
          <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>"><input type="hidden" name="template_id" value="<?= T::e($tp['templateId']) ?>">
          <span class="muted tiny"><?= T::e($sendNote) ?></span>
          <button class="btn primary" type="submit" style="margin-left:auto"><?= T::icon('send') ?>Send</button>
        </form>
      <?php else: ?>
        <p class="small" style="margin-top:10px"><span class="chip bad">Cannot be made</span> <?= T::e($tp['problem']) ?></p>
      <?php endif; ?>
    <?php endif; ?>
    <p class="field-hint">For when an automatic text did not go. A text that is off for automatic sending can still be sent here.</p>
  </div>
  <?php endif; ?>

  <?php if ($showMark): ?>
  <div class="act-panel p-mark">
    <label class="act-close" for="act-none" title="Close">Close</label>
    <form method="post" action="/confirmations" class="send-text-pick">
      <?= T::csrf() ?><input type="hidden" name="back" value="<?= T::e($back) ?>">
      <?= $orderField($openOrders, $a['pickedOpen'], 'order_id') ?>
      <label><span class="field">How did they confirm?</span>
        <select name="how">
          <?php foreach (['call' => 'On a phone call', 'sms' => 'By text', 'chat' => 'By chat (Messenger etc.)', 'other' => 'Other'] as $v => $w): ?>
            <option value="<?= $v ?>" <?= $v === $markHow ? 'selected' : '' ?>><?= $w ?></option>
          <?php endforeach; ?>
        </select></label>
      <button class="btn good" type="submit"><?= T::icon('check') ?>Mark as confirmed</button>
    </form>
    <p class="field-hint">Saved with your name. Clears the risk, unless they asked to cancel, said they did not order, or part of the address is missing.</p>
  </div>
  <?php endif; ?>
</div>
