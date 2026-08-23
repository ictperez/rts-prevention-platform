<?php use Rts\Infrastructure\Http\Template as T; ?>
<h1>Messages</h1>
<p class="sub">Transport: <?= T::e($transport) ?></p>

<div class="card">
  <h2>Outbox by status</h2>
  <?php if ($counts === []): ?>
    <p class="muted">Nothing queued.</p>
  <?php else: ?>
    <table>
      <?php foreach ($counts as $status => $n): ?>
        <tr><td class="state"><?= T::e($status) ?></td><td><?= (int) $n ?></td></tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</div>

<div class="card">
  <h2>Inbound — the richest RTS signal there is</h2>
  <?php if ($inbound === []): ?>
    <p class="muted">No inbound messages.</p>
  <?php else: ?>
    <table>
      <tr><th>Received</th><th>From</th><th>Message (verbatim)</th></tr>
      <?php foreach ($inbound as $m): ?>
        <tr>
          <td class="muted"><?= T::e(date('Y-m-d H:i', (int) ($m['received_at'] / 1000))) ?></td>
          <td class="muted"><?= T::e($m['from_e164']) ?></td>
          <td><?= T::e($m['body']) ?></td>
        </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</div>
