<?php
/**
 * Security issue register: Physical / IT / Strain — with risk scores and
 * a link through to the full detail report.
 */

$cat = $_GET['cat'] ?? '';
$sev = $_GET['sev'] ?? '';
$stt = $_GET['st'] ?? '';
$q   = trim($_GET['q'] ?? '');
$tag = trim($_GET['tag'] ?? '');

/** A filter day, accepted only when it is a real YYYY-MM-DD date. */
function issue_day(string $v): string
{
    $v = trim($v);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) {
        return '';
    }
    return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $v : '';
}

// The dashboard's month columns and age bands link here, so the register can
// answer "what was reported between these two days" without an export.
$from = issue_day((string) ($_GET['from'] ?? ''));
$to   = issue_day((string) ($_GET['to'] ?? ''));
if ($from !== '' && $to !== '' && $from > $to) { [$from, $to] = [$to, $from]; }

// "open" is the dashboard headline (Open + In Progress); "unresolved" is every
// issue still on the register (Contained included). Both are whitelisted here,
// so a hand-edited query string cannot reach the SQL.
$state = in_array($_GET['state'] ?? '', ['open', 'unresolved'], true) ? (string) $_GET['state'] : '';

// Risk bands match risk_rating() in lib/report.php, applied to risk_score,
// which is stored as likelihood x impact.
$rating = in_array($_GET['rating'] ?? '', ['Low', 'Moderate', 'High', 'Critical'], true)
    ? (string) $_GET['rating'] : '';
$ratingBands = ['Low' => [1, 4], 'Moderate' => [5, 9], 'High' => [10, 15], 'Critical' => [16, 25]];

$where = [];
$args  = [];
if (in_array($cat, ['Physical Security', 'IT Security', 'Strain Security'], true)) { $where[] = 'category = ?'; $args[] = $cat; }
if (in_array($sev, ['Critical', 'High', 'Medium', 'Low'], true))                  { $where[] = 'severity = ?'; $args[] = $sev; }
if (in_array($stt, ['Open', 'In Progress', 'Contained', 'Resolved'], true))       { $where[] = 'status = ?';   $args[] = $stt; }
if ($q !== '') { $where[] = '(title LIKE ? OR code LIKE ? OR owner LIKE ? OR location LIKE ? OR department LIKE ? OR asset LIKE ? OR tags LIKE ?)'; array_push($args, "%$q%", "%$q%", "%$q%", "%$q%", "%$q%", "%$q%", "%$q%"); }
if ($tag !== '') { $where[] = 'tags LIKE ?'; $args[] = '%' . $tag . '%'; }
if ($from !== '') { $where[] = 'COALESCE(reported_at, DATE(created_at)) >= ?'; $args[] = $from; }
if ($to   !== '') { $where[] = 'COALESCE(reported_at, DATE(created_at)) <= ?'; $args[] = $to; }
if ($state === 'open')       { $where[] = "status IN ('Open','In Progress')"; }
if ($state === 'unresolved') { $where[] = "status <> 'Resolved'"; }
if ($rating !== '') {
    $where[] = 'risk_score BETWEEN ? AND ?';
    array_push($args, $ratingBands[$rating][0], $ratingBands[$rating][1]);
}
$join = $where ? ' WHERE ' . implode(' AND ', $where) : '';

// One page of the register at a time: at a few thousand issues the old
// unbounded SELECT * pulled every row into memory on each filter click.
$per    = LIST_PER_PAGE;
$pageNo = max(1, (int) ($_GET['p'] ?? 1));

$countSt = $pdo->prepare('SELECT COUNT(*) FROM issues' . $join);
$countSt->execute($args);
$total = (int) $countSt->fetchColumn();
$pages = max(1, (int) ceil($total / $per));
$pageNo = min($pageNo, $pages);
$offset = ($pageNo - 1) * $per;

$sql = 'SELECT id, code, title, category, severity, status, owner, location, department,
               due_at, reported_at, risk_score, likelihood, impact, tags
          FROM issues' . $join
     . " ORDER BY FIELD(severity,'Critical','High','Medium','Low'), reported_at DESC, id DESC"
     . ' LIMIT ' . $per . ' OFFSET ' . $offset;
$st = $pdo->prepare($sql);
$st->execute($args);
$rows = $st->fetchAll();

