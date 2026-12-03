<?php
/**
 * "Find Eligible Schemes" for one beneficiary (specification section 20).
 *
 * @var array $beneficiary, $matches, $summary, $profile, $outstanding
 * @var array $appliedState
 * @var JanKavach\Libraries\EligibilityEngine $engine
 * @var string|null $lastMatched
 * @var bool $assessmentComplete
 * @var bool $openAlreadyAppliedModal
 */
$pageSubtitle = $beneficiary['name'] . ' (' . $beneficiary['beneficiary_code'] . ')';

$positive = array_values(array_filter($matches, fn($m) => $m['eligibility_status'] !== 'Not Eligible'));
$negative = array_values(array_filter($matches, fn($m) => $m['eligibility_status'] === 'Not Eligible'));
$appliedState = $appliedState ?? ['eligible_schemes' => [], 'selected_scheme_ids' => [], 'locked_scheme_ids' => [], 'survey_completed' => false, 'already_applied_count' => 0];
$openAlreadyAppliedModal = $openAlreadyAppliedModal ?? false;

ob_start(); ?>
    <a href="<?= e(url('/beneficiaries/' . (int)$beneficiary['id'])) ?>" class="btn btn-sm btn-outline-secondary">
        <i class="bi bi-arrow-left me-1"></i>Profile
    </a>
    <?php if (!empty($appliedState['eligible_schemes'])): ?>
        <button type="button" class="btn btn-sm btn-outline-info" id="alreadyAppliedHeaderBtn" data-bs-toggle="modal" data-bs-target="#alreadyAppliedModal">
            <i class="bi bi-check2-all me-1"></i>Already Applied
            <span class="badge bg-info text-dark ms-1<?= (int)$appliedState['already_applied_count'] > 0 ? '' : ' d-none' ?>"
                  id="alreadyAppliedHeaderBadge"><?= (int)$appliedState['already_applied_count'] ?></span>
        </button>
    <?php endif; ?>
    <form method="post" action="<?= e(url('/beneficiaries/' . (int)$beneficiary['id'] . '/matching')) ?>"
          class="d-inline" data-guard>
        <?= csrf_field() ?>
        <button type="submit" class="btn btn-sm btn-primary">
            <i class="bi bi-arrow-repeat me-1"></i><?= $lastMatched ? 'Re-run Matching' : 'Run Matching' ?>
        </button>
    </form>
<?php $pageActions = ob_get_clean();

require VIEW_PATH . '/partials/page-head.php'; ?>

<?php if (!$assessmentComplete): ?>
    <div class="alert alert-warning d-flex gap-2 align-items-start">
        <i class="bi bi-exclamation-triangle mt-1"></i>
        <div>
            <strong>The socio-economic assessment is not complete.</strong>
            Matching still runs, but most conditions will come back as &ldquo;not yet recorded&rdquo;, which keeps
            schemes at <em>Needs Verification</em> instead of grading them properly.
            <?php if (can('beneficiary.assess')): ?>
                <a href="<?= e(url('/beneficiaries/' . (int)$beneficiary['id'] . '/assessment')) ?>" class="alert-link">
                    Complete the assessment
                </a> for a reliable result.
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<div id="alreadyAppliedAlertHost"></div>

<!-- Summary tiles -->
<div class="jk-kpi-grid" id="matchingKpiGrid">
    <?php
    $eligibleHint = null;
    if (!empty($summary['already_applied'])) {
        $eligibleHint = num($summary['already_applied']) . ' already applied · ' . num($summary['actionable_eligible'] ?? 0) . ' pending';
    }
    $tiles = [
        ['value' => num($summary['Eligible'] ?? 0),             'label' => 'Eligible',             'icon' => 'bi-check-circle',      'color' => '#198754', 'soft' => '#e6f4ec', 'hint' => $eligibleHint],
        ['value' => num($summary['Potentially Eligible'] ?? 0), 'label' => 'Potentially Eligible', 'icon' => 'bi-question-circle',   'color' => '#f59e0b', 'soft' => '#fdf3e0'],
        ['value' => num($summary['Needs Verification'] ?? 0),   'label' => 'Needs Verification',   'icon' => 'bi-search',            'color' => '#0dcaf0', 'soft' => '#e3f8fd'],
        ['value' => num($summary['Not Eligible'] ?? 0),         'label' => 'Not Eligible',         'icon' => 'bi-x-circle',          'color' => '#6c757d', 'soft' => '#eef0f2'],
        ['value' => num($summary['missing_documents'] ?? 0),    'label' => 'Documents Missing',    'icon' => 'bi-folder-x',          'color' => '#dc3545', 'soft' => '#fdecec'],
    ];
    foreach ($tiles as $tile) {
        extract(['kpiValue' => $tile['value'], 'kpiLabel' => $tile['label'], 'kpiIcon' => $tile['icon'],
                 'kpiColor' => $tile['color'], 'kpiSoft' => $tile['soft'], 'kpiUrl' => null, 'kpiHint' => $tile['hint'] ?? null]);
        include VIEW_PATH . '/partials/kpi.php';
    }
    ?>
