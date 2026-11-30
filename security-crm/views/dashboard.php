<?php
/** Dashboard: posture at a glance, risk distribution, activity and templates. */

// One round trip for every headline number instead of twelve.
$agg = $pdo->query("SELECT
    (SELECT COUNT(*) FROM sops WHERE status = 'Active') AS sops_active,
    (SELECT COUNT(*) FROM sops WHERE status = 'In Review') AS sops_review,
    (SELECT COUNT(*) FROM sops WHERE status <> 'Obsolete'
        AND review_at IS NOT NULL AND review_at < CURDATE()) AS sops_overdue,
    (SELECT COUNT(*) FROM issues WHERE status IN ('Open','In Progress')) AS issues_open,
    (SELECT COUNT(*) FROM issues WHERE severity = 'Critical' AND status <> 'Resolved') AS issues_critical,
    (SELECT COUNT(*) FROM issues WHERE due_at < CURDATE() AND status <> 'Resolved') AS issues_overdue,
    (SELECT COUNT(*) FROM issue_files) AS files,
    (SELECT COUNT(*) FROM suspects) AS people,
    (SELECT COUNT(*) FROM templates) AS templates,
    (SELECT COUNT(*) FROM users WHERE active = 1) AS users,
    (SELECT COUNT(*) FROM exceptions WHERE status = 'Active') AS exc_active,
    (SELECT COUNT(*) FROM exceptions WHERE status = 'Active'
        AND period_end BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)) AS exc_soon")->fetch() ?: [];

