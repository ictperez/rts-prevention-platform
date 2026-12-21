<?php use Rts\Infrastructure\Http\Template as T;
$sending = !empty($gates['SMS_ALLOW_SEND']);
$chats = (int) ($navCounts['conversations'] ?? 0);
$highCritical = (int) (($riskCounts['CRITICAL'] ?? 0) + ($riskCounts['HIGH'] ?? 0));
$urgentN = count(array_filter($todo, static fn (array $t): bool => $t['urgency'] === 'urgent'));
$limit = 8;
$shown = $showAll ? $todo : array_slice($todo, 0, $limit);
$today = (new \DateTimeImmutable('@' . intdiv((int) $now, 1000)))->setTimezone(new \DateTimeZone('Asia/Manila'))->format('l, j F');
$levels = ['CRITICAL', 'HIGH', 'MEDIUM', 'LOW', 'NONE'];
$riskTotal = array_sum(array_map(static fn (string $l): int => (int) ($riskCounts[$l] ?? 0), $levels));
$textTotal = array_sum(array_map('intval', $messageCounts)); ?>
<section class="hero" aria-labelledby="hero-h">
  <div class="hero-top">
    <div>
      <h1 id="hero-h">Today's work</h1>
      <div class="hero-date"><?= T::e($today) ?></div>
    </div>
    <a class="hero-pill <?= $live ? 'on' : 'off' ?>" href="/safety" title="Change on Safety switches">
      <?= T::icon($live ? 'send' : 'shield') ?> <?= $live ? 'Live' : 'Test mode' ?>
    </a>
  </div>
  <div class="hero-stats">
    <a class="stat" href="/orders?attention=1&amp;sort=risk">
      <span class="stat-icon"><?= T::icon('alert') ?></span>
      <span class="stat-n<?= $atRiskTotal > 0 ? ' hot' : '' ?>"><?= (int) $atRiskTotal ?></span>
      <span class="stat-k">Need attention</span></a>
    <a class="stat" href="/orders?risk%5B0%5D=CRITICAL&amp;risk%5B1%5D=HIGH&amp;sort=risk">
      <span class="stat-icon"><?= T::icon('flag') ?></span>
      <span class="stat-n"><?= $highCritical ?></span>
      <span class="stat-k">High or critical risk</span></a>
    <a class="stat" href="/messages?show=attention">
      <span class="stat-icon"><?= T::icon('chat') ?></span>
      <span class="stat-n"><?= $chats ?></span>
      <span class="stat-k">Waiting for a reply</span></a>
    <a class="stat" href="/orders">
      <span class="stat-icon"><?= T::icon('box') ?></span>
      <span class="stat-n"><?= (int) $recentTotal ?></span>
      <span class="stat-k">New since yesterday</span></a>
  </div>
</section>

<div class="grid2">
  <section class="card flush" aria-labelledby="todo-h">
    <div class="todo-top">
      <h2 id="todo-h">To do</h2>
      <?php if ($todo !== []): ?>
        <span class="count-pill"><?= count($todo) ?></span>
        <?php if ($urgentN > 0): ?><span class="urgent-word small"><?= $urgentN ?> urgent</span><?php endif; ?>
      <?php endif; ?>
    </div>
    <?php if ($todo === []): ?>
      <div class="caught-up">
        <span class="caught-up-icon"><?= T::icon('check') ?></span>
        <strong>All caught up</strong>
        <span class="muted">Nothing needs you right now.</span>
      </div>
    <?php else: ?>
      <ul class="tasks">
        <?php foreach ($shown as $t): ?>
          <li class="task">
            <span class="task-icon u-<?= T::e($t['urgency']) ?>"><?= T::icon($t['icon']) ?></span>
            <a class="task-main" href="<?= T::e($t['href']) ?>">
              <span class="task-title"><?= T::e($t['title']) ?><?php if (!empty($t['priority'])): ?> <span class="prio" title="Priority customer"><?= T::icon('star') ?>Priority</span><?php endif; ?></span>
              <?php if (isset($t['quote'])): ?><span class="task-quote">“<?= T::e($t['quote']) ?>”<?php if (!empty($t['quoteAt'])): ?> <span class="muted">· <?= T::e(T::time((int) $t['quoteAt'])) ?></span><?php endif; ?></span><?php endif; ?>
              <span class="task-meta"><?php if ($t['urgency'] === 'urgent'): ?><span class="urgent-word">Urgent</span> · <?php endif; ?><?= T::e($t['meta']) ?></span>
            </a>
            <a class="btn small task-btn" href="<?= T::e($t['href']) ?>" tabindex="-1" aria-hidden="true"><?= T::e($t['button']) ?></a>
          </li>
        <?php endforeach; ?>
      </ul>
      <?php if (count($todo) > count($shown)): ?>
        <div class="pager"><a href="/?all=1">Show all <?= count($todo) ?></a></div>
      <?php elseif ($showAll && count($todo) > $limit): ?>
        <div class="pager"><a href="/">Show fewer</a></div>
      <?php endif; ?>
    <?php endif; ?>
  </section>

  <div>
    <section class="card" aria-labelledby="risk-h">
      <div class="card-top"><h2 id="risk-h"><a class="plain" href="/orders">Orders by risk</a></h2><span class="muted small"><?= $riskTotal ?> orders</span></div>
      <?php if ($riskTotal > 0): ?>
        <div class="segbar" role="img" aria-label="Orders by risk: <?= T::e(implode(', ', array_map(static fn (string $l): string => T::words($l) . ' ' . (int) ($riskCounts[$l] ?? 0), $levels))) ?>">
          <?php foreach ($levels as $level): $n = (int) ($riskCounts[$level] ?? 0); if ($n === 0) { continue; } ?>
            <a class="seg s-<?= T::e($level) ?>" style="flex-grow:<?= $n ?>" href="/orders?risk%5B0%5D=<?= T::e($level) ?>" title="<?= T::e(T::words($level)) ?>: <?= $n ?>" aria-label="<?= T::e(T::words($level)) ?> risk orders: <?= $n ?>"></a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
      <ul class="legend-list">
        <?php foreach ($levels as $level): $n = (int) ($riskCounts[$level] ?? 0); ?>
          <li><a href="/orders?risk%5B0%5D=<?= T::e($level) ?>">
            <span class="swatch s-<?= T::e($level) ?>"></span>
            <span class="legend-name"><?= T::e(T::words($level)) ?></span>
            <span class="legend-n"><?= $n ?></span>
            <span class="legend-pct"><?= $riskTotal > 0 ? (int) round($n * 100 / $riskTotal) . '%' : '' ?></span>
          </a></li>
        <?php endforeach; ?>
      </ul>
    </section>

    <section class="card" aria-labelledby="texts-h">
      <div class="card-top"><h2 id="texts-h"><a class="plain" href="/messages">Messages</a></h2><span class="muted small"><?= $textTotal ?> Total</span></div>
      <?php if ($messageCounts === []): ?>
        <p class="muted small" style="margin:0">None yet.</p>
      <?php else: ?>
        <ul class="legend-list">
          <?php foreach ($messageCounts as $status => $n): ?>
            <li><a href="<?= T::e(match ((string) $status) { 'QUEUED' => '/messages?show=queued', 'DELIVERED' => '/messages?show=delivered', default => '/messages' }) ?>">
              <span class="legend-name"><?= T::e(T::words((string) $status)) ?></span>
              <span class="legend-n"><?= (int) $n ?></span>
            </a></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>
  </div>
</div>