</div>

<div class="row g-3">
<div class="col-xl-8">
    <div class="jk-card">
        <div class="jk-card__head">
            <h3 class="jk-card__title"><i class="bi bi-check2-square"></i>Potentially Eligible Schemes</h3>
            <?php if ($lastMatched): ?>
                <span class="text-muted small">Last matched <?= time_ago($lastMatched) ?></span>
            <?php endif; ?>
        </div>
        <div class="jk-card__body jk-card__body--flush">
            <?php if (empty($positive)): ?>
                <div class="jk-empty">
                    <i class="bi bi-search"></i>
                    <h5><?= $lastMatched ? 'No applicable schemes found' : 'Matching has not been run yet' ?></h5>
                    <p>
                        <?= $lastMatched
                            ? 'Nothing in the current catalogue applies to this profile. Completing more of the assessment, or adding schemes for this State, may change that.'
                            : 'Run matching to compare this beneficiary against every scheme available in their State.' ?>
                    </p>
                    <form method="post" action="<?= e(url('/beneficiaries/' . (int)$beneficiary['id'] . '/matching')) ?>">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-sm btn-primary">
                            <i class="bi bi-arrow-repeat me-1"></i>Run matching now
                        </button>
                    </form>
                </div>
            <?php else: ?>
                <div class="jk-table-wrap">
                    <table class="jk-table">
                        <thead>
                            <tr>
                                <th style="min-width:230px">Scheme</th>
                                <th style="width:140px">Match %</th>
                                <th>Eligibility</th>
                                <th style="min-width:170px">Missing Documents</th>
                                <th class="no-print" style="width:120px">Action</th>
                            </tr>
                        </thead>
                        <tbody id="positiveMatchesBody">
                            <?php foreach ($positive as $match): ?>
                                <?php
                                $missing = json_list($match['missing_documents']);
                                $variant = eligibility_variant($match['eligibility_status']);
                                $isAlreadyAppliedRow = ($match['followup_status'] ?? null) === 'Complete'
                                    && trim((string)($match['followup_notes'] ?? '')) === \JanKavach\Services\mobile_api\MobileFollowupService::ALREADY_APPLIED_NOTES;
                                $isGenuineCompleteRow = ($match['followup_status'] ?? null) === 'Complete' && !$isAlreadyAppliedRow;
                                $applyUrl = can('application.create')
                                    ? url('/applications/create?beneficiary_id=' . (int)$beneficiary['id'] . '&scheme_id=' . (int)$match['scheme_id'])
                                    : '';
                                ?>
                                <tr data-scheme-id="<?= (int)$match['scheme_id'] ?>"
                                    data-eligibility-status="<?= e($match['eligibility_status']) ?>"
                                    data-has-application="<?= !empty($match['application_id']) ? '1' : '0' ?>"
                                    data-is-locked="<?= $isGenuineCompleteRow ? '1' : '0' ?>"
                                    data-apply-url="<?= e($applyUrl) ?>">
                                    <td>
                                        <?php if (!empty($match['member_id'])): ?>
                                            <div><span class="badge bg-primary-subtle text-primary border border-primary-subtle mb-1" style="font-size:.7rem"><i class="bi bi-person-fill me-1"></i>Child: <?= e($match['member_name'] ?: ('#' . $match['member_id'])) ?></span></div>
                                        <?php else: ?>
                                            <div><span class="badge bg-light text-muted border mb-1" style="font-size:.7rem"><i class="bi bi-people me-1"></i>Household Scheme</span></div>
                                        <?php endif; ?>
                                        <a href="<?= e(url('/schemes/' . (int)$match['scheme_id'])) ?>" class="fw-semibold">
                                            <?= e($match['short_name'] ?: str_limit($match['scheme_name'], 46)) ?>
                                        </a>
                                        <div class="text-muted tiny">
                                            <?php if (!empty($match['theme_name'])): ?>
                                                <span class="jk-theme-dot" style="background:<?= e($match['theme_color'] ?: '#6c757d') ?>"></span>
                                                <?= e($match['theme_name']) ?> &middot;
                                            <?php endif; ?>
                                            <?= e($match['scheme_level']) ?>
                                            <?php if (!empty($match['priority_rank'])): ?>
                                                &middot; Priority <?= (int)$match['priority_rank'] ?>
                                            <?php endif; ?>
                                        </div>
                                        <?php if (!empty($match['reason_text'])): ?>
                                            <div class="text-muted small mt-1" style="font-size:.76rem">
                                                <?= e(str_limit($match['reason_text'], 155)) ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <span class="jk-match-pct text-<?= e($variant) ?>">
                                                <?= (int)$match['match_percent'] ?>%
                                            </span>
                                        </div>
                                        <div class="jk-match-bar mt-1">
                                            <span style="width:<?= (float)$match['match_percent'] ?>%;background:var(--bs-<?= e($variant) ?>)"></span>
                                        </div>
                                        <div class="text-subtle tiny mt-1">
                                            <?= (int)$match['rules_passed'] ?>/<?= (int)$match['rules_total'] ?> conditions met
                                            <?php if ((int)$match['rules_unknown'] > 0): ?>
                                                &middot; <?= (int)$match['rules_unknown'] ?> unknown
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td class="jk-match-eligibility-cell">
                                        <?= badge($match['eligibility_status'], $variant) ?>
                                        <div class="mt-1 jk-row-followup-badge<?= ($isAlreadyAppliedRow || $isGenuineCompleteRow) ? '' : ' d-none' ?>">
                                            <?php if ($isAlreadyAppliedRow): ?>
                                                <span class="badge bg-info-subtle text-info border border-info-subtle" style="font-size:.68rem">
                                                    <i class="bi bi-check2-all me-1"></i>Already Applied
                                                </span>
                                            <?php elseif ($isGenuineCompleteRow): ?>
                                                <span class="badge bg-success-subtle text-success border border-success-subtle" style="font-size:.68rem">
                                                    <i class="bi bi-award me-1"></i>Benefit Received
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td>
                                        <?php if (empty($missing)): ?>
                                            <span class="badge bg-success-subtle text-success">
                                                <i class="bi bi-check2 me-1"></i>None
                                            </span>
                                        <?php else: ?>
                                            <?php
                                            $resPending = false;
                                            $docPending = false;
                                            foreach ($missing as $dName) {
                                                if (stripos($dName, 'address') !== false || stripos($dName, 'domicile') !== false || stripos($dName, 'residence') !== false) {
                                                    $resPending = true;
                                                } else {
                                                    $docPending = true;
                                                }
                                            }
                                            ?>
                                            <div class="mb-1 d-flex flex-wrap gap-1">
                                                <?php if ($resPending): ?>
                                                    <span class="badge bg-warning-subtle text-dark border border-warning-subtle" style="font-size:.65rem">
                                                        <i class="bi bi-geo-alt me-1"></i>Residence Verification Pending
                                                    </span>
                                                <?php endif; ?>
                                                <?php if ($docPending): ?>
                                                    <span class="badge bg-danger-subtle text-danger border border-danger-subtle" style="font-size:.65rem">
                                                        <i class="bi bi-file-earmark-x me-1"></i>Document Verification Pending
                                                    </span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="d-flex flex-wrap gap-1">
                                                <?php foreach (array_slice($missing, 0, 3) as $document): ?>
                                                    <span class="jk-chip text-danger" style="font-size:.7rem">
                                                        <?= e($document) ?>
                                                    </span>
                                                <?php endforeach; ?>
                                                <?php if (count($missing) > 3): ?>
                                                    <span class="jk-chip" style="font-size:.7rem"
                                                          data-bs-toggle="tooltip" title="<?= e(implode(', ', array_slice($missing, 3))) ?>">
                                                        +<?= count($missing) - 3 ?> more
                                                    </span>
                                                <?php endif; ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="no-print jk-match-action-cell">
                                        <div class="d-flex flex-column gap-1">
                                            <a href="<?= e(url('/beneficiaries/' . (int)$beneficiary['id'] . '/matching/' . (int)$match['scheme_id'] . '/explain')) ?>"
                                               class="btn btn-sm btn-outline-secondary">
                                                <i class="bi bi-question-circle me-1"></i>Why?
                                            </a>
                                            <div class="jk-row-secondary-action">
                                                <?php if (!empty($match['application_id'])): ?>
                                                    <a href="<?= e(url('/applications/' . (int)$match['application_id'])) ?>"
                                                       class="btn btn-sm btn-outline-primary w-100">Track</a>
                                                <?php elseif ($isAlreadyAppliedRow): ?>
                                                    <button type="button" class="btn btn-sm btn-outline-info w-100"
                                                            data-bs-toggle="modal" data-bs-target="#alreadyAppliedModal">
                                                        Already Applied
                                                    </button>
                                                <?php elseif ($isGenuineCompleteRow): ?>
                                                    <span class="badge bg-success-subtle text-success py-1 d-inline-block w-100 text-center">Completed</span>
                                                <?php elseif (can('application.create')): ?>
                                                    <a href="<?= e($applyUrl) ?>"
                                                       class="btn btn-sm btn-primary w-100">Apply</a>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!empty($negative)): ?>
        <div class="jk-card">
            <div class="jk-card__head">
                <h3 class="jk-card__title"><i class="bi bi-x-circle"></i>Schemes That Do Not Apply</h3>
                <button class="btn btn-sm btn-outline-secondary" type="button"
                        data-bs-toggle="collapse" data-bs-target="#notEligibleList">
                    Show <?= count($negative) ?>
                </button>
            </div>
            <div class="collapse" id="notEligibleList">
                <div class="jk-card__body jk-card__body--flush">
                    <div class="jk-table-wrap">
                        <table class="jk-table jk-table--compact">
                            <thead><tr><th>Scheme</th><th>Why not</th><th class="no-print"></th></tr></thead>
                            <tbody>
                                <?php foreach ($negative as $match): ?>
                                    <tr>
                                        <td>
                                            <a href="<?= e(url('/schemes/' . (int)$match['scheme_id'])) ?>">
                                                <?= e($match['short_name'] ?: str_limit($match['scheme_name'], 40)) ?>
                                            </a>
                                        </td>
                                        <td class="text-muted small"><?= e(str_limit($match['reason_text'] ?? '', 190)) ?></td>
                                        <td class="no-print text-end">
                                            <a href="<?= e(url('/beneficiaries/' . (int)$beneficiary['id'] . '/matching/' . (int)$match['scheme_id'] . '/explain')) ?>"
                                               class="btn btn-sm btn-link p-0">Details</a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>