$statSops       = (int) ($agg['sops_active'] ?? 0);
$statReview     = (int) ($agg['sops_review'] ?? 0);
$statReviewOver = (int) ($agg['sops_overdue'] ?? 0);
$statOpen       = (int) ($agg['issues_open'] ?? 0);
$statCrit       = (int) ($agg['issues_critical'] ?? 0);
$statOver       = (int) ($agg['issues_overdue'] ?? 0);
$statFiles      = (int) ($agg['files'] ?? 0);
$statPeople     = (int) ($agg['people'] ?? 0);
$statTpl        = (int) ($agg['templates'] ?? 0);
$statUsers      = (int) ($agg['users'] ?? 0);
$excActive      = (int) ($agg['exc_active'] ?? 0);
$excSoon        = (int) ($agg['exc_soon'] ?? 0);
$excList    = $pdo->query("SELECT id, code, title, category, target, period_end, owner, status
                              FROM exceptions WHERE status <> 'Revoked'
                             ORDER BY period_end ASC LIMIT 5")->fetchAll();

$byCategory = $pdo->query("SELECT category,
        SUM(status <> 'Resolved') AS open,
        SUM(severity = 'Critical' AND status <> 'Resolved') AS critical
    FROM issues GROUP BY category ORDER BY FIELD(category,'Physical Security','IT Security','Strain Security')")->fetchAll();

$byStatus = $pdo->query("SELECT status, COUNT(*) c FROM issues GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);

$byRating = ['Low' => 0, 'Moderate' => 0, 'High' => 0, 'Critical' => 0];
$heat = $pdo->query('SELECT likelihood, impact, COUNT(*) c FROM issues WHERE status <> "Resolved" GROUP BY likelihood, impact')->fetchAll();
foreach ($heat as $h) {
    $byRating[risk_rating((int) $h['likelihood'] * (int) $h['impact'])[0]] += (int) $h['c'];
}

// Each bar below is a share of the same population it counts: every unresolved
// issue for the category list, every open issue for the rating split.
$catOpen  = array_sum(array_map(static fn(array $r): int => (int) $r['open'], $byCategory));
$riskOpen = array_sum($byRating);

// A review date that has passed is a finding, not a schedule item: the list
// below shows both, oldest first, so a lapsed policy cannot hide behind the
// ones that are still coming up.
$overdueReviews = $pdo->query("SELECT code, title, review_at, owner FROM sops
    WHERE status <> 'Obsolete' AND review_at IS NOT NULL AND review_at < CURDATE()
    ORDER BY review_at ASC LIMIT 5")->fetchAll();

$upcoming = $pdo->query("SELECT code, title, review_at, owner FROM sops
    WHERE status <> 'Obsolete' AND review_at IS NOT NULL AND review_at >= CURDATE()
    ORDER BY review_at ASC LIMIT 5")->fetchAll();

$recent = $pdo->query("SELECT id, code, title, category, severity, status, owner, due_at, risk_score FROM issues
    ORDER BY reported_at DESC, id DESC LIMIT 6")->fetchAll();

$feed = $pdo->query('SELECT e.message, e.actor, e.kind, e.created_at, i.code, i.id AS issue_id
    FROM issue_events e JOIN issues i ON i.id = e.issue_id
    ORDER BY e.created_at DESC, e.id DESC LIMIT 6')->fetchAll();

$tplTop = $pdo->query('SELECT id, code, name, category FROM templates ORDER BY downloads DESC, code LIMIT 6')->fetchAll();

$load = $pdo->query('SELECT column_key, COUNT(*) c FROM tasks GROUP BY column_key')->fetchAll(PDO::FETCH_KEY_PAIR);
$totalTasks = array_sum($load) ?: 1;

$ratingTone = ['Low' => 'green', 'Moderate' => 'blue', 'High' => 'orange', 'Critical' => 'red'];

/* Trend and effectiveness (ISO 27001 clause 9.3): a snapshot says what is open
   today, not whether the plant is improving. Six calendar months, opened from
   the report date and closed from the day the issue was set to Resolved. */
$months = [];
for ($i = 5; $i >= 0; $i--) {
    $key = date('Y-m', strtotime("first day of -$i months"));
    $months[$key] = ['label' => date('M', strtotime($key . '-01')), 'in' => 0, 'out' => 0];
}
$since = array_key_first($months) . '-01';

$openedRows = $pdo->prepare("SELECT DATE_FORMAT(COALESCE(reported_at, DATE(created_at)), '%Y-%m') ym, COUNT(*) c
                              FROM issues WHERE COALESCE(reported_at, DATE(created_at)) >= ? GROUP BY ym");
$openedRows->execute([$since]);
foreach ($openedRows->fetchAll(PDO::FETCH_KEY_PAIR) as $ym => $c) {
    if (isset($months[$ym])) $months[$ym]['in'] = (int) $c;
}

$closedRows = $pdo->prepare("SELECT DATE_FORMAT(closed_at, '%Y-%m') ym, COUNT(*) c
                              FROM issues WHERE closed_at >= ? GROUP BY ym");
$closedRows->execute([$since]);
foreach ($closedRows->fetchAll(PDO::FETCH_KEY_PAIR) as $ym => $c) {
    if (isset($months[$ym])) $months[$ym]['out'] = (int) $c;
}

$openedTotal = array_sum(array_column($months, 'in'));
$closedTotal = array_sum(array_column($months, 'out'));
$trendMax    = max(1, ...array_column($months, 'in'), ...array_column($months, 'out'));

$mttrSt = $pdo->prepare('SELECT COUNT(*) n, AVG(DATEDIFF(closed_at, COALESCE(reported_at, DATE(created_at)))) d
                           FROM issues
                          WHERE closed_at >= ? AND closed_at >= COALESCE(reported_at, DATE(created_at))');
$mttrSt->execute([$since]);
$mttrRow  = $mttrSt->fetch() ?: ['n' => 0, 'd' => null];
$mttrDays = $mttrRow['d'] !== null ? round((float) $mttrRow['d'], 1) : null;

$ageRow = $pdo->query("SELECT
        SUM(DATEDIFF(CURDATE(), COALESCE(reported_at, DATE(created_at))) <= 7) AS b1,
        SUM(DATEDIFF(CURDATE(), COALESCE(reported_at, DATE(created_at))) BETWEEN 8 AND 30) AS b2,
        SUM(DATEDIFF(CURDATE(), COALESCE(reported_at, DATE(created_at))) BETWEEN 31 AND 90) AS b3,
        SUM(DATEDIFF(CURDATE(), COALESCE(reported_at, DATE(created_at))) > 90) AS b4
      FROM issues WHERE status <> 'Resolved'")->fetch() ?: [];
$ageBuckets = [
    ['0–7 days',   (int) ($ageRow['b1'] ?? 0), 'green'],
    ['8–30 days',  (int) ($ageRow['b2'] ?? 0), 'blue'],
    ['31–90 days', (int) ($ageRow['b3'] ?? 0), 'orange'],
    ['over 90 days', (int) ($ageRow['b4'] ?? 0), 'red'],
];
$ageTotal = array_sum(array_column($ageBuckets, 1));

// Bands map onto the register's reported-date filter, so each bar lands on the
// rows it counted. A band with no lower bound (over 90 days) sends only `to`.
$ageRanges = [
    '0–7 days'     => ['from' => date('Y-m-d', strtotime('-7 days')),  'to' => ''],
    '8–30 days'    => ['from' => date('Y-m-d', strtotime('-30 days')), 'to' => date('Y-m-d', strtotime('-8 days'))],
    '31–90 days'   => ['from' => date('Y-m-d', strtotime('-90 days')), 'to' => date('Y-m-d', strtotime('-31 days'))],
    'over 90 days' => ['from' => '', 'to' => date('Y-m-d', strtotime('-91 days'))],
];
?>

<section class="grid grid--stats statbar">
  <a class="card stat stat--blue stat--link" href="?page=sop&amp;status=Active"
     title="Open the library filtered to Active documents">
    <p class="stat__label">Active documents</p>
    <p class="stat__value"><?= $statSops ?></p>
    <p class="stat__hint"><?= $statReview ?> in review<?= $statReviewOver ? ' · ' . $statReviewOver . ' overdue for review' : '' ?></p>
  </a>
  <a class="card stat stat--red stat--link" href="?page=issues&amp;state=open"
     title="Open the register filtered to Open and In Progress issues">
    <p class="stat__label">Open issues</p>
    <p class="stat__value"><?= $statOpen ?></p>
    <p class="stat__hint"><?= $statCrit ?> critical · <?= $statOver ?> overdue</p>
  </a>
  <article class="card stat stat--orange">
    <p class="stat__label">Tasks in flight</p>
    <p class="stat__value"><?= (int) ($load['in_progress'] ?? 0) ?></p>
    <p class="stat__hint"><?= (int) ($load['review'] ?? 0) ?> awaiting review</p>
  </article>
  <article class="card stat stat--orange">
    <p class="stat__label">EDLP exceptions</p>
    <p class="stat__value"><?= $excActive ?></p>
    <p class="stat__hint"><?= $excSoon ?> expiring ≤ 30 days</p>
  </article>
</section>

<details class="more" data-more>
  <summary>More numbers <span class="more__hint">board, evidence, templates, accounts</span></summary>
  <div class="more__body">
    <section class="grid grid--stats">
      <article class="card stat stat--neutral">
        <p class="stat__label">Board completion</p>
        <p class="stat__value"><?= (int) round(((int) ($load['done'] ?? 0)) / $totalTasks * 100) ?>%</p>
        <p class="stat__hint"><?= (int) ($load['done'] ?? 0) ?> of <?= $totalTasks ?> tasks done</p>
      </article>
      <article class="card stat stat--red">
        <p class="stat__label">Evidence on file</p>
        <p class="stat__value"><?= $statFiles ?></p>
        <p class="stat__hint"><?= $statPeople ?> person record(s)</p>
      </article>
      <article class="card stat stat--blue">
        <p class="stat__label">Form templates</p>
        <p class="stat__value"><?= $statTpl ?></p>
        <p class="stat__hint">NDA, agreements, forms</p>
      </article>
      <article class="card stat stat--orange">
        <p class="stat__label">Accounts</p>
        <p class="stat__value"><?= $statUsers ?></p>
        <p class="stat__hint">signed in as <?= e(role_label(current_user()['role'] ?? '')) ?></p>
      </article>
      <article class="card stat stat--neutral">
        <p class="stat__label">Board columns</p>
        <p class="stat__value"><?= count($load) ?></p>
        <p class="stat__hint">backlog → done</p>
      </article>
    </section>
  </div>
</details>

<section class="grid grid--two grid--start">
  <article class="card">
    <header class="card__head">
      <h2>Issues by category</h2>
      <a class="link" href="?page=issues">Open list</a>
    </header>
    <ul class="bars">
      <?php foreach ($byCategory as $row): ?>
        <?php $pct = $catOpen ? (int) round((int) $row['open'] / $catOpen * 100) : 0; ?>
        <li>
          <a class="bars__link" href="?page=issues&amp;cat=<?= urlencode($row['category']) ?>&amp;state=unresolved"
             title="Open the register filtered to unresolved <?= e($row['category']) ?> issues">
            <div class="bars__row">
              <span class="chip-dot chip-dot--<?= scope_tone($row['category']) ?>"></span>
              <span class="bars__name"><?= e($row['category']) ?></span>
              <span class="bars__val"><?= (int) $row['open'] ?> open<?= $catOpen ? ' · ' . $pct . '%' : '' ?><?= $row['critical'] ? ' · ' . (int) $row['critical'] . ' critical' : '' ?></span>
            </div>
            <div class="bars__track"><span class="bars__fill bars__fill--<?= scope_tone($row['category']) ?>" style="width: <?= $pct ?>%"></span></div>
          </a>
        </li>
      <?php endforeach; ?>
    </ul>

    <details class="more more--inner" data-more>
      <summary>Status and risk split</summary>
      <div class="more__body">
        <div class="chips">
          <?php foreach (['Open', 'In Progress', 'Contained', 'Resolved'] as $s): ?>
            <a class="chip chip--<?= status_tone($s) ?>" href="?page=issues&amp;st=<?= urlencode($s) ?>"
               title="Open the register filtered to <?= e($s) ?> issues"><?= e($s) ?> <b><?= (int) ($byStatus[$s] ?? 0) ?></b></a>
          <?php endforeach; ?>
        </div>

        <header class="card__head card__head--sub">
          <h3>Risk ratings</h3>
          <span class="muted">open issues</span>
        </header>
        <ul class="ratinglist">
          <?php foreach ($byRating as $name => $n): ?>
            <?php $rpct = $riskOpen ? (int) round($n / $riskOpen * 100) : 0; ?>
            <li>
              <a class="ratinglist__link" href="?page=issues&amp;state=unresolved&amp;rating=<?= urlencode($name) ?>"
                 title="Open the register filtered to unresolved <?= e($name) ?> risk issues">
                <span class="ratinglist__dot ratinglist__dot--<?= $ratingTone[$name] ?>"></span>
                <span class="ratinglist__name"><?= e($name) ?></span>
                <span class="ratinglist__bar"><span class="bars__fill bars__fill--<?= $ratingTone[$name] ?>" style="width: <?= $rpct ?>%"></span></span>
                <span class="ratinglist__n"><?= $n ?><?= $riskOpen ? ' · ' . $rpct . '%' : '' ?></span>
              </a>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>
    </details>
  </article>

  <article class="card">
    <header class="card__head">
      <h2>Latest activity</h2>
      <span class="muted">across all reports</span>
    </header>
    <ul class="feed">
      <?php foreach ($feed as $f): ?>
        <li class="feed__item feed__item--<?= e($f['kind']) ?>">
          <span class="feed__dot"></span>
          <div>
            <a class="feed__text" href="?page=issue&amp;id=<?= (int) $f['issue_id'] ?>">
              <b><?= e($f['code']) ?></b> — <?= e($f['message']) ?>
            </a>
            <p class="feed__meta"><?= e($f['actor']) ?> · <?= date('d M Y · H:i', strtotime((string) $f['created_at'])) ?></p>
          </div>
        </li>
      <?php endforeach; ?>
      <?php if (!$feed): ?><li class="feed__item"><p class="muted">No activity yet.</p></li><?php endif; ?>
    </ul>

    <details class="more more--inner" data-more <?= $overdueReviews ? 'open' : '' ?>>
      <summary>Document reviews <span class="more__hint"><?= $statReviewOver ?> overdue · <?= count($upcoming) ?> coming up</span></summary>
      <div class="more__body">
        <div class="table-wrap">
          <table class="table table--tight">
            <caption class="sr-only">Documents past their review date, oldest first</caption>
            <thead>
              <tr><th>Overdue</th><th></th><th>Was due</th></tr>
            </thead>
            <tbody>
            <?php foreach ($overdueReviews as $u): ?>
              <?php $late = (int) floor((strtotime(date('Y-m-d')) - strtotime((string) $u['review_at'])) / 86400); ?>
              <tr>
                <td class="mono"><?= e($u['code']) ?></td>
                <td><?= e($u['title']) ?><span class="muted"> · <?= e($u['owner']) ?></span></td>
                <td class="nowrap">
                  <?= badge($late . ' day' . ($late === 1 ? '' : 's') . ' late', 'red') ?>
                  <span class="muted"><?= fmt_date($u['review_at']) ?></span>
                </td>
              </tr>
            <?php endforeach; ?>
            <?php if (!$overdueReviews): ?>
              <tr><td colspan="3" class="muted">No document is past its review date.</td></tr>
            <?php endif; ?>
            </tbody>
          </table>
        </div>
        <?php if ($statReviewOver > count($overdueReviews)): ?>
          <p class="footnote">The <?= count($overdueReviews) ?> oldest are listed; <?= $statReviewOver ?> documents are past their review date in total.</p>
        <?php endif; ?>

        <header class="card__head card__head--sub">
          <h3>Coming up</h3>
          <span class="muted">review dates ahead</span>
        </header>
        <div class="table-wrap">
          <table class="table table--tight">
            <tbody>
            <?php foreach ($upcoming as $u): ?>
              <tr>
                <td class="mono"><?= e($u['code']) ?></td>
                <td><?= e($u['title']) ?><span class="muted"> · <?= e($u['owner']) ?></span></td>
                <td class="nowrap"><?= fmt_date($u['review_at']) ?></td>
              </tr>
            <?php endforeach; ?>
            <?php if (!$upcoming): ?>
              <tr><td class="muted">Nothing scheduled.</td></tr>
            <?php endif; ?>
            </tbody>
          </table>
        </div>
        <p class="footnote"><a class="link" href="?page=sop">Open the document library</a></p>
      </div>
    </details>
  </article>
</section>

<section class="grid grid--two grid--start">
  <article class="card">
    <header class="card__head">
      <h2>Opened vs closed</h2>
      <span class="muted">last 6 months · numbers are opened / closed</span>
    </header>
    <?php if ($openedTotal + $closedTotal === 0): ?>
      <p class="muted">No issue was opened or closed in the last six months.</p>
    <?php else: ?>
            <div class="trend__chart">
        <?php foreach ($months as $ym => $m): ?>
          <?php
            $hIn  = (int) round($m['in'] / $trendMax * 100);
            $hOut = (int) round($m['out'] / $trendMax * 100);
            $mFrom = $ym . '-01';
            $mTo   = date('Y-m-t', strtotime($mFrom));
          ?>
          <a class="trend__col" href="?page=issues&amp;from=<?= $mFrom ?>&amp;to=<?= $mTo ?>"
             title="<?= e($m['label']) ?>: <?= $m['in'] ?> opened, <?= $m['out'] ?> closed"
             aria-label="<?= e($m['label']) ?>: <?= $m['in'] ?> opened, <?= $m['out'] ?> closed — open the issues reported that month">
            <span class="trend__nums" aria-hidden="true">
              <span class="trend__num trend__num--in"><?= $m['in'] ?></span>
              <span class="trend__num trend__num--out"><?= $m['out'] ?></span>
            </span>
            <div class="trend__bars">
              <span class="trend__bar trend__bar--in<?= $m['in'] ? '' : ' trend__bar--zero' ?>" style="height: <?= $hIn ?>%"></span>
              <span class="trend__bar trend__bar--out<?= $m['out'] ? '' : ' trend__bar--zero' ?>" style="height: <?= $hOut ?>%"></span>
            </div>
            <span class="trend__month"><?= e($m['label']) ?></span>
          </a>
        <?php endforeach; ?>
      </div>
      <p class="trend__legend">
        <span class="trend__key trend__key--in">Opened <b><?= $openedTotal ?></b></span>
        <span class="trend__key trend__key--out">Closed <b><?= $closedTotal ?></b></span>
      </p>
    <?php endif; ?>
    <p class="trend__foot">Mean time to resolve
      <b><?= $mttrDays !== null ? e(number_format($mttrDays, 1)) . ' days' : '—' ?></b>
      <?= $mttrRow['n'] ? '· ' . (int) $mttrRow['n'] . ' closed in the window' : '· nothing closed in the window yet' ?>.
    </p>
  </article>

  <article class="card">
    <header class="card__head">
      <h2>Age of unresolved issues</h2>
      <span class="muted"><?= $ageTotal ?> not yet resolved</span>
    </header>
    <ul class="bars">
      <?php foreach ($ageBuckets as [$label, $n, $tone]): ?>
        <?php
          $apct  = $ageTotal ? (int) round($n / $ageTotal * 100) : 0;
          $range = ['page' => 'issues', 'state' => 'unresolved'];
          if ($ageRanges[$label]['from'] !== '') $range['from'] = $ageRanges[$label]['from'];
          if ($ageRanges[$label]['to'] !== '') $range['to'] = $ageRanges[$label]['to'];
        ?>
        <li>
          <a class="bars__link" href="?<?= e(http_build_query($range)) ?>"
             title="Open the unresolved issues reported <?= e($label) ?> ago">
            <div class="bars__row">
              <span class="bars__name"><?= e($label) ?></span>
              <span class="bars__val"><?= $n ?><?= $ageTotal ? ' · ' . $apct . '%' : '' ?></span>
            </div>
            <div class="bars__track"><span class="bars__fill bars__fill--<?= $tone ?>" style="width: <?= $apct ?>%"></span></div>
          </a>
        </li>
      <?php endforeach; ?>
    </ul>
    <p class="footnote">Measured from the reported date. Only Resolved stops the clock, so Contained work ages here too.</p>
  </article>
</section>

<section class="card">
  <header class="card__head">
    <h2>Recently reported</h2>
    <a class="link" href="?page=issues">View all issues</a>
  </header>
  <div class="table-wrap">
  <table class="table">
    <thead>
      <tr><th>#</th><th>Issue</th><th class="col-secondary">Category</th><th>Severity</th><th class="center">Risk</th><th>Status</th><th class="col-secondary">Owner</th><th>Due</th><th></th></tr>
    </thead>
    <tbody>
    <?php foreach ($recent as $r): ?>
      <?php $score = (int) $r['risk_score']; ?>
      <tr>
        <td class="mono"><?= e($r['code']) ?></td>
        <td class="cell-title">
          <a class="strong link" href="?page=issue&amp;id=<?= (int) $r['id'] ?>"><?= e($r['title']) ?></a>
        </td>
        <td class="col-secondary"><span class="tag tag--<?= scope_tone($r['category']) ?>"><?= e($r['category']) ?></span></td>
        <td><?= badge($r['severity'], severity_tone($r['severity'])) ?></td>
        <td class="center"><span class="riskscore riskscore--sm riskscore--<?= risk_tone($score) ?>"><?= $score ?></span></td>
        <td><?= badge($r['status'], status_tone($r['status'])) ?></td>
        <td class="col-secondary"><?= e($r['owner']) ?></td>
        <td class="nowrap"><?= fmt_date($r['due_at']) ?></td>
        <td class="right"><a class="btn btn--ghost btn--xs" href="?page=issue&amp;id=<?= (int) $r['id'] ?>">Report</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</section>

<?php
$auditRecent = can('page.audit')
    ? $pdo->query('SELECT id, created_at, actor, role, action, entity, entity_id, label
                     FROM audit_log ORDER BY id DESC LIMIT 6')->fetchAll()
    : [];
?>
<?php if ($auditRecent): ?>
<details class="more" data-more>
  <summary>Recent audit entries <span class="more__hint"><?= count($auditRecent) ?> · open the trail</span></summary>
  <div class="more__body">
  <div class="table-wrap">
  <table class="table table--tight">
    <thead>
      <tr><th>When</th><th>Actor</th><th>Event</th><th>Record</th></tr>
    </thead>
    <tbody>
    <?php foreach ($auditRecent as $a): ?>
      <?php $ats = strtotime((string) $a['created_at']); ?>
      <tr>
        <td class="nowrap mono"><?= $ats ? date('d M H:i', $ats) : '—' ?></td>
        <td class="nowrap"><?= e($a['actor']) ?><span class="muted"> · <?= e(role_label((string) $a['role'])) ?></span></td>
        <td><?= badge(audit_action_label((string) $a['action']), audit_action_tone((string) $a['action'])) ?></td>
        <td><?= e($a['label']) ?: '<span class="muted">—</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <p class="footnote"><a class="link" href="?page=audit">Open the full audit trail</a></p>
  </div>
</details>
<?php endif; ?>

<?php if (can('page.exceptions') && $excList): ?>
<details class="more" data-more>
  <summary>EDLP exceptions expiring <span class="more__hint"><?= count($excList) ?> nearest to the period end</span></summary>
  <div class="more__body">
  <div class="table-wrap">
  <table class="table table--tight">
    <thead>
      <tr><th>Exception</th><th>Category</th><th>Period</th><th>State</th><th>Owner</th></tr>
    </thead>
    <tbody>
    <?php foreach ($excList as $e): ?>
      <?php
        [$stateLabel, $stateTone] = exception_state($e);
        $days = exception_days_left($e['period_end'] ?? null);
      ?>
      <tr>
        <td>
          <span class="mono muted"><?= e($e['code']) ?></span>
          <span class="strong"><?= e($e['title']) ?></span>
          <?php if (trim((string) $e['target']) !== ''): ?>
            <span class="muted"> · <?= e($e['target']) ?></span>
          <?php endif; ?>
        </td>
        <td><span class="tag tag--<?= e(category_tone($pdo, (string) $e['category'])) ?>"><?= e($e['category']) ?></span></td>
        <td class="nowrap">
          <?= e(exception_period($e)) ?>
          <?php if ($days !== null): ?>
            <span class="muted">· <?= $days < 0 ? abs($days) . 'd ago' : $days . 'd left' ?></span>
          <?php endif; ?>
        </td>
        <td><?= badge($stateLabel, $stateTone) ?></td>
        <td class="nowrap"><?= e($e['owner']) ?: '—' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <p class="footnote"><a class="link" href="?page=exceptions">Open the EDLP register</a></p>
  </div>
</details>
<?php endif; ?>

<?php if (can('page.templates') && $tplTop): ?>
<details class="more" data-more>
  <summary>Form templates <span class="more__hint"><?= count($tplTop) ?> most downloaded</span></summary>
  <div class="more__body">
    <div class="quickgrid">
      <?php foreach ($tplTop as $t): ?>
        <a class="quickcard" href="?page=doc&amp;id=<?= (int) $t['id'] ?>">
          <span class="quickcard__code mono"><?= e($t['code']) ?></span>
          <span class="quickcard__name"><?= e($t['name']) ?></span>
          <span class="muted"><?= e($t['category']) ?> · download .docx</span>
        </a>
      <?php endforeach; ?>
    </div>
    <p class="footnote"><a class="link" href="?page=templates">Open the template library</a></p>
  </div>
</details>
<?php endif; ?>
