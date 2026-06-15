<?php
/**
 * Connectivity
 * https://github.com/Devenet/Connectivity
 *
 *  Display log results for a month
 */

/* CONFIGURATION */
$LOG_DIR = __DIR__ . '/logs';

// Latency thresholds (in ms)
const LAT_OK = 5;
const LAT_DEG = 25;


/* RUNTIME */
$start_time = microtime(true);
const APP_VERSION = '1.0.0';

// Detect log files
$available_months = [];
foreach (glob($LOG_DIR . '/log_[0-9][0-9][0-9][0-9]-[0-9][0-9].csv') as $f) {
  if (preg_match('/log_(\d{4}-\d{2})\.csv$/', $f, $m)) {
    $available_months[] = $m[1];
  }
}
rsort($available_months);

// Determine which month to display
$current_ym  = date('Y-m');
$selected_ym = isset($_GET['month']) && preg_match('/^\d{4}-\d{2}$/', $_GET['month']) ? $_GET['month'] : $current_ym;
$LOG_FILE   = $LOG_DIR . '/log_' . $selected_ym . '.csv';
$is_current = $selected_ym === $current_ym;

if (!in_array($current_ym, $available_months))
  array_unshift($available_months, $current_ym);

[$sel_year, $sel_mon] = explode('-', $selected_ym);
$days_in_month = (int)date('t', mktime(0, 0, 0, (int)$sel_mon, 1, (int)$sel_year));

// IntlDateFormatter otherwise static array fallback
if (class_exists('IntlDateFormatter')) {
  $fmt = new IntlDateFormatter('en_US', IntlDateFormatter::LONG, IntlDateFormatter::NONE, null, null, 'MMMM yyyy');
  $month_label = $fmt->format(mktime(0, 0, 0, (int)$sel_mon, 1, (int)$sel_year));
} else {
  $month_names = ['01'=>'January','02'=>'February','03'=>'March','04'=>'April',
                  '05'=>'May','06'=>'June','07'=>'July','08'=>'August',
                  '09'=>'September','10'=>'October','11'=>'November','12'=>'December'];
  $month_label = ($month_names[$sel_mon] ?? $sel_mon) . ' ' . $sel_year;
}

// Duration helper
function format_duration(int $secs): string {
  if ($secs <= 0) return '0 min';
  $h = intdiv($secs, 3600);
  $m = intdiv($secs % 3600, 60);
  if ($h > 0) return $h . ' h' . ($m > 0 ? ' ' . $m . ' min' : '');
  if ($m > 0) return $m . ' min';
  return $secs . ' s';
}

// Valid status values
const VALID_STATUSES = ['ok', 'degraded', 'down'];

// Parse CSV + compute all stats in one pass
$all        = [];
$total_m    = 0;
$ok_m       = 0;
$degraded_m = 0;
$down_m     = 0;
$lat_sum    = 0.0;
$lat_count  = 0;
$lat_min    = PHP_FLOAT_MAX;
$lat_max    = 0.0;
$last       = null;