function issue_url(array $over): string
{
    global $from, $to, $state, $rating;
    $base = ['page' => 'issues', 'cat' => $_GET['cat'] ?? '', 'sev' => $_GET['sev'] ?? '', 'st' => $_GET['st'] ?? '', 'q' => trim($_GET['q'] ?? ''), 'tag' => $_GET['tag'] ?? '',
             'from' => $from, 'to' => $to, 'state' => $state, 'rating' => $rating,
             'p' => (string) max(1, (int) ($_GET['p'] ?? 1))];
    return '?' . http_build_query(array_merge($base, $over));
}

$catCounts = $pdo->query('SELECT category, COUNT(*) c FROM issues GROUP BY category')->fetchAll(PDO::FETCH_KEY_PAIR);
$sevCounts = $pdo->query("SELECT severity, COUNT(*) c FROM issues WHERE status <> 'Resolved' GROUP BY severity")->fetchAll(PDO::FETCH_KEY_PAIR);

$stats = [
    'open'     => (int) $pdo->query("SELECT COUNT(*) FROM issues WHERE status IN ('Open','In Progress')")->fetchColumn(),
    'critical' => (int) $pdo->query("SELECT COUNT(*) FROM issues WHERE severity='Critical' AND status <> 'Resolved'")->fetchColumn(),
    'overdue'  => (int) $pdo->query("SELECT COUNT(*) FROM issues WHERE due_at < CURDATE() AND status <> 'Resolved'")->fetchColumn(),
    'avgRisk'  => (int) round((float) $pdo->query('SELECT AVG(risk_score) FROM issues WHERE status <> "Resolved"')->fetchColumn()),
    'people'   => (int) $pdo->query('SELECT COUNT(*) FROM suspects')->fetchColumn(),
    'files'    => (int) $pdo->query('SELECT COUNT(*) FROM issue_files')->fetchColumn(),
];
$allTags   = known_tags($pdo);
$templates = $pdo->query('SELECT id, code, name, category FROM templates ORDER BY code')->fetchAll();
$canCreate = can('issue.create');
$canExport = can('issue.export');
?>

<section class="grid grid--stats statbar">
  <article class="card stat stat--red">
    <p class="stat__label">Open issues</p>
    <p class="stat__value"><?= $stats['open'] ?></p>
    <p class="stat__hint"><?= $stats['critical'] ?> critical unresolved</p>
  </article>
  <article class="card stat stat--orange">
    <p class="stat__label">Overdue</p>
    <p class="stat__value"><?= $stats['overdue'] ?></p>
    <p class="stat__hint">past target close date</p>
  </article>
  <article class="card stat stat--blue">
    <p class="stat__label">Average risk</p>
    <p class="stat__value"><?= $stats['avgRisk'] ?></p>
    <p class="stat__hint"><?= e(risk_rating($stats['avgRisk'])[0]) ?> · 5×5 scoring</p>
  </article>
  <article class="card stat stat--neutral">
    <p class="stat__label">Evidence on file</p>
    <p class="stat__value"><?= $stats['files'] ?></p>
    <p class="stat__hint"><?= $stats['people'] ?> person record(s)</p>
  </article>
</section>

