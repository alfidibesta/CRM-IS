<?php
/**
 * EDLP exception register.
 *
 * Time-bound, approved deviations (USB, websites, cameras, cloud apps …).
 * Each exception carries an adjustable category, a validity period, the
 * detail behind the decision and the compensating control in force.
 */

$cats      = exception_categories($pdo);
$catNames  = exception_category_names($pdo);
$catIn     = (string) ($_GET['cat'] ?? '');
$stateIn   = (string) ($_GET['state'] ?? '');
$q         = trim((string) ($_GET['q'] ?? ''));

$where = [];
$args  = [];
if ($catIn !== '' && in_array($catIn, $catNames, true)) {
    $where[] = 'category = ?';
    $args[]  = $catIn;
}
switch ($stateIn) {
    case 'active':
        $where[] = "status = 'Active' AND (period_end IS NULL OR period_end > DATE_ADD(CURDATE(), INTERVAL 30 DAY))";
        break;
    case 'expiring':
        $where[] = "status = 'Active' AND period_end BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)";
        break;
    case 'expired':
        $where[] = "status <> 'Revoked' AND period_end < CURDATE()";
        break;
    case 'pending':
        $where[] = "status = 'Pending'";
        break;
    case 'revoked':
        $where[] = "status = 'Revoked'";
        break;
}
if ($q !== '') {
    $where[] = '(title LIKE ? OR code LIKE ? OR target LIKE ? OR detail LIKE ? OR owner LIKE ? OR ref_no LIKE ?)';
    array_push($args, "%$q%", "%$q%", "%$q%", "%$q%", "%$q%", "%$q%");
}

$st = $pdo->prepare('SELECT * FROM exceptions'
    . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
    . ' ORDER BY FIELD(status,\'Pending\',\'Active\',\'Revoked\'), period_end, code');
$st->execute($args);
$rows = $st->fetchAll();

// Only the four columns the counters below need; the register rows come from the filtered query above.
$all      = $pdo->query('SELECT status, period_end, category, risk_level FROM exceptions')->fetchAll();
$stateCnt = ['Active' => 0, 'Expiring' => 0, 'Expired' => 0, 'Pending approval' => 0, 'Revoked' => 0];
$catCnt   = [];
$riskCnt  = ['High' => 0, 'Medium' => 0, 'Low' => 0];
foreach ($all as $e) {
    $stateCnt[exception_state($e)[0]]++;
    $catCnt[$e['category']] = ($catCnt[$e['category']] ?? 0) + 1;
    $riskCnt[$e['risk_level']] = ($riskCnt[$e['risk_level']] ?? 0) + 1;
}

$canManage = can('exception.manage');

// Documents cited by the rows on this page, in one query rather than one per row.
$docLinks = sop_link_map($pdo, 'exception', array_column($rows, 'id'));
$sopHeads = sop_revision_head_ids($pdo);
$canCats   = can('exception.category');

function exc_url(array $over): string
{
    $base = [
        'page'  => 'exceptions',
        'cat'   => $_GET['cat'] ?? '',
        'state' => $_GET['state'] ?? '',
        'q'     => trim($_GET['q'] ?? ''),
    ];
    return '?' . http_build_query(array_merge($base, $over));
}
?>

<section class="grid grid--stats statbar">
  <article class="card stat stat--blue">
    <p class="stat__label">Exceptions on record</p>
    <p class="stat__value"><?= count($all) ?></p>
    <p class="stat__hint"><?= (int) $stateCnt['Active'] ?> active · <?= (int) $stateCnt['Pending approval'] ?> awaiting approval</p>
  </article>
  <article class="card stat stat--orange">
    <p class="stat__label">Expiring ≤ 30 days</p>
    <p class="stat__value"><?= (int) $stateCnt['Expiring'] ?></p>
    <p class="stat__hint">renew or close before the period ends</p>
  </article>
  <article class="card stat stat--red">
    <p class="stat__label">Expired</p>
    <p class="stat__value"><?= (int) $stateCnt['Expired'] ?></p>
    <p class="stat__hint">no longer valid — revoke or extend</p>
  </article>
  <article class="card stat stat--neutral">
    <p class="stat__label">High risk</p>
    <p class="stat__value"><?= (int) $riskCnt['High'] ?></p>
    <p class="stat__hint"><?= count($cats) ?> categories in use</p>
  </article>
