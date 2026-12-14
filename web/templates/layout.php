<?php use Rts\Infrastructure\Http\Template as T;
$path = $currentPath ?? '/';
$role = $staffRole ?? null;
$counts = $navCounts ?? [];
$nav = [
    ['/', 'Dashboard', null, 'home'],
    ['/orders', 'Orders', null, 'box'],
    ['/conversations', 'Conversations', $counts['conversations'] ?? 0, 'chat'],
    ['/interventions', 'Cases', $counts['cases'] ?? 0, 'flag'],
    ['/changes', 'Corrections', $counts['changes'] ?? 0, 'edit'],
    ['/customers', 'Customers', null, 'user'],
    ['/messages', 'Messages', null, 'mail'],
];
$setup = [
    ['/templates', 'SMS templates'],
    ['/stores', 'Stores'],
    ['/automations', 'Automations'],
    ['/safety', 'Safety gates'],
];
if ($role !== null && $role->canConfigure()) {
    $setup[] = ['/activity', 'Activity log'];
}
if ($role !== null && $role->canAdminister()) {
    $setup[] = ['/staff', 'Staff accounts'];
}
$isActive = static fn (string $href): bool => $href === '/' ? $path === '/' : str_starts_with($path, $href);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#0f1b2d">
<title><?= T::e($title) ?> — RTS Platform</title>
<style>
  :root {
    --bg: #f3f5f8; --card: #fff; --ink: #142033; --muted: #5f6b7a; --line: #e2e7ee; --soft: #f7f9fb;
    --brand: #0f1b2d; --accent: #1f6feb; --accent-ink: #fff; --accent-soft: #e8f0fe;
    --ok: #137333; --ok-soft: #e6f4ea; --warn: #9a6700; --warn-soft: #fff4d6;
    --bad: #b3261e; --bad-soft: #fce8e6; --crit: #7a1010; --info: #0b57d0; --info-soft: #e8f0fe;
    --radius: 12px; --shadow: 0 1px 2px rgba(16,24,40,.05), 0 1px 3px rgba(16,24,40,.06);
  }
  * { box-sizing: border-box; }
  html { -webkit-text-size-adjust: 100%; }
  body { margin: 0; background: var(--bg); color: var(--ink);
         font: 15px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; }
  a { color: var(--accent); text-decoration: none; }
  a:hover { text-decoration: underline; }
  h1 { font-size: 22px; line-height: 1.25; margin: 0; letter-spacing: -.2px; }
  h2 { font-size: 15px; margin: 0 0 12px; }
  h3 { font-size: 14px; margin: 0 0 8px; }
  p { margin: 0 0 10px; }
  code, .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; }
  code { background: var(--soft); border: 1px solid var(--line); padding: 1px 5px; border-radius: 5px; }

  /* ---- shell: top bar on phones, sidebar from 960px ---- */
  .topbar { position: sticky; top: 0; z-index: 20; background: var(--brand); color: #fff;
            display: flex; align-items: center; gap: 12px; padding: 0 14px; height: 54px; }
  .topbar .logo { font-weight: 700; letter-spacing: .2px; color: #fff; }
  .topbar .logo small { display: block; font-weight: 500; font-size: 11px; color: #9fb0c8; margin-top: -3px; }
  .menu-btn { margin-left: auto; display: inline-flex; align-items: center; gap: 6px; color: #fff; cursor: pointer;
              border: 1px solid #33445e; border-radius: 8px; padding: 7px 12px; font-weight: 600; font-size: 14px; user-select: none; }
  .menu-btn .badge-dot { background: #ff5f57; }
  #nav-toggle { position: absolute; opacity: 0; pointer-events: none; }
  .sidebar { display: none; background: var(--brand); color: #cfd8e6; padding: 8px 10px 18px; }
  #nav-toggle:checked ~ .sidebar { display: block; }
  .sidebar .group { font-size: 11px; text-transform: uppercase; letter-spacing: .8px; color: #7f91ab; margin: 16px 10px 6px; }
  .sidebar a { display: flex; align-items: center; gap: 10px; color: #dbe3ee; padding: 10px 12px; border-radius: 8px;
               font-size: 15px; text-decoration: none; }
  .sidebar a:hover { background: #1b2a42; }
  .sidebar a.active { background: var(--accent); color: #fff; }
  .sidebar .count { margin-left: auto; background: #ff5f57; color: #fff; font-size: 12px; font-weight: 700;
                    border-radius: 999px; padding: 1px 8px; }
  .sidebar .who { border-top: 1px solid #22324b; margin-top: 16px; padding: 14px 12px 0; font-size: 13px; color: #9fb0c8; }
  .sidebar .who strong { display: block; color: #fff; font-weight: 600; word-break: break-all; }
  .sidebar .who form { margin-top: 10px; display: flex; gap: 8px; flex-wrap: wrap; }
  .sidebar .who a, .sidebar .who button { display: inline-block; padding: 6px 10px; font-size: 13px; color: #dbe3ee;
               background: none; border: 1px solid #33445e; border-radius: 7px; cursor: pointer; font-family: inherit; }
  main { padding: 18px 14px 80px; max-width: 1180px; }
  @media (min-width: 960px) {
    .topbar { display: none; }
    .sidebar { display: block !important; position: fixed; inset: 0 auto 0 0; width: 232px; overflow-y: auto; padding-top: 18px; }
    .sidebar .brandmark { color: #fff; font-weight: 700; padding: 4px 12px 6px; font-size: 16px; }
    .sidebar .brandmark small { display: block; color: #7f91ab; font-weight: 500; font-size: 12px; }
    main { margin-left: 232px; padding: 26px 30px 60px; }
  }
  @media (max-width: 959px) { .sidebar .brandmark { display: none; } }

  /* ---- page furniture ---- */
  .page-head { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 10px 16px; margin-bottom: 16px; }
  .page-head .sub { flex-basis: 100%; color: var(--muted); font-size: 14px; margin: 2px 0 0; }
  .page-head .actions { margin-left: auto; display: flex; gap: 8px; flex-wrap: wrap; }
  .card { background: var(--card); border: 1px solid var(--line); border-radius: var(--radius); padding: 16px;
          margin-bottom: 14px; box-shadow: var(--shadow); }
  .card > h2:first-child { display: flex; align-items: center; gap: 8px; }
  .card.flush { padding: 0; overflow: hidden; }
  .card.flush > h2 { padding: 14px 16px 0; }
  .muted { color: var(--muted); }
  .small { font-size: 13px; }
  .tiny { font-size: 12px; }
  .row-gap { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
  .grid2 { display: grid; gap: 14px; }
  @media (min-width: 900px) { .grid2 { grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr); } }
  .kv { display: grid; grid-template-columns: 130px 1fr; gap: 6px 12px; font-size: 14px; }
  .kv dt { color: var(--muted); }
  .kv dd { margin: 0; word-break: break-word; }
  hr { border: 0; border-top: 1px solid var(--line); margin: 14px 0; }

  /* ---- tiles ---- */
  .tiles { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; margin-bottom: 14px; }
  @media (min-width: 700px) { .tiles { grid-template-columns: repeat(4, minmax(0, 1fr)); } }
  .tile { display: block; background: var(--card); border: 1px solid var(--line); border-radius: var(--radius);
          padding: 14px; color: var(--ink); box-shadow: var(--shadow); text-decoration: none !important; }
  .tile .n { font-size: 28px; font-weight: 700; line-height: 1.1; }
  .tile .k { color: var(--muted); font-size: 13px; margin-top: 4px; }
  .tile.alert { border-color: #f3b8b3; background: #fff8f7; }
  .tile.alert .n { color: var(--bad); }

  /* ---- chips, pills, risk ---- */
  .risk, .chip { display: inline-flex; align-items: center; gap: 4px; padding: 2px 9px; border-radius: 999px;
                 font-size: 12px; font-weight: 600; white-space: nowrap; line-height: 1.6; }
  .r-NONE { background: #eef1f5; color: #4a5565; }
  .r-LOW { background: var(--ok-soft); color: var(--ok); }
  .r-MEDIUM { background: var(--warn-soft); color: var(--warn); }
  .r-HIGH { background: var(--bad-soft); color: var(--bad); }
  .r-CRITICAL { background: var(--crit); color: #fff; }
  .chip { background: #eef1f5; color: #3b4656; font-weight: 600; }
  .chip.ok { background: var(--ok-soft); color: var(--ok); }
  .chip.bad { background: var(--bad-soft); color: var(--bad); }
  .chip.warm { background: #fff1e0; color: #8a4b00; }
  .chip.info { background: var(--info-soft); color: var(--info); }
  .chip.mute { background: #eef1f5; color: #6b7685; }
  .pill { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 12px; font-weight: 600; }
  .o-SUCCESS { background: var(--ok-soft); color: var(--ok); }
  .o-PARTIAL, .o-SKIPPED_RATE_LIMIT { background: var(--warn-soft); color: var(--warn); }
  .o-FAILED { background: var(--bad-soft); color: var(--bad); }
  .o-SKIPPED_DUPLICATE, .o-SKIPPED_CONDITIONS, .o-DRY_RUN { background: #eef1f5; color: #4a5565; }
  .state { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 12px; color: #3b4656; }

  /* ---- buttons and forms ---- */
  .btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; min-height: 40px;
         padding: 8px 14px; border-radius: 9px; border: 1px solid var(--line); background: #fff; color: var(--ink);
         font: inherit; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none !important; white-space: nowrap; }
  .btn:hover { background: var(--soft); }
  .btn.primary { background: var(--accent); border-color: var(--accent); color: #fff; }
  .btn.primary:hover { background: #1a5fd0; }
  .btn.good { background: var(--ok); border-color: var(--ok); color: #fff; }
  .btn.danger { color: var(--bad); border-color: #f0c2bd; }
  .btn.danger:hover { background: var(--bad-soft); }
  .btn.small { min-height: 32px; padding: 4px 10px; font-size: 13px; }
  .btn[disabled] { opacity: .5; cursor: not-allowed; }
  form.inline { display: inline; margin: 0; }
  label.field { display: block; font-size: 13px; font-weight: 600; color: #3b4656; margin-bottom: 4px; }
  input[type=text], input[type=search], input[type=email], input[type=password], input[type=date], select, textarea {
    width: 100%; font: inherit; font-size: 15px; color: var(--ink); background: #fff;
    border: 1px solid #cdd5df; border-radius: 9px; padding: 9px 11px; min-height: 42px; }
  textarea { min-height: 110px; resize: vertical; line-height: 1.45; }
  input:focus, select:focus, textarea:focus { outline: 2px solid var(--accent); outline-offset: 0; border-color: var(--accent); }
  .form-row { display: grid; gap: 10px; margin-bottom: 10px; }
  @media (min-width: 700px) { .form-row.cols { grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); align-items: end; } }
  .check { display: inline-flex; align-items: center; gap: 6px; font-size: 14px; }

  /* ---- flash ---- */
  .flash { border-radius: 10px; padding: 11px 14px; margin-bottom: 14px; font-size: 14px; border: 1px solid; }
  .flash.ok { background: var(--ok-soft); border-color: #b7dfc1; color: #0d5826; }
  .flash.err { background: var(--bad-soft); border-color: #f3c3bd; color: #8c1d18; }
  .notice { border-radius: 10px; padding: 11px 14px; margin-bottom: 14px; font-size: 14px; background: var(--soft); border: 1px solid var(--line); }
  .notice.warn { background: var(--warn-soft); border-color: #f2dc9b; color: #6a4800; }
  .notice.okay { background: var(--ok-soft); border-color: #b7dfc1; color: #0d5826; }

  /* ---- tabs ---- */
  .tabs { display: flex; gap: 6px; overflow-x: auto; padding-bottom: 4px; margin-bottom: 12px; scrollbar-width: thin; }
  .tabs a { flex: 0 0 auto; padding: 7px 12px; border-radius: 999px; background: #fff; border: 1px solid var(--line);
            color: var(--ink); font-size: 14px; font-weight: 600; text-decoration: none; }
  .tabs a .n { color: var(--muted); font-weight: 500; margin-left: 4px; }
  .tabs a.on { background: var(--brand); color: #fff; border-color: var(--brand); }
  .tabs a.on .n { color: #9fb0c8; }

  /* ---- lists that are tables on desktop and cards on phones ---- */
  table { width: 100%; border-collapse: collapse; font-size: 14px; }
  th { text-align: left; color: var(--muted); font-weight: 600; font-size: 12px; text-transform: uppercase;
       letter-spacing: .4px; padding: 10px 12px; border-bottom: 1px solid var(--line); background: var(--soft); }
  td { padding: 11px 12px; border-bottom: 1px solid var(--line); vertical-align: top; }
  tr:last-child td { border-bottom: 0; }
  .card > table:first-child th:first-child { border-top-left-radius: var(--radius); }
  a.row { font-weight: 600; }
  @media (max-width: 759px) {
    table.rtable, table.rtable tbody, table.rtable tr, table.rtable td { display: block; width: 100%; }
    table.rtable tr.head { display: none; }
    table.rtable tr { padding: 12px 14px; border-bottom: 1px solid var(--line); }
    table.rtable td { border: 0; padding: 2px 0; }
    table.rtable td[data-label]::before { content: attr(data-label); display: inline-block; min-width: 92px;
       color: var(--muted); font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: .3px; }
    table.rtable td.lead { font-size: 15px; }
  }
  .empty { padding: 28px 16px; text-align: center; color: var(--muted); }

  /* ---- chat ---- */
  .thread { display: flex; flex-direction: column; gap: 10px; }
  .bubble { max-width: 86%; padding: 10px 12px; border-radius: 14px; font-size: 14.5px; line-height: 1.45; word-wrap: break-word; }
  .bubble .meta { font-size: 11.5px; color: var(--muted); margin-top: 4px; }
  .bubble.in { align-self: flex-start; background: #fff; border: 1px solid var(--line); border-bottom-left-radius: 4px; }
  .bubble.out { align-self: flex-end; background: var(--accent-soft); border: 1px solid #c9dafc; border-bottom-right-radius: 4px; }
  .bubble.out.held { background: #f3f4f6; border-style: dashed; border-color: #c7cdd5; }
  details.more { margin-top: 6px; font-size: 13px; }
  details.more summary { cursor: pointer; color: var(--accent); font-weight: 600; }
  details.more > div { background: var(--soft); border: 1px solid var(--line); border-radius: 8px; padding: 10px; margin-top: 6px; }
  details.section > summary { cursor: pointer; list-style: none; font-weight: 700; font-size: 15px; }
  details.section > summary::-webkit-details-marker { display: none; }
  details.section > summary::after { content: '▾'; float: right; color: var(--muted); }
  details.section[open] > summary { margin-bottom: 12px; }
  .reasons { margin: 0; padding-left: 18px; }
  .reasons li { margin-bottom: 6px; }
  .reply-box { margin-top: 14px; padding-top: 14px; border-top: 1px solid var(--line); }
  .pager { display: flex; gap: 8px; justify-content: space-between; align-items: center; padding: 12px 16px; border-top: 1px solid var(--line); }
</style>
</head>
<body>
<input type="checkbox" id="nav-toggle" aria-hidden="true">
<header class="topbar">
  <a class="logo" href="/">RTS Platform<small>Order care</small></a>
  <label class="menu-btn" for="nav-toggle">☰ Menu<?php if (array_sum($counts) > 0): ?> <span class="count" style="background:#ff5f57;border-radius:999px;padding:0 7px;font-size:12px"><?= (int) array_sum($counts) ?></span><?php endif; ?></label>
</header>
<nav class="sidebar" aria-label="Main">
  <div class="brandmark">RTS Platform<small>Order care</small></div>
  <?php foreach ($nav as [$href, $label, $count]): ?>
    <a href="<?= T::e($href) ?>" class="<?= $isActive($href) ? 'active' : '' ?>">
      <?= T::e($label) ?>
      <?php if ((int) $count > 0): ?><span class="count"><?= (int) $count ?></span><?php endif; ?>
    </a>
  <?php endforeach; ?>
  <div class="group">Setup</div>
  <?php foreach ($setup as [$href, $label]): ?>
    <a href="<?= T::e($href) ?>" class="<?= $isActive($href) ? 'active' : '' ?>"><?= T::e($label) ?></a>
  <?php endforeach; ?>
  <?php if (isset($staffEmail)): ?>
    <div class="who">
      <strong><?= T::e($staffEmail) ?></strong>
      <?= T::e($role?->value ?? '') ?>
      <form method="post" action="/logout">
        <a href="/account">My account</a>
        <input type="hidden" name="csrf" value="<?= T::e($csrfToken ?? '') ?>">
        <button type="submit">Sign out</button>
      </form>
    </div>
  <?php endif; ?>
</nav>
<main>
<?php if (!empty($flash)): ?>
  <div class="flash <?= $flash['ok'] ? 'ok' : 'err' ?>" role="status"><?= T::e($flash['message']) ?></div>
<?php endif; ?>
<?= $content ?>
</main>
</body>
</html>
