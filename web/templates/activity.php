<?php use Rts\Infrastructure\Http\Template as T; ?>
<div class="page-head"><div><span class="eyebrow">Setup</span><h1>Activity log</h1></div>
  <p class="sub">Every button pressed on these screens, by whom and when. Nobody can edit or delete it.</p></div>
<div class="card flush">
  <?php if ($entries === []): ?><div class="empty">Nothing yet.</div><?php else: ?>
  <div class="table-wrap"><table class="rtable">
    <tr class="head"><th>When</th><th>Who</th><th>What</th><th>On</th><th>Detail</th></tr>
    <?php foreach ($entries as $e): ?>
      <tr><td class="lead muted small"><?= T::e(T::time($e['at'])) ?></td><td data-label="Who"><?= T::e($e['email']) ?></td>
        <td data-label="What"><?= T::e(T::words((string) $e['action'])) ?></td>
        <td data-label="On" class="small"><?php if ($e['resource_type'] === 'order'): ?><a href="/orders/<?= T::e($e['resource_id']) ?>"><?= T::e($e['resource_id']) ?></a><?php elseif ($e['resource_type'] === 'conversation'): ?><a href="/conversations/<?= T::e($e['resource_id']) ?>">conversation</a><?php else: ?><?= T::e($e['resource_type']) ?> <span class="mono"><?= T::e($e['resource_id']) ?></span><?php endif; ?></td>
        <td data-label="Detail" class="muted small"><?= T::e($e['detail']) ?></td></tr>
    <?php endforeach; ?>
  </table></div><?php endif; ?>
</div>