if (file_exists($LOG_FILE)) {
  $lines = array_reverse(file($LOG_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
  foreach ($lines as $line) {
    $p = str_getcsv($line);
    if (count($p) < 4) continue;
    $row = [
      'ts'      => htmlspecialchars($p[0], ENT_QUOTES, 'UTF-8'),
      'status'  => in_array($p[1], VALID_STATUSES) ? $p[1] : 'unknown',
      'latency' => is_numeric($p[2]) ? $p[2] : '-',
      'targets' => htmlspecialchars($p[3], ENT_QUOTES, 'UTF-8'),
    ];
    $all[] = $row;
    $total_m++;
    if     ($p[1] === 'ok')       $ok_m++;
    elseif ($p[1] === 'degraded') $degraded_m++;
    elseif ($p[1] === 'down')     $down_m++;
    if ($row['latency'] !== '-') {
      $v = (float)$row['latency'];
      $lat_sum += $v; $lat_count++;
      if ($v < $lat_min) $lat_min = $v;
      if ($v > $lat_max) $lat_max = $v;
    }
    if ($last === null) $last = $row;
  }
}

$last_status = $last ? $last['status'] : 'unknown';
$last_ts     = $last ? $last['ts']     : '—';
$uptime_m    = $total_m  > 0 ? round($ok_m / $total_m * 100, 2) : 0;
$avg_lat_m   = $lat_count > 0 ? round($lat_sum / $lat_count, 1) : '-';
$min_lat_m   = $lat_count > 0 ? round($lat_min, 1) : '-';
$max_lat_m   = $lat_count > 0 ? round($lat_max, 1) : '-';

// Outage detection (chronological scan)
$outages         = [];
$in_outage       = false;
$outage_start    = '';
$outage_status   = '';
$outage_ts_start = 0;

for ($i = count($all) - 1; $i >= 0; $i--) {
  $r = $all[$i];
  if ($r['status'] !== 'ok') {
    if (!$in_outage) {
      $in_outage       = true;
      $outage_start    = $r['ts'];
      $outage_ts_start = strtotime($r['ts']);
      $outage_status   = $r['status'];
    } elseif ($r['status'] === 'down') {
      $outage_status = 'down';
    }
  } else if ($in_outage) {
    $secs = max(0, strtotime($r['ts']) - $outage_ts_start);
    $outages[] = ['start' => $outage_start, 'end' => $r['ts'], 'status' => $outage_status, 'secs' => $secs];
    $in_outage = false;
  }
}
if ($in_outage) {
  $outages[] = ['start' => $outage_start, 'end' => 'Ongoing', 'status' => $outage_status, 'secs' => 0];
}
$outages = array_reverse($outages);

// KPI aggregates
$incidents_down      = 0;
$incidents_degraded  = 0;
$total_downtime_secs = 0;
$inc_dur_min         = PHP_INT_MAX;
$inc_dur_max         = 0;

foreach ($outages as $o) {
  if ($o['status'] === 'down') $incidents_down++;
  else $incidents_degraded++;
  if ($o['end'] !== 'Ongoing') {
    $total_downtime_secs += $o['secs'];
    if ($o['secs'] < $inc_dur_min) $inc_dur_min = $o['secs'];
    if ($o['secs'] > $inc_dur_max) $inc_dur_max = $o['secs'];
  }
}
$incidents_total = count($outages);
$inc_dur_str = $inc_dur_min !== PHP_INT_MAX
  ? format_duration($inc_dur_min) . ' → ' . format_duration($inc_dur_max)
  : '';

// Availability + Latency
$strip_html  = '';
$strip_first = '';
$strip_last  = '';
$latmap_html = '';

if ($all) {
  // Availability (5-min blocks, chronological)
  $avail_parts = [];
  for ($i = count($all) - 1; $i >= 0; $i--) {
    $r     = $all[$i];
    $s     = in_array($r['status'], VALID_STATUSES) ? $r['status'] : 'unknown';
    $label = strtoupper($s);
    $char  = $s === 'ok' ? '○' : ($s === 'degraded' ? '●' : '■');

    // Option A: enrich tooltip with targets reached for degraded entries
    if ($s === 'degraded') {
      $tip = '[' . $label . '] ' . $r['ts'] . ' (' . $r['targets'] . ')';
      $cls = 'degraded';
    } else {
      $tip   = '[' . $label . '] ' . $r['ts'];
      $cls   = $s;
    }

    $avail_parts[] = '<span class="ts-block ' . $cls . '" title="' . $tip . '" aria-label="' . $label . '">' . $char . '</span> ';
  }
  $strip_html  = implode('', $avail_parts);
  $strip_first = substr($all[count($all) - 1]['ts'], 0, 10);
  $strip_last  = substr($all[0]['ts'], 0, 10);

  // Latency (5-min blocks, chronological)
  $latmap_parts = [];
  for ($i = count($all) - 1; $i >= 0; $i--) {
    $r = $all[$i];
    if ($r['status'] === 'down' || $r['status'] === 'unknown') {
      // Show a distinct "down" block with no latency value
      $latmap_parts[] = '<span class="ts-block lat-down-avail" title="[DOWN] ' . $r['ts'] . '">■</span> ';
      continue;
    }
    if ($r['latency'] === '-') {
      $latmap_parts[] = '<span class="ts-block unknown" title="' . $r['ts'] . ' — N/A"> </span> ';
      continue;
    }
    $v = (float)$r['latency'];
    if ($v <= LAT_OK)      { $cls = 'lat-ok';   $char = '○'; }
    elseif ($v <= LAT_DEG) { $cls = 'lat-deg';  $char = '□'; }
    else                   { $cls = 'lat-down';  $char = '●'; }
    $latmap_parts[] = '<span class="ts-block ' . $cls . '" title="[' . $r['latency'] . ' ms] ' . $r['ts'] . '">' . $char . '</span> ';
  }
  $latmap_html = implode('', $latmap_parts);
}

// Favicon
$dot_color = match($last_status) {
  'down'     => '#ff4757',
  'degraded' => '#f5a623',
  'ok'       => '#00e5a0',
  default    => '#8291aa',
};
if (!$is_current) $dot_color = '#8291aa';
$favicon_svg = 'data:image/svg+xml,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32"><circle cx="16" cy="16" r="14" fill="' . $dot_color . '" stroke="#111418" stroke-width="2" /></svg>');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="author" content="Nicolas Devenet">
<meta name="generator" content="Connectivity v<?= APP_VERSION ?>">
<title>Connectivity of <?= $month_label ?></title>
<meta name="robots" content="noindex, nofollow, noarchive">
<link rel="icon" type="image/svg+xml" href="<?= $favicon_svg ?>">
<style>
  :root {
    --bg:       #0a0c0f;
    --surface:  #111418;
    --border:   #2a3040;
    --text:     #c8d0dc;
    --muted:    #8291aa;
    --ok:       #00e5a0;
    --ok-dim:   #00e5a022;
    --deg:      #f5a623;
    --deg-dim:  #f5a62322;
    --down:     #ff4757;
    --down-dim: #ff475722;
    --accent:   #4f8ef7;
    --mono:     ui-monospace, 'Cascadia Code', 'Fira Code', monospace;
    --sans:     system-ui, -apple-system, sans-serif;
  }

  *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
  body { background: var(--bg); color: var(--text); font-family: var(--mono); font-size: 13px; min-height: 100vh; }
  code { font-family: var(--mono); }
  a { color: var(--accent); text-decoration: none; }

  /* Header */
  header, .header-left, .header-right, .month-form, h1 { display: flex; align-items: center; }
  header { border-bottom: 1px solid var(--border); padding: 20px 32px; justify-content: space-between; gap: 16px; flex-wrap: wrap; }
  .header-left { gap: 16px; flex-wrap: wrap; }
  .header-right { gap: 14px; flex-wrap: wrap; }
  h1 { font-family: var(--sans); font-weight: 800; font-size: 18px; letter-spacing: -0.5px; color: #fff; gap: 10px; }
  .logo-dot { width: 10px; height: 10px; border-radius: 50%; background: var(--ok); box-shadow: 0 0 8px var(--ok); animation: pulse 2s infinite; flex-shrink: 0; }
  <?php if ($last_status === 'down'): ?>
  .logo-dot { background: var(--down); box-shadow: 0 0 8px var(--down); }
  <?php elseif ($last_status === 'degraded'): ?>
  .logo-dot { background: var(--deg); box-shadow: 0 0 8px var(--deg); }
  <?php elseif (!$is_current): ?>
  .logo-dot { background: var(--muted); box-shadow: none; animation: none; }
  <?php endif; ?>
  .logo-month { font-weight: normal; color: var(--muted); }
  @keyframes pulse { 0%,100%{opacity:1} 50%{opacity:.4} }
  .header-meta { color: var(--muted); font-size: 11px; }
  .month-form { gap: 6px; }
  select, .btn-go { background: var(--surface); color: var(--muted); border: 1px solid var(--border); border-radius: 5px; padding: 4px 8px; font-family: var(--mono); cursor: pointer; outline: none; }
  select { color: var(--text); }
  select:focus, .btn-go:hover { border-color: var(--accent); }
  .btn-go { padding: 4px 10px; }
  .btn-go:hover { color: var(--text); }

  .archive-banner { background: #1a1500; border-bottom: 1px solid var(--deg); color: var(--deg); font-size: 12px; padding: 8px 32px; text-transform: uppercase; }

  /* Layout */
  main { padding: 28px 32px; }
  section { margin-bottom: 24px; }
  section:last-of-type { margin-bottom: 0; }
  h2 { font-family: var(--sans); font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 2px; color: var(--muted); margin-bottom: 12px; display: flex; align-items: center; gap: 8px; }
  h2::after { content: ''; flex: 1; height: 1px; background: var(--border); }

  /* Panel */
  .panel { background: var(--surface); border: 1px solid var(--border); border-radius: 8px; }

  /* KPI cards */
  .kpi-row { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 12px; }
  .card { padding: 18px 20px; }
  .card dt { font-size: 10px; text-transform: uppercase; letter-spacing: 1.5px; color: var(--muted); margin-bottom: 8px; }
  .card-value { font-family: var(--sans); font-size: 28px; font-weight: 800; line-height: 1; color: #fff; }
  .card-value.ok { color: var(--ok); }
  .card-value.deg { color: var(--deg); }
  .card-value.down { color: var(--down); }
  .card dd { font-size: 10px; color: var(--muted); margin-top: 6px; line-height: 1.6; }

  /* Badge */
  .badge { display: inline-flex; align-items: center; justify-content: center; gap: 6px; padding: 4px 10px; border-radius: 4px; font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.8px; min-width: 90px; }
  .badge.ok { background: var(--ok-dim);   color: var(--ok);   border: 1px solid var(--ok); }
  .badge.degraded { background: var(--deg-dim);  color: var(--deg);  border: 1px solid var(--deg); }
  .badge.down { background: var(--down-dim); color: var(--down); border: 1px solid var(--down); }
  .badge::before { content: ''; width: 6px; height: 6px; border-radius: 50%; background: currentColor; flex-shrink: 0; }

  /* Availability + Latency */
  .timeline, .latmap { display: flex; gap: 1px; flex-wrap: wrap; padding: 20px 20px 6px; }
  .ts-block { display: inline-block; width: 8px; height: 8px; cursor: default; flex-shrink: 0; font-size: 0; line-height: 8px; overflow: hidden; transition: opacity .15s; }
  .ts-block.ok { background: var(--ok); opacity: .85; }
  .ts-block.degraded{ background: var(--deg); opacity: .85; }
  .ts-block.down { background: var(--down); opacity: 1; }
  .ts-block.unknown { background: var(--border); }
  .ts-block.lat-ok { background: var(--ok); opacity: .85; }
  .ts-block.lat-deg { background: var(--deg); opacity: .85; }
  .ts-block.lat-down { background: var(--down); opacity: 1; }
  .ts-block.lat-down-avail { background: transparent; border: 1px solid var(--down); opacity: .8; }
  .ts-block:hover { opacity: .5; }
  .strip-labels { display: flex; justify-content: space-between; align-items: center; padding: 4px 20px 14px; color: var(--muted); font-size: 10px; flex-wrap: wrap; gap: 4px; }
  .strip-legend { display: flex; gap: 12px; }
  .strip-legend .sym { font-size: 0; }
  .strip-legend .sym::after { font-size: 10px; margin-right: 4px; content: '■'; }
  /* Legends */
  .leg-ok { color: var(--ok); }
  .leg-deg { color: var(--deg); }
  .leg-down, .leg-no-avail { color: var(--down); }
  .leg-no-avail .sym::after { content: '□'; }

  /* Incidents */
  .outage-list { display: flex; flex-direction: column; gap: 8px; list-style: none; padding: 0; }
  .outage-item { border-left: 3px solid var(--down); border-radius: 6px; padding: 10px 16px; display: flex; align-items: center; gap: 14px; flex-wrap: wrap; }
  .outage-item.degraded { border-left-color: var(--deg); }
  .outage-date { font-size: 11px; color: var(--muted); white-space: nowrap; }
  .outage-duration { font-size: 11px; color: var(--text);  white-space: nowrap; min-width: 50px; }
  .outage-time { font-size: 11px; color: var(--muted); flex: 1; text-align: right; }
  .outage-time .arrow { margin: 0 4px; }
  .outage-none { font-size: 12px; color: var(--muted); padding: 16px; text-align: center; border-radius: 8px; }
  br.no-css-br { display: none; }

  /* Footer */
  hr { border: none; border-top: 1px solid var(--border); }
  footer { padding: 12px 32px; color: var(--muted); font-size: 10px; display: flex; justify-content: space-between; flex-wrap: wrap; gap: 8px; }
  footer a { color: var(--muted); text-decoration: underline; text-underline-offset: 3px; }
  footer a:hover { color: var(--text); }

  .no-data { text-align: center; padding: 60px 20px; color: var(--muted); }
  .no-data h2 { font-family: var(--sans); color: #fff; margin-bottom: 8px; }
</style>
</head>
<body>

<header>
  <div class="header-left">
    <h1>
      <span class="logo-dot" aria-hidden="true"></span>
      Connectivity
    </h1>
    <?php if (count($available_months) > 1): ?>
    <form class="month-form" method="get" action="">
      <select name="month" onchange="this.form.submit()">
        <?php foreach ($available_months as $ym): ?>
        <option value="<?= $ym ?>" <?= $ym === $selected_ym ? 'selected' : '' ?>><?= $ym ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="btn-go">Go</button>
    </form>
    <?php endif; ?>
  </div>
  <div class="header-right">
    <?php if ($last && $is_current): ?>
      <span class="badge <?= $last_status ?>"><?= strtoupper($last_status) ?></span>
      <span class="header-meta"><?= $last_ts ?></span>
    <?php endif; ?>
  </div>
</header>

<?php if (!$is_current): ?>
<div class="archive-banner" role="note">Archived data</div>
<?php endif; ?>

<main>

<?php if (!$all): ?>
  <div class="no-data">
    <h2>No data for <?= $month_label ?></h2>
    <p>File <code>logs/log_<?= $selected_ym ?>.csv</code> is empty or not found.<br>
    Run <code>check_connectivity.sh</code> at least once to generate data.</p>
  </div>
<?php else: ?>

  <section aria-labelledby="summary-title">
    <h2 id="summary-title"><?= $month_label ?></h2>
    <dl class="kpi-row">
      <div class="panel card">
        <dt>Uptime</dt>
        <dd><span class="card-value <?= $uptime_m >= 99 ? 'ok' : ($uptime_m >= 90 ? 'deg' : 'down') ?>"><?= $uptime_m ?>&nbsp;%</span></dd>
        <dd><?= $ok_m ?> / <?= $total_m ?></dd>
      </div>

      <div class="panel card">
        <dt>Incidents</dt>
        <dd><span class="card-value <?= $incidents_total > 0 ? 'down' : 'ok' ?>"><?= $incidents_total ?></span></dd>
        <dd><?= $incidents_down ?> outage<?= $incidents_down !== 1 ? 's' : '' ?> + <?= $incidents_degraded ?> degraded</dd>
      </div>

      <div class="panel card">
        <dt>Offline</dt>
        <?php $hl_style = $total_downtime_secs >= 3600 ? ' style="font-size:22px"' : ''; ?>
        <dd><span class="card-value <?= $total_downtime_secs > 0 ? 'down' : 'ok' ?>"<?= $hl_style ?>><?= format_duration($total_downtime_secs) ?></span></dd>
        <dd><?= $inc_dur_str !== '' ? $inc_dur_str : 'no incidents' ?></dd>
      </div>

      <div class="panel card">
        <dt>Latency</dt>
        <dd><span class="card-value"><?= $avg_lat_m ?><span style="font-size:20px"> ms</span></span></dd>
        <dd><?= $min_lat_m ?> ms &rarr; <?= $max_lat_m ?> ms</dd>
      </div>
    </dl>
  </section>

  <section aria-labelledby="availability-title">
    <h2 id="availability-title">Availability</h2>
    <div class="panel timeline-wrap">
      <div class="timeline" role="img" aria-label="Availability strip for <?= $month_label ?>"><?= $strip_html ?></div>
      <div class="strip-labels">
        <span><?= $strip_first ?></span>
        <div class="strip-legend" aria-hidden="true">
          <span class="leg-ok"><span class="sym">○</span> OK</span>
          <span class="leg-deg"><span class="sym">●</span> Degraded</span>
          <span class="leg-down"><span class="sym">■</span> Down</span>
        </div>
        <span><?= $strip_last ?></span>
      </div>
    </div>
  </section>

  <section aria-labelledby="incidents-title">
    <h2 id="incidents-title">Incidents</h2>
    <?php if (!$outages): ?>
      <p class="panel outage-none">No incidents detected</p>
    <?php else: ?>
      <ol class="outage-list" reversed>
        <?php foreach ($outages as $o):
          $day = substr($o['start'], 0, 10);
        ?>
        <li class="panel outage-item <?= $o['status'] === 'degraded' ? 'degraded' : '' ?>">
          <span class="badge <?= $o['status'] ?>"><?= $o['status'] ?></span>
          <span class="outage-date"><?= $day ?></span>
          <span class="outage-duration"><?= $o['end'] === 'Ongoing' ? 'Ongoing' : format_duration($o['secs']) ?></span><br class="no-css-br">
          <span class="outage-time"><?= $o['start'] ?><span class="arrow" aria-hidden="true"> → </span><?= $o['end'] ?></span>
        </li>
        <?php endforeach; ?>
      </ol>
    <?php endif; ?>
  </section>

  <section aria-labelledby="latmap-title">
    <h2 id="latmap-title">Latency</h2>
    <div class="panel timeline-wrap">
      <div class="latmap" role="img" aria-label="Latency map for <?= $month_label ?>"><?= $latmap_html ?></div>
      <div class="strip-labels">
        <span><?= $strip_first ?></span>
        <div class="strip-legend" aria-hidden="true">
          <span class="leg-ok"><span class="sym">○</span> &le; <?= LAT_OK ?> ms</span>
          <span class="leg-deg"><span class="sym">□</span> &le; <?= LAT_DEG ?> ms</span>
          <span class="leg-down"><span class="sym">●</span> &gt; <?= LAT_DEG ?> ms</span>
          <span class="leg-no-avail"><span class="sym">■</span> Down</span>
        </div>
        <span><?= $strip_last ?></span>
      </div>
    </div>
  </section>

<?php endif; ?>
</main>

<hr>
<footer>
  <span>Powered by <a href="https://github.com/Devenet/Connectivity">Connectivity</a> &amp; Nicolas Devenet</span>
  <span>v<?= APP_VERSION ?></span>
</footer>

<script>
  // Hide Go button
  document.querySelectorAll('.btn-go').forEach(b => b.style.display = 'none');
  // Auto refresh
  <?php if ($is_current): ?>setTimeout(()=>location.reload(),300000);<?php endif; ?>
</script>

<!-- Generated in <?php $start_end = microtime(true); $page_time = number_format(($start_end-$start_time)*1000, 2); echo $page_time; ?> ms. -->
</body>
</html>