<?php if ($canCreate): ?>
<details class="panel panel--create" <?= isset($_GET['new']) ? 'open' : '' ?>>
  <summary class="btn btn--primary btn--summary">+ Report new issue</summary>
  <div class="modal-source" id="new-issue-form">
  <form class="card form" method="post" action="index.php">
    <?= csrf_field() ?>
    <?= once_field() ?>
    <input type="hidden" name="action" value="create_issue">
    <input type="hidden" name="back" value="issues">
    <div class="form__grid">
      <label class="field field--wide">
        <span>Title</span>
        <input type="text" name="title" required maxlength="200" placeholder="e.g. Unlocked control cabinet in Line 2">
      </label>
      <label class="field"><span>Category</span>
        <select name="category">
          <option>Physical Security</option>
          <option>IT Security</option>
          <option>Strain Security</option>
        </select>
      </label>
      <label class="field"><span>Severity</span>
        <select name="severity">
          <option>Critical</option><option>High</option><option selected>Medium</option><option>Low</option>
        </select>
      </label>
      <label class="field"><span>Likelihood</span>
        <select name="likelihood">
          <?php for ($i = 1; $i <= 5; $i++): ?><option value="<?= $i ?>" <?= $i === 3 ? 'selected' : '' ?>><?= e(likelihood_label($i)) ?></option><?php endfor; ?>
        </select>
      </label>
      <label class="field"><span>Impact</span>
        <select name="impact">
          <?php for ($i = 1; $i <= 5; $i++): ?><option value="<?= $i ?>" <?= $i === 3 ? 'selected' : '' ?>><?= e(impact_label($i)) ?></option><?php endfor; ?>
        </select>
      </label>
      <label class="field field--wide"><span>Description</span>
        <textarea name="description" rows="3" placeholder="What happened, evidence, immediate action taken"></textarea>
      </label>
    </div>

    <details class="more more--inner">
      <summary>Owner, location and report form <span class="muted">(optional)</span></summary>
      <div class="more__body">
        <div class="form__grid">
          <label class="field"><span>Owner</span><input type="text" name="owner" maxlength="100" placeholder="Name"></label>
          <label class="field"><span>Location</span><input type="text" name="location" maxlength="120" placeholder="Plant / line / room"></label>
          <label class="field"><span>Department</span><input type="text" name="department" maxlength="100"></label>
          <label class="field"><span>Asset / system</span><input type="text" name="asset" maxlength="140"></label>
          <label class="field"><span>Reported by</span><input type="text" name="reported_by" maxlength="100" value="<?= e(current_user_name()) ?>"></label>
          <label class="field"><span>Reported</span><input type="date" name="reported_at" value="<?= date('Y-m-d') ?>"></label>
          <label class="field"><span>Due</span><input type="date" name="due_at"></label>
          <label class="field"><span>Tags <span class="muted">(max 6)</span></span>
            <input type="text" name="tags" maxlength="200" list="tag-suggest" placeholder="e.g. tailgating, gate">
          </label>
          <label class="field field--wide"><span>Report form template <span class="muted">(the report follows this form format)</span></span>
            <select name="report_template_id">
              <option value="">Built-in issue report</option>
              <?php foreach ($templates as $t): ?>
                <option value="<?= (int) $t['id'] ?>"><?= e($t['code']) ?> · <?= e($t['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label class="field field--wide"><span>Root cause</span>
            <textarea name="root_cause" rows="2"></textarea>
          </label>
        </div>
      </div>
    </details>
    <div class="form__actions">
      <button type="submit" class="btn btn--primary">Create issue</button>
      <span class="muted">Opens the full report page so you can add evidence and suspects.</span>
    </div>
  </form>
  <datalist id="tag-suggest">
    <?php foreach ($allTags as $t): ?><option value="<?= e($t) ?>" label="#<?= e($t) ?>"></option><?php endforeach; ?>
  </datalist>
  </div>
</details>
<?php endif; ?>

<div class="toolbar toolbar--filters">
  <form class="search" method="get" action="index.php">
    <input type="hidden" name="page" value="issues">
    <?php foreach (['cat' => $cat, 'sev' => $sev, 'st' => $stt, 'tag' => $tag, 'from' => $from, 'to' => $to, 'state' => $state, 'rating' => $rating] as $k => $v): ?>
      <?php if ($v !== ''): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endif; ?>
    <?php endforeach; ?>
    <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search code, title, owner, asset…">
    <button type="submit" class="btn btn--ghost">Search</button>
  </form>

  <details class="filters filters--pop">
    <summary>Filters</summary>
    <div class="filters__body">
    <div class="chips chips--filter">
      <span class="chips__label">Category</span>
      <a class="chip <?= !$cat ? 'is-on' : '' ?>" href="<?= e(issue_url(['cat' => ''])) ?>">All <b><?= (int) array_sum($catCounts) ?></b></a>
      <?php foreach (['Physical Security', 'IT Security', 'Strain Security'] as $c): ?>
        <a class="chip chip--<?= scope_tone($c) ?> <?= $cat === $c ? 'is-on' : '' ?>" href="<?= e(issue_url(['cat' => $cat === $c ? '' : $c])) ?>">
          <?= e($c) ?> <b><?= (int) ($catCounts[$c] ?? 0) ?></b>
        </a>
      <?php endforeach; ?>
    </div>

    <div class="chips chips--filter">
      <span class="chips__label">Severity</span>
      <?php foreach (['Critical', 'High', 'Medium', 'Low'] as $s): ?>
        <a class="chip <?= $sev === $s ? 'is-on' : '' ?>" href="<?= e(issue_url(['sev' => $sev === $s ? '' : $s])) ?>">
          <?= $s ?> <b><?= (int) ($sevCounts[$s] ?? 0) ?></b>
        </a>
      <?php endforeach; ?>
    </div>

    <div class="chips chips--filter">
      <span class="chips__label">Status</span>
      <?php foreach (['Open', 'In Progress', 'Contained', 'Resolved'] as $s): ?>
        <a class="chip chip--<?= status_tone($s) ?> <?= $stt === $s ? 'is-on' : '' ?>" href="<?= e(issue_url(['st' => $stt === $s ? '' : $s])) ?>"><?= $s ?></a>
      <?php endforeach; ?>
    </div>

    <form class="daterange" method="get" action="index.php">
      <input type="hidden" name="page" value="issues">
      <?php foreach (['cat' => $cat, 'sev' => $sev, 'st' => $stt, 'tag' => $tag, 'q' => $q, 'state' => $state, 'rating' => $rating] as $k => $v): ?>
        <?php if ($v !== ''): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endif; ?>
      <?php endforeach; ?>
      <label class="field"><span>Reported from</span><input type="date" name="from" value="<?= e($from) ?>"></label>
      <label class="field"><span>Reported to</span><input type="date" name="to" value="<?= e($to) ?>"></label>
      <button class="btn btn--ghost btn--sm" type="submit">Apply dates</button>
      <?php if ($from !== '' || $to !== ''): ?>
        <a class="link" href="<?= e(issue_url(['from' => '', 'to' => ''])) ?>">Clear dates</a>
      <?php endif; ?>
    </form>

    <?php if ($allTags): ?>
    <div class="chips chips--filter">
      <span class="chips__label">Tags</span>
      <?php foreach (array_slice($allTags, 0, 8) as $t): ?>
        <?php $on = mb_strtolower($tag) === mb_strtolower($t); ?>
        <a class="chip <?= $on ? 'is-on' : '' ?>" href="<?= e(issue_url(['tag' => $on ? '' : $t])) ?>">#<?= e($t) ?></a>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    </div>
  </details>

  <span class="countchip"><?= number_format($total) ?> issue<?= $total === 1 ? '' : 's' ?> match</span>

  <?php if ($canCreate): ?>
    <a class="btn btn--primary btn--sm" href="?page=issues&amp;new=1"
       data-modal-node="new-issue-form" data-modal-drawer data-modal-title="Report a new issue">+ Report new issue</a>
  <?php endif; ?>
</div>

<?php $stateLabel = $state === 'open' ? 'Open + In Progress' : ($state === 'unresolved' ? 'Unresolved' : ''); ?>
<?php if ($cat !== '' || $sev !== '' || $stt !== '' || $tag !== '' || $q !== '' || $from !== '' || $to !== '' || $stateLabel !== '' || $rating !== ''): ?>
<p class="activefilters">
  <span class="activefilters__label">Showing</span>
  <?php foreach ([['cat', 'Category', $cat], ['sev', 'Severity', $sev], ['st', 'Status', $stt], ['state', 'Only', $stateLabel], ['rating', 'Risk', $rating], ['from', 'Reported from', $from], ['to', 'Reported to', $to]] as [$key, $label, $value]): ?>
    <?php if ($value === '') continue; ?>
    <a class="chip is-on" href="<?= e(issue_url([$key => ''])) ?>" title="Remove this filter"><?= e($label) ?>: <?= e($value) ?> <span aria-hidden="true">×</span></a>
  <?php endforeach; ?>
  <?php if ($tag !== ''): ?>
    <a class="chip is-on" href="<?= e(issue_url(['tag' => ''])) ?>" title="Remove this filter">Tag: #<?= e($tag) ?> <span aria-hidden="true">×</span></a>
  <?php endif; ?>
  <?php if ($q !== ''): ?>
    <a class="chip is-on" href="<?= e(issue_url(['q' => ''])) ?>" title="Clear the search">Search: <?= e($q) ?> <span aria-hidden="true">×</span></a>
  <?php endif; ?>
  <a class="link" href="?page=issues">Clear all</a>
</p>
<?php endif; ?>

<section class="card card--flush">
  <table class="table table--list">
    <caption class="sr-only">Security issue register</caption>
    <thead>
      <tr>
        <th class="num col-phone" scope="col">#</th>
        <th scope="col">Issue</th>
        <th class="col-secondary">Category</th>
        <th>Severity</th>
        <th class="center col-phone">Risk</th>
        <th>Status</th>
        <th class="col-secondary">Owner</th>
        <th class="col-secondary">Reported</th>
        <th class="col-phone">Due</th>
        <th></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($rows as $i => $r): ?>
      <?php
        $score = (int) $r['risk_score'];
        $overdue = $r['due_at'] && $r['due_at'] < date('Y-m-d') && $r['status'] !== 'Resolved';
      ?>
      <tr class="row <?= $overdue ? 'row--overdue' : '' ?>">
        <td class="num col-phone"><?= $offset + $i + 1 ?></td>
        <td class="cell-issue">
          <a class="cell-issue__link" href="?page=issue&amp;id=<?= (int) $r['id'] ?>">
            <span class="mono"><?= e($r['code']) ?></span>
            <span class="strong"><?= e($r['title']) ?></span>
          </a>
          <span class="cell-issue__sub">
            <?= e($r['location']) ?: '—' ?> · <?= e($r['department']) ?: '—' ?> · owner <?= e($r['owner']) ?: '—' ?>
          </span>
          <?php if (trim((string) $r['tags']) !== ''): ?>
            <span class="cell-issue__tags hide-simple"><?= tag_chips($r['tags'], $tag) ?></span>
          <?php endif; ?>
        </td>
        <td class="col-secondary"><span class="tag tag--<?= scope_tone($r['category']) ?>"><?= e($r['category']) ?></span></td>
        <td><?= badge($r['severity'], severity_tone($r['severity'])) ?></td>
        <td class="center col-phone"><span class="riskscore riskscore--sm riskscore--<?= risk_tone($score) ?>" title="<?= $r['likelihood'] ?> × <?= $r['impact'] ?>"><?= $score ?></span></td>
        <td>
          <?php if (can('issue.update')): ?>
            <form class="inline-form" method="post" action="index.php">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="set_issue_status">
              <input type="hidden" name="back" value="issues">
              <?= back_qs_field() ?>
              <input type="hidden" name="issue_id" value="<?= (int) $r['id'] ?>">
              <select name="status" data-autosubmit aria-label="Status for <?= e($r['code']) ?>">
                <?php foreach (['Open', 'In Progress', 'Contained', 'Resolved'] as $s): ?>
                  <option value="<?= $s ?>" <?= $r['status'] === $s ? 'selected' : '' ?>><?= $s ?></option>
                <?php endforeach; ?>
              </select>
            </form>
          <?php else: ?>
            <?= badge($r['status'], status_tone($r['status'])) ?>
          <?php endif; ?>
        </td>
        <td class="nowrap col-secondary"><?= e($r['owner']) ?: '—' ?></td>
        <td class="nowrap col-secondary"><?= fmt_date($r['reported_at']) ?></td>
        <td class="nowrap col-phone <?= $overdue ? 'text-red' : '' ?>"><?= fmt_date($r['due_at']) ?><?= $overdue ? ' ⚠' : '' ?></td>
        <td class="right">
          <a class="btn btn--ghost btn--xs" href="?page=issue&amp;id=<?= (int) $r['id'] ?>">Report</a>
          <?php if (can('issue.export')): ?>
            <a class="btn btn--ghost btn--xs" href="?page=issue_doc&amp;id=<?= (int) $r['id'] ?>" title="Download Word report">.docx</a>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?>
      <tr><td colspan="10" class="empty">No issues match this filter.</td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</section>

<?php if ($pages > 1): ?>
<nav class="pager" aria-label="Issue register pages">
  <span class="muted">
    Page <?= $pageNo ?> of <?= $pages ?> · <?= number_format($total) ?> issue<?= $total === 1 ? '' : 's' ?>
    · showing <?= $offset + 1 ?>–<?= $offset + count($rows) ?>
  </span>
  <?php if ($pageNo > 1): ?>
    <a class="btn btn--ghost btn--xs" href="<?= e(issue_url(['p' => $pageNo - 1])) ?>">← Previous</a>
  <?php endif; ?>
  <?php if ($pageNo < $pages): ?>
    <a class="btn btn--ghost btn--xs" href="<?= e(issue_url(['p' => $pageNo + 1])) ?>">Next →</a>
  <?php endif; ?>
</nav>
<?php endif; ?>

<p class="footnote"><?= count($rows) ?> of <?= number_format($total) ?> issue<?= $total === 1 ? '' : 's' ?> on this page · click a title for the full report · changing the status select saves immediately</p>
