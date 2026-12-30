<?php use Rts\Infrastructure\Http\Template as T;
$path = $currentPath ?? '/';
$role = $staffRole ?? null;
$counts = $navCounts ?? [];
// [href, label, badge count, icon, what the screen is for: shown on hover]
$nav = [
    ['/', 'Dashboard', null, 'home', 'What needs attention today'],
    ['/orders', 'Orders', null, 'box', 'Every order from Pancake, with filters and sorting'],
    ['/messages', 'Messages', $counts['conversations'] ?? 0, 'chat', 'Every text with each customer, both ways'],
    ['/interventions', 'Cases', $counts['cases'] ?? 0, 'flag', 'At-risk orders someone needs to follow up'],
    ['/changes', 'Corrections', $counts['changes'] ?? 0, 'edit', 'Address, phone and name changes customers asked for'],
    ['/customers', 'Customers', null, 'users', 'Customers, and who asked not to be texted'],
];
$setup = [
    ['/templates', 'SMS templates', 'file', 'The wording customers receive'],
    ['/stores', 'Stores', 'store', 'Which Facebook page belongs to which store'],
    ['/automations', 'Automations', 'zap', 'When texts go out on their own'],
    ['/safety', 'Safety switches', 'shield', 'What the platform is allowed to do right now'],
];
if ($role !== null && $role->canConfigure()) {
    $setup[] = ['/activity', 'Activity log', 'list', 'Who did what, and when'];
}
if ($role !== null && $role->canAdminister()) {
    $setup[] = ['/staff', 'Staff accounts', 'key', 'Who can sign in, and what they may do'];
}
$isActive = static fn (string $href): bool => $href === '/' ? $path === '/' : str_starts_with($path, $href);
$current = static fn (string $href): string => $isActive($href) ? ' class="active" aria-current="page"' : '';
$roleName = $role !== null ? ucfirst(strtolower($role->value)) : '';
$waiting = 0;
foreach ($counts as $n) {
    $waiting += (int) $n;
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#0F172A">
<title><?= T::e($title) ?> · Velotix</title>
<link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">
<link rel="icon" href="/assets/favicon-32.png" sizes="32x32" type="image/png">
<link rel="apple-touch-icon" href="/assets/apple-touch-icon.png">
<script src="<?= T::e(T::asset('suggest.js')) ?>" defer></script>
<style>
  /* Velotix design (velotix.de, read 2026-12-14): ink #0F172A, teal #00826F
     turning #00A88E on hover, borders #E2E8F0, light #F8FAFC, font Outfit.
     The font and logo are served from this site: staff screens load nothing
     from anywhere else (Content-Security-Policy). */
  @font-face { font-family: "Outfit"; font-style: normal; font-weight: 300 800; font-display: swap;
               src: url("/assets/outfit-latin.woff2") format("woff2"); }
  :root {
    --ink: #0F172A; --ink-2: #1E293B; --ink-3: #334155; --text: #0F172A; --muted: #475569; --faint: #64748B; --hint: #94A3B8;
    --bg: #F8FAFC; --card: #FFFFFF; --line: #E2E8F0; --line-2: #CBD5E1; --soft: #F1F5F9;
    --teal: #00826F; --teal-hover: #00A88E; --teal-soft: #E6F4F1; --teal-ink: #005C4F;
    --ok: #047857; --ok-soft: #ECFDF5; --warn: #92400E; --warn-soft: #FEF3C7; --bad: #B91C1C; --bad-soft: #FEE2E2;
    --crit: #7F1D1D; --info: #1D4ED8; --info-soft: #EFF6FF;
    --radius: 14px; --radius-sm: 8px;
    --shadow: 0 1px 2px rgba(15,23,42,.04), 0 1px 3px rgba(15,23,42,.06);
    --side: 248px;
    --font: "Outfit", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
  }
  * { box-sizing: border-box; }
  html { -webkit-text-size-adjust: 100%; }
  body { margin: 0; background: var(--bg); color: var(--text); font: 15px/1.55 var(--font); overflow-x: hidden; }
  a { color: var(--teal); text-decoration: none; }
  a:hover { color: var(--teal-hover); text-decoration: underline; }
  h1 { font-size: 26px; line-height: 1.2; margin: 0; letter-spacing: -.02em; font-weight: 700; }
  h2 { font-size: 16.5px; margin: 0 0 12px; font-weight: 700; letter-spacing: -.01em; }
  h3 { font-size: 14.5px; margin: 0 0 8px; }
  p { margin: 0 0 10px; }
  code, .mono, .state { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; }
  code { background: var(--soft); border: 1px solid var(--line); padding: 1px 5px; border-radius: 5px; }
  .state { color: var(--faint); }
  :focus-visible { outline: 2px solid var(--teal); outline-offset: 2px; }
  .skip { position: absolute; left: -999px; top: 8px; z-index: 100; background: #fff; padding: 10px 16px; border-radius: 8px; font-weight: 600; }
  .skip:focus { left: 10px; }
  svg.i { width: 18px; height: 18px; flex: 0 0 18px; stroke: currentColor; fill: none; stroke-width: 1.8;
          stroke-linecap: round; stroke-linejoin: round; vertical-align: -3px; }

  /* ---- shell: dark top bar on phones and tablets, dark sidebar from 1024px; both carry the white logo ---- */
  .topbar { position: sticky; top: 0; z-index: 30; background: var(--ink); border-bottom: 1px solid var(--ink-2);
            display: flex; align-items: center; gap: 12px; padding: 0 16px; height: 62px; }
  .topbar .logo { text-decoration: none; }
  .topbar .logo img { height: 18px; width: auto; display: block; }
  .menu-btn { margin-left: auto; display: inline-flex; align-items: center; gap: 8px; color: #fff; cursor: pointer;
              border: 1.5px solid var(--ink-3); border-radius: var(--radius-sm); padding: 8px 14px; font-weight: 600;
              font-size: 15px; user-select: none; min-height: 44px; }
  .menu-btn:hover { border-color: var(--teal-hover); color: #fff; }
  #nav-toggle { position: absolute; opacity: 0; width: 1px; height: 1px; }
  #nav-toggle:focus-visible + .topbar .menu-btn { outline: 2px solid var(--teal-hover); outline-offset: 2px; }
  #nav-toggle:checked + .topbar { border-bottom-color: var(--ink-3); }
  .sidebar { display: none; background: var(--ink); color: var(--line-2); padding: 6px 12px 22px; }
  #nav-toggle:checked ~ .sidebar { display: block; }
  .sidebar .brandmark { display: none; }
  .sidebar .group { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .13em; color: var(--hint);
                    margin: 18px 12px 6px; }
  .sidebar a { display: flex; align-items: center; gap: 11px; color: #E2E8F0; padding: 10px 12px; border-radius: var(--radius-sm);
               font-size: 15px; font-weight: 500; text-decoration: none; min-height: 44px; }
  .sidebar a svg.i { color: var(--hint); }
  .sidebar a:hover { background: var(--ink-2); color: #fff; }
  .sidebar a:hover svg.i { color: var(--teal-hover); }
  .sidebar a.active { background: var(--teal); color: #fff; }
  .sidebar a.active svg.i { color: #fff; }
  .count { margin-left: auto; background: var(--teal-hover); color: #fff; font-size: 12px; font-weight: 700;
           border-radius: 999px; padding: 1px 8px; min-width: 22px; text-align: center; line-height: 1.6; }
  .sidebar a.active .count { background: #fff; color: var(--teal-ink); }
  .menu-btn .count { margin-left: 0; }
  .sidebar .who { border-top: 1px solid var(--ink-2); margin-top: 18px; padding: 16px 12px 0; font-size: 13px; color: var(--hint); }
  .sidebar .who strong { display: block; color: #fff; font-weight: 600; word-break: break-all; font-size: 14px; }
  .sidebar .who .role { display: inline-block; margin-top: 4px; font-size: 11px; font-weight: 700; letter-spacing: .12em;
                        text-transform: uppercase; color: var(--teal-hover); }
  .sidebar .who form { margin-top: 12px; display: flex; gap: 8px; flex-wrap: wrap; }
  .sidebar .who a, .sidebar .who button { display: inline-flex; align-items: center; min-height: 38px; padding: 6px 12px; font-size: 13.5px;
               color: #E2E8F0; background: none; border: 1px solid var(--ink-3); border-radius: var(--radius-sm);
               cursor: pointer; font-family: inherit; font-weight: 500; }
  .sidebar .who a:hover, .sidebar .who button:hover { border-color: var(--teal-hover); color: #fff; background: none; }
  main { padding: 20px 16px 72px; width: 100%; min-width: 0; }
  @media (min-width: 1024px) {
    .topbar { display: none; }
    .sidebar { display: flex !important; flex-direction: column; position: fixed; inset: 0 auto 0 0; width: var(--side);
               overflow-y: auto; padding: 24px 14px 22px; }
    .sidebar .brandmark { display: block; padding: 2px 12px 10px; }
    .sidebar .brandmark a { display: block; min-height: 0; padding: 0; background: none; }
    .sidebar .brandmark img { height: 20px; width: auto; display: block; }
    .sidebar .who { margin-top: auto; }
    main { margin-left: var(--side); width: auto; padding: 30px clamp(20px, 3vw, 48px) 64px; }
  }

  /* ---- page furniture ---- */
  .crumb { font-size: 14px; font-weight: 500; margin-bottom: 8px; }
  .crumb a { color: var(--faint); display: inline-flex; align-items: center; gap: 6px; }
  .crumb a:hover { color: var(--teal); }
  .page-head { margin-bottom: 20px; }
  .page-head .sub { color: var(--muted); font-size: 15px; margin: 8px 0 0; max-width: 92ch; }
  .page-head .sub.row-gap { max-width: none; }
  .card { background: var(--card); border: 1px solid var(--line); border-radius: var(--radius); padding: 18px;
          margin-bottom: 16px; box-shadow: var(--shadow); min-width: 0; }
  .card > h2:first-child { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
  .card h2 .muted { font-weight: 500; }
  .card.flush { padding: 0; overflow: hidden; }
  .card.flush > h2 { padding: 16px 18px 4px; }
  .card.flush > p { padding: 0 18px; }
  /* ---- dashboard ---- */
  .hero { position: relative; overflow: hidden; border-radius: var(--radius); padding: 24px 24px 22px; margin-bottom: 18px; color: #fff;
          background: radial-gradient(120% 140% at 100% 0%, rgba(0,168,142,.35) 0%, rgba(0,168,142,0) 55%), linear-gradient(135deg, var(--ink) 0%, var(--ink-2) 100%); }
  .hero-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
  .hero h1 { color: #fff; margin: 0; }
  .hero-date { color: var(--hint); font-size: 14px; margin-top: 4px; }
  .hero-pill { display: inline-flex; align-items: center; gap: 7px; padding: 6px 12px; border-radius: 999px; font-size: 13px; font-weight: 600;
               border: 1px solid rgba(255,255,255,.18); color: #E2E8F0; background: rgba(255,255,255,.06); }
  .hero-pill:hover { color: #fff; text-decoration: none; border-color: var(--teal-hover); }
  /* Live is green, test mode yellow, everywhere (owner, 2026-12-15). */
  .hero-pill.on { color: #6EE7B7; border-color: rgba(110,231,183,.5); background: rgba(16,185,129,.16); }
  .hero-pill.off { color: #FDE68A; border-color: rgba(253,230,138,.5); background: rgba(253,230,138,.10); }
  .hero-stats { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; margin-top: 20px; }
  @media (min-width: 760px) { .hero-stats { grid-template-columns: repeat(4, minmax(0, 1fr)); } }
  .stat { display: grid; grid-template-columns: auto 1fr; grid-template-rows: auto auto; column-gap: 12px; align-items: center;
          padding: 14px; border-radius: 12px; background: rgba(255,255,255,.06); border: 1px solid rgba(255,255,255,.08); color: #fff; }
  .stat:hover { background: rgba(255,255,255,.1); border-color: rgba(0,168,142,.6); color: #fff; text-decoration: none; }
  .stat-icon { grid-row: span 2; width: 38px; height: 38px; border-radius: 10px; display: grid; place-items: center;
               background: rgba(0,168,142,.18); color: #5EEAD4; }
  .stat-n { font-size: 26px; font-weight: 700; line-height: 1.1; letter-spacing: -.02em; }
  .stat-n.hot { color: #FCA5A5; }
  .stat-k { color: #CBD5E1; font-size: 13px; line-height: 1.3; }
  .card-top, .todo-top { display: flex; align-items: center; gap: 10px; }
  .card-top { justify-content: space-between; margin-bottom: 12px; }
  .card-top h2, .todo-top h2 { margin: 0; }
  .todo-top { padding: 16px 18px 12px; }
  .count-pill { background: var(--teal-soft); color: var(--teal-ink); font-weight: 700; font-size: 12.5px; padding: 2px 9px; border-radius: 999px; }
  ul.tasks { list-style: none; margin: 0; padding: 0; }
  .task { display: flex; align-items: center; gap: 14px; padding: 12px 18px; border-top: 1px solid var(--line); }
  .task:hover { background: var(--bg); }
  .task-icon { width: 36px; height: 36px; flex: 0 0 36px; border-radius: 10px; display: grid; place-items: center; }
  .task-icon.u-urgent { background: var(--bad-soft); color: var(--bad); }
  .task-icon.u-today { background: var(--warn-soft); color: var(--warn); }
  .task-icon.u-later { background: var(--soft); color: var(--faint); }
  .task-main { flex: 1 1 auto; min-width: 0; color: var(--text); }
  .task-main:hover { color: var(--text); text-decoration: none; }
  .task-main:hover .task-title { color: var(--teal); }
  .task-title { display: block; font-weight: 600; }
  .task-quote { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; font-size: 14px; color: var(--text); margin: 2px 0 1px; overflow-wrap: anywhere; }
  .task-quote .muted { font-size: 12.5px; }
  .prio { display: inline-flex; align-items: center; gap: 3px; vertical-align: 1px; padding: 1px 8px 1px 6px; border-radius: 999px; background: #FEF3C7; color: #92400E; font-size: 12px; font-weight: 600; white-space: nowrap; }
  .prio svg { width: 12px; height: 12px; fill: currentColor; }
  .task-meta { display: block; font-size: 13.5px; color: var(--muted); overflow-wrap: anywhere; }
  .urgent-word { color: var(--bad); font-weight: 600; }
  .task-btn { flex: 0 0 auto; }
  .caught-up { display: grid; justify-items: center; gap: 4px; padding: 34px 18px 38px; text-align: center; }
  .caught-up strong { font-size: 16px; }
  .caught-up-icon { width: 48px; height: 48px; border-radius: 50%; display: grid; place-items: center; margin-bottom: 6px;
                    background: var(--teal-soft); color: var(--teal); }
  .caught-up-icon svg.i { width: 24px; height: 24px; flex-basis: 24px; }
  /* thin segmented bar: one whole split into risk levels; the list below names each part */
  .segbar { display: flex; gap: 2px; height: 10px; margin-bottom: 12px; }
  .seg { display: block; min-width: 4px; border-radius: 999px; }
  a.seg:hover { opacity: .8; }
  h2 a.plain { color: inherit; text-decoration: none; }
  h2 a.plain:hover { text-decoration: underline; }
  .s-CRITICAL { background: #991B1B; } .s-HIGH { background: #EF4444; } .s-MEDIUM { background: #F59E0B; }
  .s-LOW { background: #10B981; } .s-NONE { background: #94A3B8; }
  ul.legend-list { list-style: none; margin: 0; padding: 0; }
  .legend-list a { display: flex; align-items: center; gap: 10px; padding: 7px 0; color: var(--text); border-top: 1px solid var(--soft); }
  .legend-list li:first-child a { border-top: 0; }
  .legend-list a:hover { color: var(--teal); text-decoration: none; }
  .swatch { width: 10px; height: 10px; border-radius: 3px; flex: 0 0 10px; }
  .legend-name { flex: 1 1 auto; }
  .legend-n { font-weight: 600; font-variant-numeric: tabular-nums; }
  .legend-pct { width: 42px; text-align: right; color: var(--faint); font-size: 13px; font-variant-numeric: tabular-nums; }
  .muted { color: var(--muted); }
  .msg-foot { margin-top: 16px; }
  .msg-foot .card { margin-bottom: 0; }
  .status-list { display: grid; gap: 0; }
  .status-row { display: flex; align-items: center; justify-content: space-between; padding: 8px 0; border-top: 1px solid var(--line); }
  .status-row:first-child { border-top: 0; }
  .status-help { margin: 12px 0 0; padding-left: 18px; }
  .unknown-row { padding: 10px 0; border-top: 1px solid var(--line); }
  .batch-bar label.phone-only { display: none; }
  @media (max-width: 759px) { .batch-bar label.phone-only { display: inline-flex; } .batch-bar .batch-note { flex-basis: 100%; order: -1; } }
  .bin-card { margin-top: 16px; }
  .bin-actions { text-align: right; white-space: nowrap; }
  .bin-actions form { display: inline-block; vertical-align: top; }
  .bin-actions details { display: inline-block; margin-left: 8px; text-align: left; white-space: normal; max-width: 320px; }
  .bin-foot { border-top: 1px solid var(--line); }
  .batch-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; padding: 12px 16px; border-bottom: 1px solid var(--line); }
  .batch-bar .grow { flex: 1; }
  .batch-note { margin: 0; flex: 1; min-width: 200px; }
  .batch-note.st-bad { color: var(--bad); font-weight: 600; }
  .outbox-table th.tick, .outbox-table td.tick { width: 36px; text-align: center; }
  .outbox-table td.tick input { width: 18px; height: 18px; }
  .outbox-table .msg-preview label { cursor: pointer; }
  @media (max-width: 759px) { table.outbox-table tr { position: relative; padding-right: 52px; } table.outbox-table td.tick { position: absolute; right: 16px; top: 14px; width: auto; } }
  .small { font-size: 13.5px; }
  .tiny { font-size: 12.5px; }
  .row-gap { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
  .grid2 { display: grid; gap: 16px; min-width: 0; }
  .grid2 > * { min-width: 0; }
  @media (min-width: 1100px) { .grid2 { grid-template-columns: minmax(0, 1.5fr) minmax(0, 1fr); } }
  .grid3 { display: grid; gap: 16px; }
  .grid3 > * { min-width: 0; }
  @media (min-width: 900px) { .grid3 { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
  .kv { display: grid; grid-template-columns: minmax(110px, 34%) minmax(0, 1fr); gap: 8px 14px; font-size: 14.5px; margin: 0; }
  .kv dt { color: var(--faint); }
  .kv dd { margin: 0; word-break: break-word; min-width: 0; }
  hr { border: 0; border-top: 1px solid var(--line); margin: 16px 0; }
  .help { font-size: 13.5px; color: var(--muted); }
  details.help-box { background: #fff; border: 1px solid var(--line); border-radius: 10px; padding: 10px 14px; margin-bottom: 16px; font-size: 14px; }
  details.help-box summary { cursor: pointer; font-weight: 600; color: var(--ink); }
  details.help-box summary svg.i { color: var(--teal); }
  details.help-box[open] summary { margin-bottom: 8px; }
  details.help-box ul { margin: 0; padding-left: 18px; }
  details.help-box li { margin-bottom: 4px; }

  /* ---- tiles ---- */
  .tiles { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; margin-bottom: 18px; }
  @media (min-width: 760px) { .tiles { grid-template-columns: repeat(4, minmax(0, 1fr)); } }
  .tile { display: block; background: var(--card); border: 1px solid var(--line); border-radius: var(--radius);
          padding: 16px; color: var(--text); box-shadow: var(--shadow); text-decoration: none !important; transition: border-color .15s; }
  a.tile:hover { border-color: var(--teal); color: var(--text); }
  .tile .n { font-size: 30px; font-weight: 700; line-height: 1.05; letter-spacing: -.02em; }
  .tile .k { color: var(--muted); font-size: 14px; margin-top: 6px; font-weight: 500; }
  .tile .go { color: var(--teal); font-size: 13px; font-weight: 600; margin-top: 8px; display: block; }
  .tile .n.bad { color: var(--bad); }

  /* ---- chips, pills, risk ---- */
  .risk, .chip, .pill { display: inline-flex; align-items: center; gap: 5px; padding: 2px 10px; border-radius: 999px;
                 font-size: 12.5px; font-weight: 600; white-space: nowrap; line-height: 1.6; }
  .risk::before { content: ""; width: 7px; height: 7px; border-radius: 50%; background: currentColor; opacity: .85; }
  .r-NONE { background: var(--soft); color: var(--faint); }
  .r-LOW { background: var(--ok-soft); color: var(--ok); }
  .r-MEDIUM { background: var(--warn-soft); color: var(--warn); }
  .r-HIGH { background: var(--bad-soft); color: var(--bad); }
  .r-CRITICAL { background: var(--crit); color: #fff; }
  .chip { background: var(--soft); color: var(--ink-3); }
  .chip.ok { background: var(--ok-soft); color: var(--ok); }
  .chip.bad { background: var(--bad-soft); color: var(--bad); }
  .chip.warm { background: var(--warn-soft); color: var(--warn); }
  .chip.info { background: var(--info-soft); color: var(--info); }
  .chip.teal { background: var(--teal-soft); color: var(--teal-ink); }
  .chip.mute { background: var(--soft); color: var(--faint); }
  .o-SUCCESS { background: var(--ok-soft); color: var(--ok); }
  .o-PARTIAL, .o-SKIPPED_RATE_LIMIT { background: var(--warn-soft); color: var(--warn); }
  .o-FAILED { background: var(--bad-soft); color: var(--bad); }
  .o-SKIPPED_DUPLICATE, .o-SKIPPED_CONDITIONS, .o-DRY_RUN { background: var(--soft); color: var(--faint); }

  /* ---- buttons and forms (as on velotix.de: 8px corners, ink primary that turns teal) ---- */
  .btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; min-height: 42px;
         padding: 9px 16px; border-radius: var(--radius-sm); border: 1.5px solid var(--line); background: #fff; color: var(--ink);
         font: inherit; font-size: 14.5px; font-weight: 600; cursor: pointer; text-decoration: none !important; white-space: nowrap;
         transition: background .15s, color .15s, border-color .15s; }
  .btn:hover { border-color: var(--teal); color: var(--teal); }
  .btn svg.i { width: 17px; height: 17px; flex-basis: 17px; }
  .btn.primary { background: var(--ink); border-color: var(--ink); color: #fff; }
  .btn.primary:hover { background: var(--teal); border-color: var(--teal); color: #fff; }
  .btn.good { background: var(--teal); border-color: var(--teal); color: #fff; }
  .btn.good:hover { background: var(--teal-hover); border-color: var(--teal-hover); color: #fff; }
  .btn.danger { color: var(--bad); border-color: #FCA5A5; }
  .btn.danger:hover { background: var(--bad-soft); color: var(--bad); border-color: var(--bad); }
  a.danger-link { color: var(--bad); margin-left: 8px; white-space: nowrap; }
  a.danger-link:hover { color: var(--crit); }
  .btn.small { min-height: 34px; padding: 5px 12px; font-size: 13.5px; }
  .btn.block { width: 100%; }
  .btn[disabled] { opacity: .5; cursor: not-allowed; }
  @media (max-width: 759px) { .btn { min-height: 44px; white-space: normal; } .btn.small { min-height: 40px; } }
  form.inline { display: inline; margin: 0; }
  label.field { display: block; font-size: 13.5px; font-weight: 600; color: var(--ink-3); margin-bottom: 5px; }
  input[type=text], input[type=tel], input[type=search], input[type=email], input[type=password], input[type=date], input[type=number], select, textarea {
    width: 100%; font: inherit; font-size: 15px; color: var(--text); background: #fff;
    border: 1.5px solid var(--line-2); border-radius: var(--radius-sm); padding: 9px 12px; min-height: 44px; }
  textarea { min-height: 120px; resize: vertical; line-height: 1.5; }
  input:focus, select:focus, textarea:focus { outline: none; border-color: var(--teal); box-shadow: 0 0 0 3px rgba(0,130,111,.16); }
  input::placeholder, textarea::placeholder { color: var(--hint); }
  input[type=checkbox] { width: 18px; height: 18px; accent-color: var(--teal); }
  .form-row { display: grid; gap: 12px; margin-bottom: 12px; }
  @media (min-width: 700px) { .form-row.cols { grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); align-items: end; } }
  .check { display: inline-flex; align-items: center; gap: 8px; font-size: 14.5px; }
  .field-hint { font-size: 12.5px; color: var(--faint); margin-top: 5px; }

  /* ---- messages to the person using the screen ---- */
  .flash { border-radius: 10px; padding: 12px 16px; margin-bottom: 18px; font-size: 14.5px; border: 1px solid; font-weight: 500;
           display: flex; gap: 10px; align-items: flex-start; }
  .flash.ok { background: var(--ok-soft); border-color: #A7F3D0; color: #065F46; }
  .flash.err { background: var(--bad-soft); border-color: #FECACA; color: #991B1B; }
  .notice { border-radius: 10px; padding: 12px 16px; margin-bottom: 18px; font-size: 14.5px; background: #fff; border: 1px solid var(--line); }
  .notice.warn { background: var(--warn-soft); border-color: #FDE68A; color: #78350F; }
  .notice.okay { background: var(--teal-soft); border-color: #A7DCD3; color: var(--teal-ink); }

  /* ---- tabs: they wrap, so no tab is ever hidden off the edge ---- */
  .tabs { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 16px; }
  .tabs a { padding: 6px 14px; border-radius: 999px; background: #fff; border: 1.5px solid var(--line);
            color: var(--ink); font-size: 14px; font-weight: 600; text-decoration: none; min-height: 38px; display: inline-flex; align-items: center; }
  .tabs a:hover { border-color: var(--teal); color: var(--teal); }
  .tabs a .n { color: var(--faint); font-weight: 500; margin-left: 6px; }
  .tabs a.on { background: var(--ink); color: #fff; border-color: var(--ink); }
  .tabs a.on .n { color: var(--hint); }

  /* ---- lists: tables on wide screens, cards on phones ---- */
  .table-wrap { width: 100%; overflow-x: auto; }
  table { width: 100%; border-collapse: collapse; font-size: 14.5px; }
  th { text-align: left; color: var(--faint); font-weight: 600; font-size: 12px; text-transform: uppercase;
       letter-spacing: .06em; padding: 11px 14px; border-bottom: 1px solid var(--line); background: var(--bg); white-space: nowrap; }
  td { padding: 12px 14px; border-bottom: 1px solid var(--line); vertical-align: top; }
  tr:last-child td { border-bottom: 0; }
  a.row { font-weight: 700; color: var(--ink); }
  a.row:hover { color: var(--teal); }
  /* A whole row opens its item: the row's main link stretches over it. */
  table.click tr:not(.head) { position: relative; }
  table.click tr:not(.head):hover td { background: #F8FAFC; }
  table.click a.row::after { content: ""; position: absolute; inset: 0; }
  table.click td a:not(.row), table.click td form, table.click td button, table.click td details { position: relative; z-index: 1; }
  @media (max-width: 759px) {
    table.rtable, table.rtable tbody, table.rtable tr, table.rtable td { display: block; width: 100%; }
    table.rtable tr.head { display: none; }
    table.rtable tr { padding: 14px 16px; border-bottom: 1px solid var(--line); }
    table.rtable tr:last-child { border-bottom: 0; }
    table.rtable td { border: 0; padding: 3px 0; }
    table.rtable td[data-label]::before { content: attr(data-label); display: inline-block; min-width: 100px;
       color: var(--faint); font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; }
    table.rtable td.lead { font-size: 16px; padding-bottom: 6px; }
  }
  .empty { padding: 34px 18px; text-align: center; color: var(--muted); }
  .empty strong { display: block; color: var(--ink); font-size: 16px; margin-bottom: 4px; }

  /* ---- conversations ---- */
  .thread { display: flex; flex-direction: column; gap: 12px; }
  .bubble { max-width: min(86%, 680px); padding: 11px 14px; border-radius: 16px; font-size: 15px; line-height: 1.5; word-wrap: break-word; }
  .bubble .sms { white-space: pre-line; }
  .bubble .meta { font-size: 12px; color: var(--faint); margin-top: 5px; }
  .bubble .who { display: flex; align-items: center; gap: 5px; font-size: 12px; font-weight: 600; color: var(--muted); margin-bottom: 3px; }
  .bubble .who svg { width: 13px; height: 13px; }
  .bubble.in { align-self: flex-start; background: #fff; box-shadow: inset 3px 0 0 var(--ink); border: 1px solid var(--line); border-bottom-left-radius: 4px; }
  .bubble.out { align-self: flex-end; background: var(--teal-soft); border: 1px solid #A7DCD3; border-bottom-right-radius: 4px; }
  .bubble.out.held { background: var(--soft); border-style: dashed; border-color: var(--line-2); }
  details.more { margin-top: 8px; font-size: 14px; }
  details.more summary { cursor: pointer; color: var(--teal); font-weight: 600; }
  details.more > div { background: var(--bg); border: 1px solid var(--line); border-radius: 10px; padding: 12px; margin-top: 8px; }
  details.section > summary { cursor: pointer; list-style: none; font-weight: 700; font-size: 16px; }
  details.section > summary::-webkit-details-marker { display: none; }
  details.section > summary::after { content: '▾'; float: right; color: var(--faint); }
  details.section[open] > summary { margin-bottom: 12px; }
  .reasons { margin: 0; padding-left: 18px; }
  .reasons li { margin-bottom: 8px; }
  .steps { margin: 0; padding: 0; list-style: none; counter-reset: s; }
  .steps li { position: relative; padding-left: 36px; margin-bottom: 12px; counter-increment: s; }
  .steps li::before { content: counter(s); position: absolute; left: 0; top: 0; width: 24px; height: 24px; border-radius: 50%;
                      background: var(--teal); color: #fff; font-size: 13px; font-weight: 700; display: grid; place-items: center; }
  .reply-box { margin-top: 16px; padding-top: 16px; border-top: 1px solid var(--line); }
  /* The action bar: buttons side by side, each opening its panel below (no script). */
  .acts { margin-top: 4px; }
  .act-radio { position: absolute; opacity: 0; pointer-events: none; width: 1px; height: 1px; }
  .act-buttons { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
  .act-buttons label.btn { cursor: pointer; }
  .act-panel { display: none; position: relative; background: var(--bg); border: 1px solid var(--line); border-radius: 12px; padding: 14px 16px; margin-top: 12px; }
  #act-ask:checked ~ .p-ask, #act-text:checked ~ .p-text, #act-mark:checked ~ .p-mark { display: block; }
  #act-ask:checked ~ .act-buttons label[for="act-ask"], #act-text:checked ~ .act-buttons label[for="act-text"], #act-mark:checked ~ .act-buttons label[for="act-mark"] { background: var(--ink); border-color: var(--ink); color: #fff; }
  #act-ask:focus-visible ~ .act-buttons label[for="act-ask"], #act-text:focus-visible ~ .act-buttons label[for="act-text"], #act-mark:focus-visible ~ .act-buttons label[for="act-mark"] { outline: 2px solid var(--teal); outline-offset: 2px; }
  .act-close { position: absolute; top: 10px; right: 14px; font-size: 13px; color: var(--faint); cursor: pointer; }
  .act-close:hover { color: var(--text); }
  .act-panel .send-text-pick { padding-right: 52px; }
  /* A flag beside a detail: hover or tap to read why. */
  .flag { position: relative; display: inline-flex; align-items: center; color: var(--bad); cursor: help; margin-left: 6px; vertical-align: -2px; }
  .flag.warm { color: #B45309; }
  .flag svg.i { width: 16px; height: 16px; flex-basis: 16px; }
  .flag:hover::after, .flag:focus::after { content: attr(data-tip); position: absolute; left: 0; top: calc(100% + 6px); z-index: 30;
    background: var(--ink); color: #fff; font-size: 12.5px; line-height: 1.45; font-weight: 500; padding: 8px 10px; border-radius: 8px;
    width: max-content; max-width: min(300px, 70vw); white-space: pre-line; box-shadow: 0 6px 18px rgba(15,23,42,.18); }
  .flagged { color: var(--bad); font-weight: 600; }
  .todo-steps { list-style: none; padding: 0; margin: 0 0 12px; display: grid; gap: 6px; }
  .todo-steps li { display: flex; gap: 10px; align-items: baseline; font-size: 15px; }
  .todo-steps li::before { content: ""; width: 8px; height: 8px; border-radius: 50%; background: var(--teal); flex: 0 0 8px; transform: translateY(-1px); }
  .todo-steps a { font-weight: 600; }
  .send-text-pick { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; }
  .send-text-pick label { flex: 1 1 220px; display: flex; flex-direction: column; gap: 4px; }
  .send-text-pick select { width: 100%; }
  .pager { display: flex; flex-wrap: wrap; gap: 8px; justify-content: space-between; align-items: center; padding: 12px 18px; border-top: 1px solid var(--line); }
  /* ---- safety switches ---- */
  .sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
  .row-gap.between { justify-content: space-between; }
  .grid-even { display: grid; gap: 16px; margin-bottom: 16px; }
  .grid-even > * { min-width: 0; margin-bottom: 0; }
  @media (min-width: 1000px) { .grid-even { grid-template-columns: 1fr 1fr; } }
  .live-pill { display: inline-flex; align-items: center; gap: 8px; padding: 7px 14px; border-radius: 999px; font-weight: 600; font-size: 14px; }
  .live-pill .dot, .seen .dot { width: 9px; height: 9px; border-radius: 50%; background: currentColor; flex: none; }
  .live-pill.on { background: #D1FAE5; color: #065F46; }
  .live-pill.test { background: #FEF3C7; color: #92400E; }
  .live-pill.off { background: var(--soft); color: var(--ink-3); }
  .switch-icon { width: 40px; height: 40px; border-radius: 12px; display: grid; place-items: center; background: var(--soft); color: var(--ink-3); flex: none; }
  .state-pill { font-size: 12.5px; font-weight: 700; padding: 3px 11px; border-radius: 999px; letter-spacing: .02em; }
  .state-pill.on { background: var(--teal); color: #fff; }
  .state-pill.off { background: var(--soft); color: var(--ink-3); border: 1px solid var(--line); }
  .switch-foot { font-size: 12.5px; color: var(--faint); }
  .mode-card { display: flex; flex-direction: column; gap: 14px; }
  .mode-card > .switch-foot { border-top: 1px solid var(--line); padding-top: 10px; }
  .mode-grid { display: grid; gap: 14px; }
  @media (min-width: 760px) { .mode-grid { grid-template-columns: 1fr 1fr; } }
  .mode-option { display: flex; flex-direction: column; gap: 10px; padding: 16px 18px; border: 1px solid var(--line); border-radius: 14px; }
  .mode-option p { margin: 0; color: var(--muted); }
  .mode-option form { margin: 0; }
  .mode-top { display: flex; align-items: center; gap: 10px; }
  .mode-top h2 { margin: 0; flex: 1; font-size: 18px; }
  .mode-option .radio { width: 20px; height: 20px; border-radius: 50%; border: 2px solid var(--line-2); flex: none; background: #fff; }
  .mode-option.chosen { border-color: var(--teal); background: var(--teal-soft); }
  .mode-option.chosen .radio { border: 6px solid var(--teal); }
  .mode-option.chosen h2 { color: var(--teal-ink); }
  .mode-option.live.chosen { border-color: #10B981; background: #ECFDF5; }
  .mode-option.live.chosen .radio { border-color: #059669; }
  .mode-option.live.chosen h2 { color: #065F46; }
  .mode-option.live.chosen .state-pill.on { background: #059669; }
  .mode-option.test.chosen { border-color: #F59E0B; background: #FEF3C7; }
  .mode-option.test.chosen .radio { border-color: #D97706; }
  .mode-option.test.chosen h2 { color: #78350F; }
  .mode-option.test.chosen .state-pill.on { background: #D97706; }
  details.go-live summary { list-style: none; display: inline-flex; }
  details.go-live summary::-webkit-details-marker { display: none; }
  details.go-live[open] summary { display: none; }
  .note-warn { display: flex; gap: 8px; align-items: center; margin: 0; color: var(--warn); }
  .pancake-row { display: flex; gap: 14px; align-items: flex-start; }
  .pancake-row > div { flex: 1; min-width: 0; }
  .pancake-row h2 { margin: 0 0 4px; font-size: 17px; }
  .pancake-row p { margin: 0 0 6px; }
  .private-row { display: flex; gap: 14px; align-items: center; margin-top: 10px; padding: 10px 12px; border-radius: 10px; background: var(--soft); }
  .private-row > div { flex: 1; min-width: 0; }
  .private-row p { margin: 2px 0 0; }
  /* ---- on/off switch: a one-button form, no script ---- */
  .toggle-form { margin: 0; flex: none; }
  .msg-filters { display: grid; grid-template-columns: minmax(0,1.3fr) minmax(0,1.3fr) minmax(0,.8fr) minmax(0,1.2fr); gap: 12px 14px; align-items: end; }
  .msg-filters input[type=search], .msg-filters select, .msg-filters input[type=date] { width: 100%; min-width: 0; }
  .msg-filters .mf-prio { grid-column: 1 / 3; align-self: center; margin: 0; }
  .msg-filters .mf-go { grid-column: 3 / 5; justify-content: flex-end; }
  @media (max-width: 899px) { .msg-filters { grid-template-columns: 1fr 1fr; } .msg-filters .mf-wide, .msg-filters .mf-dates { grid-column: 1 / -1; } .msg-filters .mf-prio { grid-column: 1 / -1; } .msg-filters .mf-go { grid-column: 1 / -1; justify-content: flex-start; } }
  mark { background: #FEF08A; color: inherit; padding: 0 1px; border-radius: 3px; }
  .prio-box { display: inline-flex; flex-wrap: wrap; align-items: center; gap: 4px 10px; padding: 4px 6px 4px 12px; border: 1px solid var(--line); border-radius: 12px; background: #fff; }
  .prio-label { display: inline-flex; align-items: center; gap: 5px; font-weight: 600; font-size: 14px; }
  .prio-label svg { width: 15px; height: 15px; fill: #F59E0B; color: #F59E0B; }
  .linkish { background: none; border: 0; padding: 0; color: var(--teal); cursor: pointer; font: inherit; text-decoration: underline; }
  .toggle-wrap { display: inline-flex; align-items: center; gap: 8px; background: none; border: 0; padding: 4px; margin: 0; cursor: pointer;
                 font: inherit; font-size: 13.5px; font-weight: 600; color: var(--ink-3); min-height: 44px; }
  .toggle-wrap.is-locked { cursor: default; opacity: .75; }
  .toggle { position: relative; width: 46px; height: 26px; border-radius: 999px; background: var(--line-2); transition: background .15s; flex: none; }
  .toggle .knob { position: absolute; top: 3px; left: 3px; width: 20px; height: 20px; border-radius: 50%; background: #fff;
                  box-shadow: 0 1px 3px rgba(15, 23, 42, .3); transition: left .15s; }
  .toggle.is-on { background: var(--teal); }
  .toggle.is-on .knob { left: 23px; }
  button.toggle-wrap:hover .toggle { background: var(--faint); }
  button.toggle-wrap:hover .toggle.is-on { background: var(--teal-hover); }
  .toggle-word { min-width: 24px; text-align: right; }
  .note-bad { display: flex; gap: 8px; align-items: center; background: var(--bad-soft); color: var(--bad); padding: 10px 12px; border-radius: 10px; font-size: 14px; }
  .sub-title .count-pill { margin-left: 4px; }
  .tiles.five .k { display: block; }
  @media (min-width: 1100px) { .tiles.five { grid-template-columns: repeat(5, minmax(0, 1fr)); } }
  .head-chips { margin-top: 10px; }
  .head-chips .chip svg.i { width: 14px; height: 14px; }
  .filter-row { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 14px; }
  .filter-row .search-field input { min-height: 44px; font-size: 15px; }
  .history { display: inline-flex; flex-wrap: wrap; gap: 4px 10px; font-size: 14px; font-weight: 500; }
  .h-ok { color: var(--ok); } .h-bad { color: var(--bad); } .h-mute { color: var(--faint); }
  details.more.card { padding: 14px 18px; }
  .sub-title { margin: 20px 0 10px; font-size: 13px; text-transform: uppercase; letter-spacing: .08em; color: var(--faint); }
  .number-list, .device-list, .history-list { list-style: none; margin: 0; padding: 0; }
  .number-list li { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 8px 0; border-bottom: 1px solid var(--line); }
  .number-list .num { display: inline-flex; align-items: center; gap: 8px; font-variant-numeric: tabular-nums; font-weight: 500; }
  .number-list .num svg.i { color: var(--faint); }
  .add-number { display: flex; gap: 8px; margin-top: 12px; flex-wrap: wrap; }
  .add-number input { flex: 1 1 180px; width: auto; }
  .warn-box { margin-top: 10px; padding: 14px; border-radius: 12px; background: var(--warn-soft); color: #78350F; font-size: 13.5px; }
  .warn-box ul { margin: 0 0 12px; padding-left: 18px; }
  .warn-box input[type=text] { flex: 1 1 160px; width: auto; }
  .device-list li { display: flex; gap: 12px; align-items: center; padding: 12px 0; border-bottom: 1px solid var(--line); flex-wrap: wrap; }
  .device-list li:last-child { border-bottom: 0; }
  .device-icon { width: 38px; height: 38px; border-radius: 10px; display: grid; place-items: center; background: var(--soft); color: var(--faint); flex: none; }
  .device-icon.online { background: var(--teal-soft); color: var(--teal); }
  .device-main { flex: 1 1 180px; min-width: 0; }
  .device-side { display: flex; flex-direction: column; align-items: flex-end; gap: 2px; }
  @media (max-width: 559px) { .device-side { align-items: flex-start; padding-left: 50px; } }
  .seen { display: inline-flex; align-items: center; gap: 6px; font-size: 13px; font-weight: 600; color: var(--faint); }
  .seen.online { color: var(--ok); }
  .history-list li:last-child { border-bottom: 0; }
  .history-list li { display: flex; flex-direction: column; gap: 2px; padding: 9px 0; border-bottom: 1px solid var(--line); font-size: 14px; }
  /* ---- search ---- */
  input[data-suggest]::-webkit-calendar-picker-indicator { display: none !important; opacity: 0; width: 0; }
  .side-search { position: relative; margin: 4px 0 6px; }
  .side-search svg.i { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: var(--hint); width: 17px; height: 17px; pointer-events: none; }
  .side-search input { width: 100%; background: var(--ink-2); border: 1px solid var(--ink-3); color: #fff; border-radius: var(--radius-sm);
    padding: 9px 12px 9px 38px; font: inherit; font-size: 14px; min-height: 40px; }
  .side-search input::placeholder { color: var(--hint); }
  .side-search input:focus { outline: none; border-color: var(--teal-hover); background: var(--ink); }
  .topbar .search-btn { margin-left: auto; display: inline-grid; place-items: center; width: 44px; height: 44px; border-radius: 10px;
    border: 1px solid var(--ink-3); color: #E2E8F0; }
  .search-btn + .menu-btn { margin-left: 8px; }
  .topbar .search-btn:hover { border-color: var(--teal-hover); color: #fff; }
  @media (min-width: 1024px) { .topbar .search-btn { display: none; } }
  .search-big { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
  .search-field { position: relative; flex: 1 1 260px; display: block; }
  .search-field svg.i { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: var(--faint); pointer-events: none; }
  .search-field input { width: 100%; padding-left: 42px !important; min-height: 46px; font-size: 16px; }
  .result-list { list-style: none; margin: 0; padding: 0; }
  .result-list a { display: flex; gap: 12px; align-items: center; padding: 10px 4px; border-bottom: 1px solid var(--line); color: var(--ink); }
  .result-list li:last-child a { border-bottom: 0; }
  .result-list a:hover { background: var(--soft); text-decoration: none; }
  .result-list a > span { display: flex; flex-direction: column; }
  .result-list svg.i { color: var(--faint); flex: none; }
  .card-top.pad { padding: 16px 18px 4px; }
  /* ---- templates and automations: new forms, on/off lists ---- */
  .th-sort{color:inherit;text-decoration:none;display:inline-flex;align-items:center;gap:4px;white-space:nowrap}
.th-sort:hover{color:var(--ink,#0f172a)}
.th-sort.on{color:var(--ink,#0f172a)}
.th-arrow{opacity:.45;font-size:11px}
.th-sort.on .th-arrow{opacity:1}
.sort-bar{display:none}
.msg-table td.msg-preview{color:var(--ink-3);max-width:520px}
.msg-table td.msg-preview .from{color:var(--ink);font-weight:600}
.msg-table tr.unread td.lead a.row{font-weight:700}
.msg-table tr.unread td.lead a.row::before{content:"";display:inline-block;width:8px;height:8px;border-radius:50%;background:var(--warn);margin-right:7px;vertical-align:middle}
.msg-table td.nowrap{white-space:nowrap}
.msg-table td.lead{white-space:nowrap}
@media (max-width: 759px){.msg-table td.msg-preview{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}}
@media (min-width: 760px){.msg-table td.msg-preview{white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:340px}}
.thread-actions{margin:12px 0 16px}
.bubble .meta .st-ok{color:var(--ok)}
.bubble .meta .st-warm{color:var(--warn)}
.bubble .meta .st-bad{color:var(--bad)}
@media (max-width: 759px){.sort-bar{display:grid;grid-template-columns:repeat(4,1fr);gap:6px;padding:12px 16px;border-bottom:1px solid var(--line)}
.sort-bar .chip{display:flex;justify-content:center;align-items:center;gap:3px;min-height:40px;padding:0 4px;border:1px solid var(--line);border-radius:999px;background:#fff;color:inherit;text-decoration:none;font-weight:600;font-size:13px}
.sort-bar .chip.on{background:var(--ink,#0f172a);border-color:var(--ink,#0f172a);color:#fff}}
.area-rows{display:flex;flex-direction:column;gap:8px;margin-top:8px}
.area-row{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.seg{display:flex;gap:6px}
.seg form{margin:0}
.wordings{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:12px;margin:8px 0}
.wording-head{margin-bottom:4px}
details.new-card { padding: 14px 18px; }
  details.new-card > summary { cursor: pointer; font-weight: 700; font-size: 16px; display: flex; align-items: center; gap: 8px; list-style: none; }
  details.new-card > summary::-webkit-details-marker { display: none; }
  details.new-card > summary svg.i { color: var(--teal); }
  .tpl-card { margin-bottom: 0; }
  .tpl-head { display: flex; gap: 12px; align-items: flex-start; margin-bottom: 10px; }
  .tpl-title { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px; }
  .tpl-title strong { font-size: 16px; }
  .tpl-card .toggle-wrap { margin: -8px -4px 0 0; }
  .tpl-card.is-off .bubble { opacity: .7; }
  /* ---- automations ---- */
  .auto-list { display: grid; gap: 12px; margin-bottom: 16px; }
  .auto-card { margin-bottom: 0; display: flex; gap: 14px; align-items: flex-start; }
  .auto-main { flex: 1; min-width: 0; }
  .auto-name { font-weight: 600; margin-bottom: 2px; }
  .auto-when { font-weight: 600; font-size: 15.5px; }
  .auto-then { display: flex; gap: 6px; align-items: flex-start; color: var(--ink-3); margin-top: 2px; }
  .auto-then svg.i { color: var(--teal); width: 16px; height: 16px; flex: none; margin-top: 3px; }
  .auto-rules { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
  .auto-meta { display: flex; flex-wrap: wrap; gap: 4px 16px; margin-top: 10px; }
  .auto-meta a { display: inline-flex; align-items: center; gap: 4px; font-weight: 600; }
  .auto-meta a svg.i { width: 14px; height: 14px; }
  .auto-card .toggle-wrap { margin: -8px -4px 0 0; }
  .auto-card.is-off .auto-when, .auto-card.is-off .auto-then { color: var(--faint); }
  .auto-card.is-on .switch-icon { background: var(--teal-soft); color: var(--teal); }
  .toggle-row { display: flex; gap: 10px; align-items: flex-start; padding: 12px 14px; border: 1px solid var(--line); border-radius: 12px; }
  .toggle-row input { margin-top: 4px; }
  .toggle-row > span { display: flex; flex-direction: column; }
  .rule-list { list-style: none; margin: 0; padding: 0; }
  .rule-list li { display: flex; gap: 8px; align-items: flex-start; padding: 6px 0; font-size: 14px; }
  .rule-list li svg.i { width: 16px; height: 16px; flex: none; margin-top: 3px; color: var(--hint); }
  .rule-list li.pass svg.i { color: var(--ok); }
  .rule-list li.fail { color: var(--bad); }
  .rule-list li.fail svg.i { color: var(--bad); }
  .rule-grid { display: grid; gap: 6px 12px; }
  @media (min-width: 640px) { .rule-grid { grid-template-columns: repeat(3, 1fr); grid-auto-flow: column; grid-template-rows: auto auto; } }
  .store-pick { border: 0; padding: 0; margin: 0; display: flex; flex-wrap: wrap; gap: 6px 18px; }
  .store-pick legend { margin-bottom: 6px; }
  .verdict { display: flex; gap: 8px; align-items: center; margin: 14px 0 8px; padding: 10px 12px; border-radius: 10px; font-weight: 600; }
  .verdict.yes { background: var(--ok-soft); color: var(--ok); }
  .verdict.no { background: var(--warn-soft); color: var(--warn); }
</style>
</head>
<body>
<a class="skip" href="#main">Skip to content</a>
<input type="checkbox" id="nav-toggle" aria-label="Show the menu">
<header class="topbar">
  <a class="logo" href="/" aria-label="Velotix: dashboard"><img src="/assets/velotix-logo-white.png" alt="Velotix" width="138" height="18"></a>
  <a class="search-btn" href="/search" aria-label="Search"><?= T::icon('search') ?></a>
  <label class="menu-btn" for="nav-toggle"><?= T::icon('menu') ?> Menu<?php if ($waiting > 0): ?> <span class="count" title="Waiting for someone"><?= $waiting ?></span><?php endif; ?></label>
</header>
<nav class="sidebar" aria-label="Main">
  <div class="brandmark"><a href="/" aria-label="Velotix: dashboard"><img src="/assets/velotix-logo-white.png" alt="Velotix" width="153" height="20"></a></div>
  <form class="side-search" method="get" action="/search" role="search">
    <label class="sr-only" for="side-q">Search</label>
    <?= T::icon('search') ?>
    <input id="side-q" type="search" name="q" data-suggest="search-suggest" autocomplete="off" placeholder="Search" aria-label="Search" value="<?= T::e(($path === '/search') ? ($q ?? '') : '') ?>">
  </form>
  <div class="group">Daily work</div>
  <?php foreach ($nav as [$href, $label, $count, $icon, $hint]): ?>
    <a href="<?= T::e($href) ?>" title="<?= T::e($hint) ?>"<?= $current($href) ?>><?= T::icon($icon) ?><?= T::e($label) ?><?php if ((int) $count > 0): ?><span class="count" title="<?= (int) $count ?> waiting"><?= (int) $count ?></span><?php endif; ?></a>
  <?php endforeach; ?>
  <div class="group">Setup</div>
  <?php foreach ($setup as [$href, $label, $icon, $hint]): ?>
    <a href="<?= T::e($href) ?>" title="<?= T::e($hint) ?>"<?= $current($href) ?>><?= T::icon($icon) ?><?= T::e($label) ?></a>
  <?php endforeach; ?>
  <?php if (isset($staffEmail)): ?>
    <div class="who">
      <strong><?= T::e($staffEmail) ?></strong>
      <span class="role"><?= T::e($roleName) ?></span>
      <form method="post" action="/logout">
        <a href="/account">My account</a>
        <input type="hidden" name="csrf" value="<?= T::e($csrfToken ?? '') ?>">
        <button type="submit">Sign out</button>
      </form>
    </div>
  <?php endif; ?>
</nav>
<datalist id="search-suggest">
<?php foreach ($searchSuggestions ?? [] as $sug): ?>
  <option value="<?= T::e($sug['value']) ?>" label="<?= T::e($sug['label']) ?>"></option>
<?php endforeach; ?>
</datalist>
<main id="main">
<?php if (!empty($flash)): ?>
  <div class="flash <?= $flash['ok'] ? 'ok' : 'err' ?>" role="status"><?= T::icon($flash['ok'] ? 'check' : 'alert') ?><span><?= T::e($flash['message']) ?></span></div>
<?php endif; ?>
<?= $content ?>
</main>
</body>
</html>