<!-- Side: the profile the engine used -->
<div class="col-xl-4">
    <?php if (!empty($outstanding)): ?>
        <div class="jk-card">
            <div class="jk-card__head">
                <h3 class="jk-card__title"><i class="bi bi-folder-x"></i>Documents To Collect</h3>
                <?php if (can('beneficiary.document')): ?>
                    <a href="<?= e(url('/beneficiaries/' . (int)$beneficiary['id'] . '/documents')) ?>" class="small">Upload</a>
                <?php endif; ?>
            </div>
            <div class="jk-card__body jk-card__body--flush">
                <div class="list-group list-group-flush">
                    <?php foreach ($outstanding as $document): ?>
                        <div class="list-group-item py-2">
                            <div class="fw-semibold" style="font-size:.84rem"><?= e($document['name']) ?></div>
                            <div class="text-muted tiny">Needed for: <?= e(str_limit($document['required_by'], 70)) ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <div class="jk-card">
        <div class="jk-card__head">
            <h3 class="jk-card__title"><i class="bi bi-person-lines-fill"></i>Profile Used for Matching</h3>
        </div>
        <div class="jk-card__body">
            <?php if (empty($profile)): ?>
                <p class="text-muted mb-0 small">
                    No profile attributes are recorded, so nothing can be matched.
                    Complete the assessment first.
                </p>
            <?php else: ?>
                <p class="text-muted small">
                    These are the values the engine compared against each scheme's conditions.
                </p>
                <?php foreach ($profile as $group => $items): ?>
                    <h4 class="h6 text-primary border-bottom pb-1 mb-2 mt-3" style="font-size:.78rem">
                        <?= e($group) ?>
                    </h4>
                    <div class="jk-dl">
                        <?php foreach ($items as $item): ?>
                            <div class="jk-dl__row">
                                <div class="jk-dl__key"><?= e($item['label']) ?></div>
                                <div class="jk-dl__val"><?= e($item['value']) ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <?php if (can('beneficiary.assess')): ?>
            <div class="jk-card__foot">
                <a href="<?= e(url('/beneficiaries/' . (int)$beneficiary['id'] . '/assessment')) ?>"
                   class="btn btn-sm btn-outline-primary w-100">
                    <i class="bi bi-pencil me-1"></i>Update the assessment
                </a>
            </div>
        <?php endif; ?>
    </div>