</section>

<?php if ($canManage): ?>
<details class="panel panel--create" <?= isset($_GET['new']) ? 'open' : '' ?>>
  <summary class="btn btn--primary btn--summary btn--sm">+ Add EDLP exception</summary>
  <div class="modal-source" id="new-exception-form">
  <form class="card form" method="post" action="index.php">
    <?= csrf_field() ?>
    <?= once_field() ?>
    <input type="hidden" name="action" value="create_exception">
    <input type="hidden" name="back" value="exceptions">
    <div class="form__grid">
      <label class="field field--wide"><span>Exception title *</span>
        <input type="text" name="title" required maxlength="200" placeholder="e.g. USB for label printer firmware update">
      </label>
      <label class="field"><span>Category</span>
        <select name="category">
          <?php foreach ($cats as $c): ?>
            <option value="<?= e($c['name']) ?>" <?= $catIn === $c['name'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="field"><span>Risk level</span>
        <select name="risk_level">
          <option>High</option><option selected>Medium</option><option>Low</option>
        </select>
      </label>
      <label class="field field--wide"><span>Target <span class="muted">(USB serial, website, camera ID, device…)</span></span>
        <input type="text" name="target" maxlength="180" placeholder="USB-KNG-4GB-0117 · portal.example.com · CAM-27">
      </label>
      <label class="field"><span>Period start</span>
        <input type="date" name="period_start" value="<?= date('Y-m-d') ?>">
      </label>
      <label class="field"><span>Period end</span>
        <input type="date" name="period_end" value="<?= date('Y-m-d', strtotime('+90 days')) ?>">
      </label>
      <label class="field"><span>Status</span>
        <select name="status">
          <option>Active</option><option>Pending</option><option>Revoked</option>
        </select>
      </label>
      <label class="field"><span>Reference no.</span>
        <input type="text" name="ref_no" maxlength="40" placeholder="EDLP-2026-001">
      </label>
      <label class="field"><span>Owner</span>
        <input type="text" name="owner" maxlength="100" value="<?= e(current_user_name()) ?>">
      </label>
      <label class="field"><span>Approved by</span>
        <input type="text" name="approved_by" maxlength="100" placeholder="Security Manager">
      </label>
      <label class="field field--wide"><span>Detail</span>
        <textarea name="detail" rows="3" placeholder="What is excepted, where, and who holds it"></textarea>
      </label>
      <label class="field field--wide"><span>Business justification</span>
        <textarea name="justification" rows="2" placeholder="Why the standard control cannot be applied"></textarea>
      </label>
      <label class="field field--wide"><span>Compensating control</span>
        <input type="text" name="control" maxlength="255" placeholder="e.g. scanned on the AV station, read-only mount, monthly log review">
      </label>
    </div>
    <div class="form__actions">
      <button type="submit" class="btn btn--primary btn--sm">Add exception</button>
      <span class="muted">A period end inside 30 days shows as <b>Expiring</b>; past it the record reads <b>Expired</b>.</span>
    </div>
  </form>
  </div>
</details>
<?php endif; ?>

<div class="toolbar toolbar--filters">
  <form class="search" method="get" action="index.php">
    <input type="hidden" name="page" value="exceptions">
    <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search title, target, reference…">
    <button type="submit" class="btn btn--ghost">Search</button>
  </form>

  <details class="filters filters--pop">
    <summary>Filters</summary>
    <div class="filters__body">
    <div class="chips chips--filter">
      <span class="chips__label">Category</span>
      <a class="chip <?= $catIn === '' ? 'is-on' : '' ?>" href="<?= e(exc_url(['cat' => ''])) ?>">All <b><?= count($all) ?></b></a>
      <?php foreach ($cats as $c): ?>
        <a class="chip chip--<?= e($c['tone']) ?> <?= $catIn === $c['name'] ? 'is-on' : '' ?>"
           href="<?= e(exc_url(['cat' => $catIn === $c['name'] ? '' : $c['name']])) ?>">
          <?= e($c['name']) ?> <b><?= (int) ($catCnt[$c['name']] ?? 0) ?></b>
        </a>
      <?php endforeach; ?>
    </div>

    <div class="chips chips--filter">
      <span class="chips__label">State</span>
      <?php foreach (['active' => 'Active', 'expiring' => 'Expiring', 'expired' => 'Expired', 'pending' => 'Pending', 'revoked' => 'Revoked'] as $key => $label): ?>
        <a class="chip <?= $stateIn === $key ? 'is-on' : '' ?>" href="<?= e(exc_url(['state' => $stateIn === $key ? '' : $key])) ?>"><?= $label ?></a>
      <?php endforeach; ?>
    </div>
    </div>
  </details>

  <span class="countchip"><?= count($rows) ?> of <?= count($all) ?> shown</span>

  <?php if ($canManage): ?>
    <a class="btn btn--primary btn--sm" href="?page=exceptions&amp;new=1"
       data-modal-node="new-exception-form" data-modal-drawer data-modal-title="Add an EDLP exception">+ Add exception</a>
  <?php endif; ?>
</div>

<?php if ($catIn !== '' || $stateIn !== '' || $q !== ''): ?>
<p class="activefilters">
  <span class="activefilters__label">Showing</span>
  <?php if ($catIn !== ''): ?><a class="chip is-on" href="<?= e(exc_url(['cat' => ''])) ?>" title="Remove this filter">Category: <?= e($catIn) ?> <span aria-hidden="true">×</span></a><?php endif; ?>
  <?php if ($stateIn !== ''): ?><a class="chip is-on" href="<?= e(exc_url(['state' => ''])) ?>" title="Remove this filter">State: <?= e(ucfirst($stateIn)) ?> <span aria-hidden="true">×</span></a><?php endif; ?>
  <?php if ($q !== ''): ?><a class="chip is-on" href="<?= e(exc_url(['q' => ''])) ?>" title="Clear the search">Search: <?= e($q) ?> <span aria-hidden="true">×</span></a><?php endif; ?>
  <a class="link" href="?page=exceptions">Clear all</a>
</p>
<?php endif; ?>

<section class="card card--flush">
  <table class="table table--list">
    <caption class="sr-only">EDLP exception register</caption>
    <thead>
      <tr>
        <th class="num" scope="col">#</th>
        <th scope="col">Exception</th>
        <th class="col-secondary">Category</th>
        <th>Period</th>
        <th>State</th>
        <th class="col-secondary">Risk</th>
        <th class="col-secondary">Owner</th>
        <th></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($rows as $i => $e): ?>
      <?php
        [$stateLabel, $stateTone] = exception_state($e);
        $days = exception_days_left($e['period_end'] ?? null);
      ?>
      <tr id="exc-<?= (int) $e['id'] ?>" class="row <?= $stateLabel === 'Expired' ? 'row--overdue' : '' ?>">
        <td class="num"><?= $i + 1 ?></td>
        <td class="cell-issue">
          <div class="cell-issue__head">
            <span class="mono"><?= e($e['code']) ?></span>
            <span class="tag tag--blue"><?= e($e['source_system']) ?></span>
            <span class="strong"><?= e($e['title']) ?></span>
          </div>

          <?php if (trim((string) $e['target']) !== ''): ?>
            <span class="cell-issue__sub mono"><?= e($e['target']) ?></span>
          <?php endif; ?>

          <?php if (trim((string) $e['detail']) !== '' || trim((string) $e['justification']) !== '' || trim((string) $e['control']) !== ''
                    || !empty($e['renewed_at']) || !empty($e['control_verified_at'])
                    || !empty($docLinks[(int) $e['id']])): ?>
            <details class="detail detail--inline">
              <summary class="detail__more">Detail · justification · control</summary>
              <div class="detail__body">
                <dl class="kv">
                  <?php if (trim((string) $e['detail']) !== ''): ?>
                    <dt>Detail</dt><dd class="preline"><?= e($e['detail']) ?></dd>
                  <?php endif; ?>
                  <?php if (trim((string) $e['justification']) !== ''): ?>
                    <dt>Justification</dt><dd class="preline"><?= e($e['justification']) ?></dd>
                  <?php endif; ?>
                  <?php if (trim((string) $e['control']) !== ''): ?>
                    <dt>Compensating control</dt><dd class="preline"><?= e($e['control']) ?></dd>
                  <?php endif; ?>
                  <?php if (trim((string) $e['ref_no']) !== ''): ?>
                    <dt>Reference</dt><dd class="mono"><?= e($e['ref_no']) ?></dd>
                  <?php endif; ?>
                  <?php if (!empty($docLinks[(int) $e['id']])): ?>
                    <dt>Documents</dt>
                    <dd><?= sop_link_chips($docLinks[(int) $e['id']], $sopHeads) ?></dd>
                  <?php endif; ?>
                  <dt>Approved by</dt><dd><?= e($e['approved_by']) ?: '—' ?></dd>
                  <?php if (!empty($e['renewed_at'])): ?>
                    <dt>Renewed</dt>
                    <dd><?= fmt_date($e['renewed_at']) ?> · <?= e($e['renewed_by']) ?: '—' ?>
                      <?php if (trim((string) $e['renewal_note']) !== ''): ?>
                        <span class="muted">— <?= e($e['renewal_note']) ?></span>
                      <?php endif; ?>
                    </dd>
                  <?php endif; ?>
                  <?php if (!empty($e['control_verified_at'])): ?>
                    <dt>Control verified</dt>
                    <dd><?= fmt_date($e['control_verified_at']) ?> · <?= e($e['control_verified_by']) ?: '—' ?>
                      <?php if (trim((string) $e['control_verified_note']) !== ''): ?>
                        <span class="muted">— <?= e($e['control_verified_note']) ?></span>
                      <?php endif; ?>
                    </dd>
                  <?php endif; ?>
                  <dt>Recorded</dt><dd><?= fmt_date($e['created_at']) ?></dd>
                </dl>
              </div>
            </details>
          <?php endif; ?>
        </td>
        <td class="col-secondary"><span class="tag tag--<?= e(category_tone($pdo, (string) $e['category'])) ?>"><?= e($e['category']) ?></span></td>
        <td class="nowrap">
          <span class="period"><?= e(exception_period($e)) ?></span>
          <?php if ($days !== null): ?>
            <span class="muted period__days period__days--<?= $days < 0 ? 'red' : ($days <= 30 ? 'orange' : 'neutral') ?>">
              <?= $days < 0 ? abs($days) . ' days ago' : $days . ' days left' ?>
            </span>
          <?php endif; ?>
        </td>
        <td><?= badge($stateLabel, $stateTone) ?></td>
        <td class="col-secondary"><?= badge($e['risk_level'], severity_tone($e['risk_level'])) ?></td>
        <td class="nowrap col-secondary"><?= e($e['owner']) ?: '—' ?></td>
        <td class="right">
          <?php if ($canManage): ?>
            <?php $panel = '?page=exception_panel&what=exception&id=' . (int) $e['id']; ?>
            <a class="btn btn--ghost btn--xs" href="<?= e($panel) ?>"
               data-modal-url="<?= e($panel) ?>" data-modal-title="Edit <?= e($e['code']) ?>">Edit</a>
          <?php else: ?>
            <span class="muted">—</span>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?>
      <tr><td colspan="8" class="empty">No exceptions match this filter.</td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</section>

<p class="footnote"><?= count($rows) ?> of <?= count($all) ?> exception<?= count($all) === 1 ? '' : 's' ?> shown · periods are inclusive · state is derived from the period and the status</p>

<div class="grid grid--two">
  <!-- -------------------------------------------------------- categories -->
  <!-- Both panels stay one click away, but Detailed must not force them open:
       the category list is administration and the explainer is prose, not the
       second data layer of the register. -->
  <details class="card more">
    <summary>Exception categories <span class="more__hint"><?= count($cats) ?> · adjust or add</span></summary>
    <div class="more__body">
    <div class="table-wrap">
      <table class="table table--tight">
        <thead>
          <tr><th>Category</th><th class="center">In use</th><th>Order</th><th></th></tr>
        </thead>
        <tbody>
        <?php foreach ($cats as $c): ?>
          <tr>
            <td>
              <span class="chip-dot chip-dot--<?= e($c['tone']) ?>"></span>
              <span class="strong"><?= e($c['name']) ?></span>
            </td>
            <td class="center"><?= (int) ($catCnt[$c['name']] ?? 0) ?></td>
            <td class="mono muted"><?= (int) $c['sort'] ?></td>
            <td class="right">
              <?php if ($canCats): ?>
                <?php $panel = '?page=exception_panel&what=category&id=' . (int) $c['id']; ?>
                <a class="btn btn--ghost btn--xs" href="<?= e($panel) ?>"
                   data-modal-url="<?= e($panel) ?>" data-modal-title="Adjust <?= e($c['name']) ?>">Adjust</a>
              <?php else: ?>
                <span class="muted">—</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <?php if ($canCats): ?>
      <details class="panel panel--sub">
        <summary class="btn btn--ghost btn--summary btn--sm">+ Add category</summary>
        <form class="form form--sub" method="post" action="index.php">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="create_exception_category">
          <input type="hidden" name="back" value="exceptions">
          <div class="form__grid">
            <label class="field field--wide"><span>Name</span>
              <input type="text" name="name" required maxlength="60" placeholder="e.g. Printer / MFP, VPN, Mobile device">
            </label>
            <label class="field"><span>Accent</span>
              <select name="tone">
                <option value="neutral">Neutral</option>
                <option value="red">Red</option>
                <option value="blue">Blue</option>
                <option value="orange">Orange</option>
                <option value="green">Green</option>
              </select>
            </label>
          </div>
          <div class="form__actions">
            <button type="submit" class="btn btn--primary btn--sm">Add category</button>
          </div>
        </form>
      </details>
    <?php endif; ?>
    </div>
  </details>

  <!-- ------------------------------------------------------------- rules -->
  <details class="card more">
    <summary>How this register works <span class="more__hint">periods, renewals, controls</span></summary>
    <div class="more__body">
    <ul class="bullets">
      <li><b>Every deviation has a period.</b> Start and end dates are mandatory in practice: inside 30 days of the end the row reads <b>Expiring</b>, past the end it reads <b>Expired</b> until it is renewed or revoked.</li>
      <li><b>Extending is an approval, not a date edit.</b> The period end can only move through <b>Renew</b>, which is limited to managers and administrators and records the new end, the approver, the moment and the reason. The previous end date stays in the audit trail.</li>
      <li><b>The control is checked, not assumed.</b> A manager records the date, the note and their name when the compensating control is verified; the register shows the last verification beside the approval.</li>
      <li><b>Categories are adjustable.</b> USB storage, website access, cameras and cloud apps ship as defaults; add your own from the panel on the left. Renaming a category carries its exceptions with it.</li>
      <li><b>Detail is the audit trail.</b> The register keeps the target (serial number, domain or camera ID), who holds it, the business justification and the compensating control.</li>
      <li><b>Nothing is silent.</b> Records with an expired period or a missing approval stay visible in the list instead of disappearing — the point of the register is to see them.</li>
      <li><b>Authority:</b> Managers and analysts maintain exceptions; only administrators and managers adjust the category list.</li>
    </ul>

    <header class="card__head card__head--sub">
      <h3>Coverage by category</h3>
    </header>
    <ul class="bars">
      <?php foreach ($cats as $c): ?>
        <?php $n = (int) ($catCnt[$c['name']] ?? 0); ?>
        <li>
          <div class="bars__row">
            <span class="chip-dot chip-dot--<?= e($c['tone']) ?>"></span>
            <span class="bars__name"><?= e($c['name']) ?></span>
            <span class="bars__val"><?= $n ?> exception<?= $n === 1 ? '' : 's' ?></span>
          </div>
          <div class="bars__track">
            <span class="bars__fill bars__fill--<?= e($c['tone']) ?>" style="width: <?= count($all) ? max(3, round($n / count($all) * 100)) : 0 ?>%"></span>
          </div>
        </li>
      <?php endforeach; ?>
    </ul>
    </div>
  </details>
</div>
