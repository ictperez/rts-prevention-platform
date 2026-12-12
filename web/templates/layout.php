<?php use Rts\Infrastructure\Http\Template as T; ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= T::e($title) ?> — RTS Prevention Platform</title>
<style>
  :root {
    --bg: #f6f7f9; --card: #fff; --ink: #16191d; --muted: #666e7a; --line: #e3e6ea;
    --ok: #1b5e20; --warn: #8a6100; --bad: #b71c1c; --crit: #7f0000;
  }
  * { box-sizing: border-box; }
  body { margin: 0; background: var(--bg); color: var(--ink);
         font: 15px/1.5 -apple-system, "Segoe UI", Roboto, sans-serif; }
  header { background: #16191d; color: #fff; padding: 0 20px; }
  header .bar { display: flex; align-items: center; gap: 22px; max-width: 1100px; margin: 0 auto; height: 52px; }
  header strong { font-size: 15px; letter-spacing: .2px; }
  header a { color: #cfd4da; text-decoration: none; font-size: 14px; }
  header a:hover { color: #fff; }
  main { max-width: 1100px; margin: 24px auto 60px; padding: 0 20px; }
  h1 { font-size: 22px; margin: 0 0 4px; }
  .sub { color: var(--muted); margin: 0 0 22px; font-size: 14px; }
  .card { background: var(--card); border: 1px solid var(--line); border-radius: 8px; padding: 18px; margin-bottom: 18px; }
  .card h2 { font-size: 14px; text-transform: uppercase; letter-spacing: .6px; color: var(--muted); margin: 0 0 12px; }
  .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; }
  .tile { background: var(--card); border: 1px solid var(--line); border-radius: 8px; padding: 14px; }
  .tile .n { font-size: 26px; font-weight: 600; }
  .tile .k { color: var(--muted); font-size: 12px; text-transform: uppercase; letter-spacing: .5px; }
  table { width: 100%; border-collapse: collapse; font-size: 14px; }
  th { text-align: left; color: var(--muted); font-weight: 600; font-size: 12px;
       text-transform: uppercase; letter-spacing: .5px; padding: 8px 10px; border-bottom: 1px solid var(--line); }
  td { padding: 10px; border-bottom: 1px solid var(--line); vertical-align: top; }
  tr:last-child td { border-bottom: 0; }
  a.row { color: #0b57d0; text-decoration: none; font-weight: 500; }
  .pill { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 12px; font-weight: 600; }
  .r-NONE { background: #eef1f4; color: #4a5158; }
  .r-LOW { background: #e8f2e9; color: var(--ok); }
  .r-MEDIUM { background: #fdf3e0; color: var(--warn); }
  .r-HIGH { background: #fdeaea; color: var(--bad); }
  .r-CRITICAL { background: var(--crit); color: #fff; }
  .state { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 12px; color: #333; }
  .o-SUCCESS { background: #e8f2e9; color: var(--ok); }
  .o-PARTIAL, .o-SKIPPED_RATE_LIMIT { background: #fdf3e0; color: var(--warn); }
  .o-FAILED { background: #fdeaea; color: var(--bad); }
  .o-SKIPPED_DUPLICATE, .o-SKIPPED_CONDITIONS, .o-DRY_RUN { background: #eef1f4; color: #4a5158; }
  .muted { color: var(--muted); }
  .banner { border-radius: 8px; padding: 12px 14px; margin-bottom: 18px; font-size: 14px; }
  .banner.closed { background: #e8f2e9; border: 1px solid #b7ddba; color: var(--ok); }
  .reasons li { margin-bottom: 4px; }
  header .who { margin-left: auto; display: flex; align-items: center; gap: 10px; color: #cfd4da; font-size: 13px; }
  header .who button { background: none; border: 1px solid #4a5158; color: #cfd4da; border-radius: 6px;
                       padding: 4px 10px; font: inherit; cursor: pointer; }
  header .who button:hover { color: #fff; border-color: #cfd4da; }
  code { background: #eef1f4; padding: 1px 5px; border-radius: 4px; font-size: 12px; }
</style>
</head>
<body>
<header>
  <div class="bar">
    <strong>RTS Prevention Platform</strong>
    <a href="/">Dashboard</a>
    <a href="/orders">Orders</a>
    <a href="/customers">Customers</a>
    <a href="/messages">Messages</a>
    <a href="/templates">Templates</a>
    <a href="/interventions">Interventions</a>
    <a href="/changes">Changes</a>
    <a href="/conversations">Conversations</a>
    <a href="/automations">Automations</a>
    <a href="/safety">Safety</a>
    <?php if (isset($staffEmail)): ?>
      <form class="who" method="post" action="/logout">
        <span><?= T::e($staffEmail) ?></span>
        <input type="hidden" name="csrf" value="<?= T::e($csrfToken ?? '') ?>">
        <button type="submit">Sign out</button>
      </form>
    <?php endif; ?>
  </div>
</header>
<main>
<?= $content ?>
</main>
</body>
</html>