</div>
</div>

<!-- Already Applied Schemes Modal -->
<div class="modal fade" id="alreadyAppliedModal" tabindex="-1" aria-labelledby="alreadyAppliedModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <form method="post"
              action="<?= e(url('/beneficiaries/' . (int)$beneficiary['id'] . '/matching/already-applied')) ?>"
              id="alreadyAppliedForm"
              class="modal-content"
              style="max-height:90vh;display:flex;flex-direction:column;overflow:hidden;">
            <?= csrf_field() ?>
            <div class="modal-header flex-shrink-0">
                <div>
                    <h5 class="modal-title" id="alreadyAppliedModalLabel">
                        <i class="bi bi-check2-all text-primary me-2"></i>Already Applied Schemes
                    </h5>
                    <div class="text-muted small mt-1">
                        <strong><?= e($beneficiary['name']) ?></strong>
                        &middot; <code><?= e($beneficiary['beneficiary_code']) ?></code>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <div class="modal-body d-flex flex-column p-3" style="flex:1 1 auto;min-height:0;overflow:hidden;">
                <p class="text-muted small mb-2 flex-shrink-0">
                    Select any <strong>100% Eligible</strong> schemes that this beneficiary has already applied for prior to enrollment.
                    Selected schemes are marked as completed on follow-up and excluded from pending follow-up lists.
                    Unchecking a previously selected scheme returns it to pending follow-up.
                </p>

                <div class="alert alert-danger py-2 px-3 small mb-2 flex-shrink-0 d-none"
                     id="alreadyAppliedModalError" role="alert"></div>

                <div class="d-flex justify-content-between align-items-center mb-2 px-1 flex-shrink-0">
                    <span class="small fw-semibold text-secondary">
                        Eligible Schemes (<span id="alreadyAppliedEligibleCount"><?= count($appliedState['eligible_schemes']) ?></span>)
                    </span>
                    <span class="text-muted tiny">Scroll list below to review all schemes</span>
                </div>

                <?php if (empty($appliedState['eligible_schemes'])): ?>
                    <div class="alert alert-light border text-muted small mb-0 flex-shrink-0">
                        No 100% Eligible schemes were found for this beneficiary. You can save to record completion.
                    </div>
                <?php else: ?>
                    <div class="list-group flex-grow-1 border rounded"
                         id="alreadyAppliedSchemeList"
                         style="min-height:0;max-height:55vh;overflow-y:auto;-webkit-overflow-scrolling:touch;overscroll-behavior:contain;">
                        <?php foreach ($appliedState['eligible_schemes'] as $chk): ?>
                            <?php
                            $sid = (int)$chk['scheme_id'];
                            $checked = !empty($chk['is_already_applied']);
                            $locked = !empty($chk['is_locked']);
                            $inputId = 'aa_scheme_' . $sid;
                            ?>
                            <label class="list-group-item list-group-item-action border-start-0 border-end-0 d-flex align-items-start gap-2 <?= $locked ? 'bg-light text-muted' : '' ?>"
                                   for="<?= e($inputId) ?>" data-scheme-id="<?= $sid ?>" style="cursor:<?= $locked ? 'not-allowed' : 'pointer' ?>">
                                <input class="form-check-input mt-1 flex-shrink-0 jk-already-applied-cb"
                                       type="checkbox"
                                       id="<?= e($inputId) ?>"
                                       name="scheme_ids[]"
                                       value="<?= $sid ?>"
                                       <?= $checked ? 'checked' : '' ?>
                                       <?= $locked ? 'checked disabled' : '' ?>>
                                <div class="flex-grow-1 min-width-0">
                                    <div class="fw-semibold small">
                                        <?= e($chk['scheme_name']) ?>
                                        <?php if (!empty($chk['short_name']) && $chk['short_name'] !== $chk['scheme_name']): ?>
                                            <span class="text-muted fw-normal">(<?= e($chk['short_name']) ?>)</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="tiny text-muted">
                                        <code><?= e($chk['scheme_code']) ?></code>
                                        <?php if (!empty($chk['scheme_level'])): ?> &middot; <?= e($chk['scheme_level']) ?><?php endif; ?>
                                        <?php if (!empty($chk['theme_name'])): ?> &middot; <?= e($chk['theme_name']) ?><?php endif; ?>
                                        <?php if (!empty($chk['child_names'])): ?>
                                            &middot; <span class="text-primary">Child: <?= e(implode(', ', $chk['child_names'])) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <?php if ($locked): ?>
                                    <span class="badge bg-success-subtle text-success border border-success-subtle align-self-center flex-shrink-0" style="font-size:.68rem">
                                        <i class="bi bi-lock-fill me-1"></i><?= e($chk['locked_reason'] ?: 'Completed') ?>
                                    </span>
                                <?php else: ?>
                                    <span class="badge bg-info-subtle text-info border border-info-subtle align-self-center flex-shrink-0 jk-aa-item-badge<?= $checked ? '' : ' d-none' ?>" style="font-size:.68rem">
                                        Already Applied
                                    </span>
                                <?php endif; ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <div class="modal-footer flex-shrink-0 justify-content-between flex-wrap gap-2 bg-light-subtle">
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <span class="badge bg-primary-subtle text-primary border border-primary-subtle" id="alreadyAppliedSelectedBadge">
                        <span id="alreadyAppliedSelectedCount"><?= (int)$appliedState['already_applied_count'] ?></span> selected
                    </span>
                    <span class="text-muted tiny" id="alreadyAppliedSurveyStatus">
                        <?php if (!empty($appliedState['survey_completed_at'])): ?>
                            Last saved <?= fmt_datetime($appliedState['survey_completed_at']) ?>
                        <?php elseif (!empty($appliedState['survey_completed'])): ?>
                            Previously submitted
                        <?php else: ?>
                            Not yet submitted
                        <?php endif; ?>
                    </span>
                </div>
                <div class="d-flex gap-2 ms-auto">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-sm btn-primary" id="alreadyAppliedSubmitBtn">
                        <i class="bi bi-check2 me-1"></i>Submit Selection
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>

