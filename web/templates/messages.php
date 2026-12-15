<?php use Rts\Infrastructure\Http\Template as T; ?>
<div class="page-head">
  <div>
    <h1>Texts sent</h1>
  </div>
</div>

<div class="card">
  <h2>Our texts by status</h2>
  <?php if ($counts === []): ?>
    <p class="muted">No texts yet.</p>
  <?php else: ?>
    <div class="row-gap">
      <?php foreach ($counts as $status => $n): ?>
        <span class="chip"><?= T::e(T::words((string) $status)) ?> · <?= (int) $n ?></span>
      <?php endforeach; ?>
    </div>
    <details class="help-box" style="margin:12px 0 0">
      <summary>What the statuses mean</summary>
      <ul class="small muted">
        <li><strong>Queued</strong>: made, but sending is switched off or not allowed to this number, so it waits.</li>
        <li><strong>Sent</strong> / <strong>Delivered</strong>: the phone gateway sent it; delivered means the network confirmed it reached the handset.</li>
        <li><strong>Send failed</strong> / <strong>Expired</strong> / <strong>Cancelled</strong>: it did not go out and will not.</li>
      </ul>
    </details>
  <?php endif; ?>
  <?php $queued = (int) ($counts['QUEUED'] ?? 0); if ($canAdmin && $queued > 0): ?>
    <details class="more"><summary>Cancel all <?= $queued ?> queued text<?= $queued === 1 ? '' : 's' ?></summary><div>
      <p class="small" style="margin:0 0 8px">Every text still waiting to go is marked cancelled and will never be sent, for every order. Use it when the waiting texts have old wording. Texts already sent are not touched, and the cancelled ones stay listed.</p>
      <form method="post" action="/messages/cancel-queued"><?= T::csrf() ?>
        <label class="check"><input type="checkbox" name="confirm" value="yes"> Cancel all <?= $queued ?> queued text<?= $queued === 1 ? '' : 's' ?></label>
        <div style="margin-top:8px"><button class="btn small danger" type="submit">Cancel queued texts</button></div></form>
    </div></details>
  <?php endif; ?>
  <?php if ($canAdmin && $resend !== null && ($resend['send'] !== [] || $resend['skipped'] !== [])): $n = count($resend['send']); ?>
    <details class="more"><summary>Send cancelled texts again with the new wording<?= $n > 0 ? ' · ' . $n : '' ?></summary><div>
      <p class="small" style="margin:0 0 8px">Queues today's wording again for texts cancelled by "Cancel all queued texts", once each, and only where it still fits the order:
        the first text to an order still at New, the shipped text to an order still shipped with a tracking number. Nothing goes to a delivered, returned or cancelled order. Test mode or Live still decides who receives them.</p>
      <?php if ($resend['skipped'] !== []): ?>
        <p class="muted tiny" style="margin:0 0 8px">Left out: <?= T::e(implode(', ', array_map(static fn (string $why, int $c): string => $c . ' because ' . $why, array_keys($resend['skipped']), $resend['skipped']))) ?>.</p>
      <?php endif; ?>
      <?php if ($n > 0): ?>
        <form method="post" action="/messages/resend-cancelled"><?= T::csrf() ?>
          <label class="check"><input type="checkbox" name="confirm" value="yes"> Queue <?= $n ?> text<?= $n === 1 ? '' : 's' ?> again</label>
          <div style="margin-top:8px"><button class="btn small primary" type="submit">Queue again</button></div></form>
      <?php else: ?>
        <p class="small">No cancelled text fits its order now.</p>
      <?php endif; ?>
    </div></details>
  <?php endif; ?>
</div>

<div class="card flush">
  <h2>Texts from customers</h2>
  <p class="muted small">Exactly as received. A customer's reply is the earliest warning that a delivery may fail.</p>
  <?php if ($inbound === []): ?>
    <div class="empty">No texts from customers yet.</div>
  <?php else: ?>
    <div class="table-wrap"><table class="rtable">
      <tr class="head"><th>Received</th><th>From</th><th>Message</th></tr>
      <?php foreach ($inbound as $m): ?>
        <tr>
          <td class="lead muted small"><?= T::e(T::time((int) $m['received_at'])) ?></td>
          <td data-label="From" class="muted"><?= T::e(\Rts\Domain\Order\PhoneNumber::mask((string) $m['from_e164'])) ?></td>
          <td data-label="Message"><?= T::e($m['body']) ?></td>
        </tr>
      <?php endforeach; ?>
    </table></div>
  <?php endif; ?>
</div>