<?php \JanKavach\Core\View::startSection('scripts'); ?>
<script>
(function () {
    const modalEl = document.getElementById('alreadyAppliedModal');
    if (!modalEl) return;

    const formEl = document.getElementById('alreadyAppliedForm');
    const submitBtn = document.getElementById('alreadyAppliedSubmitBtn');
    const modalErrorEl = document.getElementById('alreadyAppliedModalError');
    const countEl = document.getElementById('alreadyAppliedSelectedCount');
    const eligibleCountEl = document.getElementById('alreadyAppliedEligibleCount');
    const surveyStatusEl = document.getElementById('alreadyAppliedSurveyStatus');
    const headerBadgeEl = document.getElementById('alreadyAppliedHeaderBadge');
    const alertHostEl = document.getElementById('alreadyAppliedAlertHost');
    const kpiGridEl = document.getElementById('matchingKpiGrid');
    const positiveBodyEl = document.getElementById('positiveMatchesBody');
    const checkboxes = modalEl.querySelectorAll('.jk-already-applied-cb:not(:disabled)');

    let isSubmitting = false;

    function formatNum(value) {
        return Number(value || 0).toLocaleString('en-US');
    }

    function updateSelectedCount() {
        let count = 0;
        checkboxes.forEach(function (cb) {
            if (cb.checked) count++;
        });
        if (countEl) countEl.textContent = String(count);
    }

    function clearModalError() {
        if (!modalErrorEl) return;
        modalErrorEl.textContent = '';
        modalErrorEl.classList.add('d-none');
    }

    function showModalError(message) {
        if (!modalErrorEl) return;
        modalErrorEl.textContent = message || 'Unable to save already applied schemes. Please try again.';
        modalErrorEl.classList.remove('d-none');
    }

    function showPageAlert(message, type) {
        const variant = type === 'error' ? 'danger' : (type || 'success');
        if (alertHostEl) {
            alertHostEl.innerHTML = '';
            const alertEl = document.createElement('div');
            alertEl.className = 'alert alert-' + variant + ' alert-dismissible fade show d-flex align-items-start gap-2';
            alertEl.setAttribute('role', 'alert');

            const iconEl = document.createElement('i');
            iconEl.className = 'bi ' + (variant === 'danger' ? 'bi-exclamation-octagon' : 'bi-check-circle') + ' mt-1';

            const msgEl = document.createElement('div');
            msgEl.className = 'flex-grow-1';
            msgEl.textContent = message;

            const closeBtn = document.createElement('button');
            closeBtn.type = 'button';
            closeBtn.className = 'btn-close';
            closeBtn.setAttribute('data-bs-dismiss', 'alert');
            closeBtn.setAttribute('aria-label', 'Close');

            alertEl.appendChild(iconEl);
            alertEl.appendChild(msgEl);
            alertEl.appendChild(closeBtn);
            alertHostEl.appendChild(alertEl);
        }

        if (window.JK && typeof window.JK.notify === 'function') {
            window.JK.notify(message, variant === 'danger' ? 'error' : 'success');
        }
    }

    function updateKpiTiles(summary) {
        if (!kpiGridEl || !summary) return;
        const tiles = kpiGridEl.querySelectorAll('.jk-kpi');
        const labelToSummaryKey = {
            'Eligible': 'Eligible',
            'Potentially Eligible': 'Potentially Eligible',
            'Needs Verification': 'Needs Verification',
            'Not Eligible': 'Not Eligible',
            'Documents Missing': 'missing_documents'
        };

        tiles.forEach(function (tile) {
            const labelEl = tile.querySelector('.jk-kpi__label');
            const valueEl = tile.querySelector('.jk-kpi__value');
            const bodyEl = tile.querySelector('.jk-kpi__body');
            if (!labelEl || !valueEl) return;

            const label = labelEl.textContent.trim();
            const key = labelToSummaryKey[label];
            if (key && Object.prototype.hasOwnProperty.call(summary, key)) {
                valueEl.textContent = formatNum(summary[key]);
            }

            if (label === 'Eligible' && bodyEl) {
                const alreadyApplied = Number(summary.already_applied || 0);
                const actionable = Number(summary.actionable_eligible || 0);
                let hintEl = bodyEl.querySelector('.jk-kpi__hint');

                if (alreadyApplied > 0) {
                    if (!hintEl) {
                        hintEl = document.createElement('span');
                        hintEl.className = 'jk-kpi__hint d-block';
                        bodyEl.appendChild(hintEl);
                    }
                    hintEl.textContent = formatNum(alreadyApplied) + ' already applied · ' + formatNum(actionable) + ' pending';
                } else if (hintEl) {
                    hintEl.remove();
                }
            }
        });
    }

    function updatePositiveMatchRows(selectedSet) {
        if (!positiveBodyEl) return;
        const rows = positiveBodyEl.querySelectorAll('tr[data-scheme-id]');

        rows.forEach(function (row) {
            if (row.dataset.isLocked === '1' || row.dataset.eligibilityStatus !== 'Eligible') {
                return;
            }

            const schemeId = Number(row.dataset.schemeId || 0);
            const isApplied = selectedSet.has(schemeId);

            const badgeContainer = row.querySelector('.jk-row-followup-badge');
            if (badgeContainer) {
                badgeContainer.innerHTML = '';
                if (isApplied) {
                    const span = document.createElement('span');
                    span.className = 'badge bg-info-subtle text-info border border-info-subtle';
                    span.style.fontSize = '.68rem';
                    span.innerHTML = '<i class="bi bi-check2-all me-1"></i>Already Applied';
                    badgeContainer.appendChild(span);
                    badgeContainer.classList.remove('d-none');
                } else {
                    badgeContainer.classList.add('d-none');
                }
            }

            if (row.dataset.hasApplication !== '1') {
                const actionSlot = row.querySelector('.jk-row-secondary-action');
                if (actionSlot) {
                    actionSlot.innerHTML = '';
                    if (isApplied) {
                        const btn = document.createElement('button');
                        btn.type = 'button';
                        btn.className = 'btn btn-sm btn-outline-info w-100';
                        btn.setAttribute('data-bs-toggle', 'modal');
                        btn.setAttribute('data-bs-target', '#alreadyAppliedModal');
                        btn.textContent = 'Already Applied';
                        actionSlot.appendChild(btn);
                    } else if (row.dataset.applyUrl) {
                        const link = document.createElement('a');
                        link.href = row.dataset.applyUrl;
                        link.className = 'btn btn-sm btn-primary w-100';
                        link.textContent = 'Apply';
                        actionSlot.appendChild(link);
                    }
                }
            }
        });
    }

    function updateModalChecklist(selectedSet, state) {
        const appliedCount = Number(
            state && state.already_applied_count !== undefined
                ? state.already_applied_count
                : selectedSet.size
        );
        const eligibleCount = Number(
            state && state.eligible_count !== undefined
                ? state.eligible_count
                : modalEl.querySelectorAll('#alreadyAppliedSchemeList label[data-scheme-id]').length
        );

        if (headerBadgeEl) {
            headerBadgeEl.textContent = String(appliedCount);
            headerBadgeEl.classList.toggle('d-none', appliedCount <= 0);
        }

        if (eligibleCountEl) {
            eligibleCountEl.textContent = String(eligibleCount);
        }

        const itemLabels = modalEl.querySelectorAll('#alreadyAppliedSchemeList label[data-scheme-id]');
        itemLabels.forEach(function (label) {
            const schemeId = Number(label.dataset.schemeId || 0);
            const cb = label.querySelector('.jk-already-applied-cb');
            const badge = label.querySelector('.jk-aa-item-badge');
            if (!cb || cb.disabled) return;

            const isApplied = selectedSet.has(schemeId);
            cb.checked = isApplied;
            if (badge) {
                badge.classList.toggle('d-none', !isApplied);
            }
        });

        updateSelectedCount();

        if (surveyStatusEl) {
            const pendingCount = state && state.actionable_eligible_count !== undefined
                ? Number(state.actionable_eligible_count)
                : null;
            surveyStatusEl.textContent = pendingCount !== null
                ? 'Saved just now · ' + formatNum(pendingCount) + ' pending follow-up'
                : 'Saved just now';
        }
    }

    function closeModal() {
        if (window.bootstrap && window.bootstrap.Modal) {
            const instance = window.bootstrap.Modal.getOrCreateInstance(modalEl);
            if (instance._isTransitioning) {
                modalEl.addEventListener('shown.bs.modal', function () {
                    instance.hide();
                }, { once: true });
            }
            instance.hide();
        } else {
            modalEl.classList.remove('show');
            modalEl.style.display = 'none';
            modalEl.setAttribute('aria-hidden', 'true');
            document.body.classList.remove('modal-open');
            document.querySelectorAll('.modal-backdrop').forEach(function (el) { el.remove(); });
        }
    }

    checkboxes.forEach(function (cb) {
        cb.addEventListener('change', function () {
            clearModalError();
            updateSelectedCount();
        });
    });
    updateSelectedCount();

    modalEl.addEventListener('show.bs.modal', clearModalError);

    if (formEl) {
        formEl.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (isSubmitting) return;

            clearModalError();

            const actionUrl = formEl.getAttribute('action') || (window.location.pathname.replace(/\/$/, '') + '/already-applied');
            const formData = new FormData(formEl);
            const tokenField = formEl.querySelector('input[name="_token"]');
            const metaToken = document.querySelector('meta[name="csrf-token"]');
            const csrfToken = (tokenField && tokenField.value)
                || (window.JK_CONFIG && window.JK_CONFIG.csrfToken)
                || (metaToken && metaToken.getAttribute('content'))
                || '';

            const originalSubmitHtml = submitBtn ? submitBtn.innerHTML : '';
            isSubmitting = true;
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>Saving...';
            }

            try {
                const response = await fetch(actionUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfToken
                    },
                    body: formData
                });

                const rawText = await response.text();
                let payload = null;
                try {
                    payload = rawText ? JSON.parse(rawText) : null;
                } catch (e) {
                    payload = null;
                }

                if (response.status === 419 || (payload && payload.csrf)) {
                    throw new Error((payload && payload.message) || 'Your session expired. Please refresh the page and try again.');
                }

                if (response.status === 401 && payload && payload.redirect) {
                    window.location.href = payload.redirect;
                    return;
                }

                if (!response.ok || !payload || payload.success !== true) {
                    throw new Error(
                        (payload && payload.message)
                            ? payload.message
                            : 'Failed to save already applied schemes (HTTP ' + response.status + '). Please try again.'
                    );
                }

                const data = payload.data || {};
                const state = data.state || {};
                const summary = data.summary || {};
                const selectedSet = new Set(
                    Array.isArray(state.selected_scheme_ids)
                        ? state.selected_scheme_ids.map(Number)
                        : []
                );

                updateModalChecklist(selectedSet, state);
                updateKpiTiles(summary);
                updatePositiveMatchRows(selectedSet);
                closeModal();
                showPageAlert(payload.message || 'Already applied schemes saved.', 'success');

                if (window.history && typeof window.history.replaceState === 'function' && window.location.search.indexOf('choose_applied') !== -1) {
                    const cleanUrl = new URL(window.location.href);
                    cleanUrl.searchParams.delete('choose_applied');
                    window.history.replaceState({}, document.title, cleanUrl.pathname + cleanUrl.search + cleanUrl.hash);
                }
            } catch (err) {
                const errMsg = (err && err.message) ? err.message : 'Network error while saving. Please try again.';
                showModalError(errMsg);
                if (window.JK && typeof window.JK.notify === 'function') {
                    window.JK.notify(errMsg, 'error');
                }
            } finally {
                isSubmitting = false;
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = originalSubmitHtml;
                }
            }
        });
    }

    <?php if (!empty($openAlreadyAppliedModal)): ?>
    if (window.bootstrap && window.bootstrap.Modal) {
        window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }
    <?php endif; ?>
})();
</script>
<?php \JanKavach\Core\View::endSection(); ?>
