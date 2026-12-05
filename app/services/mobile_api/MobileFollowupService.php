<?php

namespace JanKavach\Services\mobile_api;

use JanKavach\Core\Audit;
use JanKavach\Core\Database;

class MobileFollowupService
{
    public const ALREADY_APPLIED_NOTES = 'Already applied prior to enrollment';
    public const ALREADY_APPLIED_CLEARED_NOTES = 'Already applied status cleared by admin';

    private Database $db;
    private static ?bool $surveyColumnsAvailable = null;

    public function __construct()
    {
        $this->db = Database::getInstance();
    }

    /**
     * Detect whether the already_applied_survey_* columns exist on `beneficiaries`.
     * Allows code to operate safely both before and after DB migration execution.
     */
    public function hasSurveyCompletionColumns(): bool
    {
        if (self::$surveyColumnsAvailable !== null) {
            return self::$surveyColumnsAvailable;
        }
        try {
            $cols = $this->db->select("SHOW COLUMNS FROM beneficiaries WHERE Field LIKE 'already_applied_survey_%'");
            $fields = array_column($cols, 'Field');
            self::$surveyColumnsAvailable = in_array('already_applied_survey_completed', $fields, true)
                && in_array('already_applied_survey_at', $fields, true)
                && in_array('already_applied_survey_by', $fields, true);
        } catch (\Throwable $e) {
            self::$surveyColumnsAvailable = false;
        }
        return self::$surveyColumnsAvailable;
    }

    /**
     * Mobile follow-up dashboard metrics.
     *
     * Exactly four summary cards:
     * Card 1: Total Users Registered (unique beneficiaries assigned to this serviceman)
     * Card 2: Total Applied (scheme-tracking records with status = 'Applied')
     * Card 3: Pending (scheme-tracking records with status = 'Pending', including untracked eligible schemes)
     * Card 4: Complete (scheme-tracking records with status = 'Complete' where benefit received is confirmed)
     */
    public function dashboardSummary(int $userId): array
    {
        // Card 1: Unique registered or followed-up beneficiaries for this serviceman
        $totalRegistered = (int) $this->db->scalar(
            'SELECT COUNT(DISTINCT b.id)
               FROM beneficiaries b
              WHERE (b.field_user_id = :user_id OR b.id IN (SELECT beneficiary_id FROM mobile_scheme_followups WHERE field_user_id = :user_id2))
                AND b.deleted_at IS NULL',
            ['user_id' => $userId, 'user_id2' => $userId]
        );

        // Count tracked records in mobile_scheme_followups for this user
        $trackedCounts = $this->db->select(
            'SELECT msf.status, msf.pending_reason, COUNT(*) AS cnt
               FROM mobile_scheme_followups msf
               JOIN beneficiaries b ON b.id = msf.beneficiary_id
              WHERE (b.field_user_id = :user_id OR msf.field_user_id = :user_id2)
                AND b.deleted_at IS NULL
              GROUP BY msf.status, msf.pending_reason',
            ['user_id' => $userId, 'user_id2' => $userId]
        );

        $totalApplied = 0;
        $totalComplete = 0;
        $pendingTracked = 0;
        $reasonCounts = [
            'Not applied yet'       => 0,
            'Application pending'   => 0,
            'Document issue'        => 0,
            'Verification pending'  => 0,
        ];

        foreach ($trackedCounts as $row) {
            $cnt = (int) $row['cnt'];
            $st  = $row['status'];
            $pr  = $row['pending_reason'];

            if ($st === 'Applied') {
                $totalApplied += $cnt;
            } elseif ($st === 'Complete') {
                $totalComplete += $cnt;
            } elseif ($st === 'Pending') {
                $pendingTracked += $cnt;
                if ($pr && isset($reasonCounts[$pr])) {
                    $reasonCounts[$pr] += $cnt;
                } else {
                    $reasonCounts['Not applied yet'] += $cnt;
                }
            }
        }

        // Count eligible schemes across all beneficiaries of this user that have NOT yet been tracked in mobile_scheme_followups.
        // These are confirmed eligible schemes waiting for field follow-up, hence they belong to "Not applied yet".
        $untrackedEligibleSchemes = (int) $this->db->scalar(
            "SELECT COUNT(*)
               FROM beneficiary_scheme_matches m
               JOIN beneficiaries b ON b.id = m.beneficiary_id
               JOIN schemes s ON s.id = m.scheme_id
               LEFT JOIN mobile_scheme_followups msf
                      ON msf.beneficiary_id = m.beneficiary_id
                     AND msf.scheme_id = m.scheme_id
              WHERE b.field_user_id = :user_id
                AND b.deleted_at IS NULL
                AND s.deleted_at IS NULL
                AND m.is_dismissed = 0
                AND m.eligibility_status = 'Eligible'
                AND msf.id IS NULL",
            ['user_id' => $userId]
        );

        $reasonCounts['Not applied yet'] += $untrackedEligibleSchemes;
        $totalPending = $pendingTracked + $untrackedEligibleSchemes;

        // Follow-ups due breakdown for today / overdue / upcoming
        $dueCounts = $this->db->selectOne(
            "SELECT
                SUM(CASE WHEN msf.next_followup_date < CURDATE() THEN 1 ELSE 0 END) AS overdue,
                SUM(CASE WHEN msf.next_followup_date = CURDATE() THEN 1 ELSE 0 END) AS today,
                SUM(CASE WHEN msf.next_followup_date > CURDATE()
                          AND msf.next_followup_date <= DATE_ADD(CURDATE(), INTERVAL 7 DAY) THEN 1 ELSE 0 END) AS upcoming
               FROM mobile_scheme_followups msf
               JOIN beneficiaries b ON b.id = msf.beneficiary_id
              WHERE (b.field_user_id = :user_id OR msf.field_user_id = :user_id2)
                AND b.deleted_at IS NULL
                AND msf.status = 'Pending'
                AND msf.next_followup_date IS NOT NULL",
            ['user_id' => $userId, 'user_id2' => $userId]
        ) ?: [];

        $totalAmountDistributed = (float) $this->db->scalar(
            "SELECT COALESCE(SUM(received_amount), 0)
               FROM mobile_scheme_followups
              WHERE field_user_id = :user_id
                AND status = 'Complete'",
            ['user_id' => $userId]
        );

        return [
            'summary_cards' => [
                'total_users_registered'   => $totalRegistered,
                'total_applied'            => $totalApplied,
                'pending'                  => $totalPending,
                'complete'                 => $totalComplete,
                'total_amount_distributed' => round($totalAmountDistributed, 2),
            ],
            'pending_breakdown' => [
                'not_applied_yet'      => (int) $reasonCounts['Not applied yet'],
                'application_pending'  => (int) $reasonCounts['Application pending'],
                'document_issue'       => (int) $reasonCounts['Document issue'],
                'verification_pending' => (int) $reasonCounts['Verification pending'],
            ],
            'followup_due' => [
                'overdue'  => (int) ($dueCounts['overdue'] ?? 0),
                'today'    => (int) ($dueCounts['today'] ?? 0),
                'upcoming' => (int) ($dueCounts['upcoming'] ?? 0),
            ],
            'counting_rules' => [
                'total_users_registered' => 'Count of unique active beneficiaries registered or assigned to the authenticated Service Man.',
                'total_applied'          => 'Count of scheme-tracking records where the application has actually been submitted (status = Applied).',
                'pending'                => 'Count of scheme-tracking records where the beneficiary has not applied yet, application is pending, or a document issue exists.',
                'complete'               => 'Count of scheme-tracking records where the beneficiary has received the scheme benefit with recorded confirmation.',
            ],
        ];
    }

    /**
     * Follow-up Register with search, filtering, and pagination.
     */
    public function register(int $userId, array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $page = max(1, $page);
        $perPage = min(max(1, $perPage), 100);
        $offset = ($page - 1) * $perPage;

        $where = [
            'b.deleted_at IS NULL',
            's.deleted_at IS NULL',
            'm.is_dismissed = 0',
            "m.eligibility_status = 'Eligible'",
        ];
        $bindings = [];

        if (!empty($filters['beneficiary_id'])) {
            $where[] = 'b.id = :filter_beneficiary_id';
            $bindings['filter_beneficiary_id'] = (int) $filters['beneficiary_id'];
        } else {
            $where[] = '(b.field_user_id = :user_id OR msf.field_user_id = :user_id2)';
            $bindings['user_id'] = $userId;
            $bindings['user_id2'] = $userId;
        }

        // Search: Beneficiary name, code, mobile, or scheme name
        if (!empty($filters['search'])) {
            $like = '%' . trim((string) $filters['search']) . '%';
            $where[] = '(b.name LIKE :s_name OR b.beneficiary_code LIKE :s_code OR b.mobile LIKE :s_mobile OR s.name LIKE :s_scheme)';
            $bindings['s_name']   = $like;
            $bindings['s_code']   = $like;
            $bindings['s_mobile'] = $like;
            $bindings['s_scheme'] = $like;
        }

        // Scheme filter
        if (!empty($filters['scheme_id'])) {
            $where[] = 's.id = :filter_scheme_id';
            $bindings['filter_scheme_id'] = (int) $filters['scheme_id'];
        }

        // Status filter: Pending, Applied, Complete
        if (!empty($filters['status'])) {
            $statusVal = ucfirst(strtolower(trim((string) $filters['status'])));
            if (in_array($statusVal, ['Pending', 'Applied', 'Complete'], true)) {
                if ($statusVal === 'Pending') {
                    $where[] = "(msf.status = 'Pending' OR msf.id IS NULL)";
                } else {
                    $where[] = 'msf.status = :filter_status';
                    $bindings['filter_status'] = $statusVal;
                }
            }
        }

        // Pending reason filter
        if (!empty($filters['pending_reason'])) {
            $reasonVal = trim((string) $filters['pending_reason']);
            if (in_array($reasonVal, ['Not applied yet', 'Application pending', 'Document issue', 'Verification pending'], true)) {
                if ($reasonVal === 'Not applied yet') {
                    $where[] = "(msf.pending_reason = 'Not applied yet' OR (msf.id IS NULL AND (msf.status IS NULL OR msf.status = 'Pending')))";
                } else {
                    $where[] = 'msf.pending_reason = :filter_pending_reason';
                    $bindings['filter_pending_reason'] = $reasonVal;
                }
            }
        }

        // Follow-up date / due filter
        if (!empty($filters['followup_date'])) {
            $where[] = 'msf.next_followup_date = :filter_followup_date';
            $bindings['filter_followup_date'] = $filters['followup_date'];
        } elseif (!empty($filters['due'])) {
            $due = strtolower(trim((string) $filters['due']));
            if ($due === 'overdue') {
                $where[] = 'msf.next_followup_date < CURDATE()';
            } elseif ($due === 'today') {
                $where[] = 'msf.next_followup_date = CURDATE()';
            } elseif ($due === 'upcoming') {
                $where[] = 'msf.next_followup_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)';
            }
        }

        $whereClause = implode(' AND ', $where);

        $fromSql = "FROM beneficiary_scheme_matches m
                    JOIN beneficiaries b ON b.id = m.beneficiary_id
                    JOIN schemes s ON s.id = m.scheme_id
                    LEFT JOIN mobile_scheme_followups msf
                           ON msf.beneficiary_id = m.beneficiary_id
                          AND msf.scheme_id = m.scheme_id
                    LEFT JOIN document_types dt ON dt.id = msf.document_type_id
                    LEFT JOIN villages v ON v.id = b.village_id
                    LEFT JOIN users u ON u.id = msf.field_user_id
                   WHERE {$whereClause}";

        // Total count
        $total = (int) $this->db->scalar("SELECT COUNT(*) {$fromSql}", $bindings);

        // Paginated rows
        $sql = "SELECT
                    msf.id AS followup_id,
                    b.id AS beneficiary_id,
                    b.beneficiary_code,
                    b.name AS beneficiary_name,
                    b.mobile AS beneficiary_mobile,
                    b.gender AS beneficiary_gender,
                    b.age AS beneficiary_age,
                    COALESCE(v.name, b.village_name) AS village_name,
                    s.id AS scheme_id,
                    s.scheme_code,
                    s.name AS scheme_name,
                    s.short_name AS scheme_short_name,
                    s.application_mode,
                    s.source_url,
                    s.source_website,
                    s.portal_url,
                    m.eligibility_status,
                    COALESCE(msf.status, 'Pending') AS follow_up_status,
                    CASE
                        WHEN msf.status = 'Applied' THEN NULL
                        WHEN msf.status = 'Complete' THEN NULL
                        WHEN msf.pending_reason IS NOT NULL THEN msf.pending_reason
                        ELSE 'Not applied yet'
                    END AS pending_reason,
                    msf.document_type_id,
                    dt.name AS document_name,
                    dt.code AS document_code,
                    msf.document_issue_type,
                    msf.document_issue_description,
                    msf.document_issue_date,
                    msf.application_number,
                    msf.submission_date,
                    msf.benefit_received_date,
                    msf.received_amount,
                    msf.next_followup_date,
                    msf.notes,
                    u.full_name AS updated_by_name,
                    msf.updated_at AS last_updated_at
                {$fromSql}
                ORDER BY
                    CASE
                        WHEN msf.next_followup_date = CURDATE() THEN 1
                        WHEN msf.next_followup_date < CURDATE() THEN 2
                        WHEN msf.next_followup_date IS NOT NULL THEN 3
                        ELSE 4
                    END ASC,
                    msf.updated_at DESC,
                    b.name ASC
                LIMIT {$perPage} OFFSET {$offset}";

        $rows = $this->db->select($sql, $bindings);

        $items = array_map(function (array $r): array {
            return [
                'followup_id' => $r['followup_id'] !== null ? (int) $r['followup_id'] : null,
                'beneficiary' => [
                    'id'     => (int) $r['beneficiary_id'],
                    'code'   => $r['beneficiary_code'],
                    'name'   => $r['beneficiary_name'],
                    'mobile' => $r['beneficiary_mobile'],
                    'gender' => $r['beneficiary_gender'],
                    'age'    => $r['beneficiary_age'] !== null ? (int) $r['beneficiary_age'] : null,
                    'village'=> $r['village_name'],
                ],
                'scheme' => [
                    'id'               => (int) $r['scheme_id'],
                    'code'             => $r['scheme_code'],
                    'name'             => $r['scheme_name'],
                    'short_name'       => $r['scheme_short_name'],
                    'application_mode' => $r['application_mode'],
                    'source_url'       => $r['source_url'],
                    'source_website'   => $r['source_website'],
                    'portal_url'       => $r['portal_url'],
                ],
                'eligibility_status'     => $r['eligibility_status'],
                'status'                 => $r['follow_up_status'],
                'pending_reason'         => $r['pending_reason'],
                'document_issue'         => $r['document_type_id'] ? [
                    'document_type_id' => (int) $r['document_type_id'],
                    'document_name'    => $r['document_name'],
                    'document_code'    => $r['document_code'],
                    'issue_type'       => $r['document_issue_type'],
                    'description'      => $r['document_issue_description'],
                    'recorded_date'    => $r['document_issue_date'],
                ] : null,
                'application_number'     => $r['application_number'],
                'submission_date'        => $r['submission_date'],
                'benefit_received_date'  => $r['benefit_received_date'],
                'received_amount'        => (float) ($r['received_amount'] ?? 0.00),
                'next_followup_date'     => $r['next_followup_date'],
                'notes'                  => $r['notes'],
                'last_updated_by'        => $r['updated_by_name'],
                'last_updated_at'        => $r['last_updated_at'],
            ];
        }, $rows);

        return [
            'items' => $items,
            'meta'  => [
                'total'        => $total,
                'page'         => $page,
                'per_page'     => $perPage,
                'last_page'    => $perPage > 0 ? (int) ceil($total / $perPage) : 1,
                'has_more'     => ($page * $perPage) < $total,
            ],
            'filters' => $filters,
        ];
    }

    /**
     * Get beneficiary details with all their eligible schemes, each scheme's
     * independent tracking status, required documents, and application URLs.
     */
    public function beneficiaryDetail(int $beneficiaryId, int $userId): ?array
    {
        $beneficiary = $this->db->selectOne(
            'SELECT
                b.id,
                b.beneficiary_code,
                b.name,
                b.gender,
                b.dob,
                b.age,
                b.mobile,
                b.alt_mobile,
                b.relation_type,
                b.relation_name,
                b.state_id,
                st.name AS state_name,
                b.district_id,
                d.name AS district_name,
                b.block_id,
                bk.name AS block_name,
                b.gram_panchayat_id,
                gp.name AS gram_panchayat_name,
                b.village_id,
                COALESCE(v.name, b.village_name) AS village_name,
                b.area_type,
                b.record_status,
                b.assessment_status,
                b.registration_date,
                b.last_matched_at
             FROM beneficiaries b
             LEFT JOIN states st ON st.id = b.state_id
             LEFT JOIN districts d ON d.id = b.district_id
             LEFT JOIN blocks bk ON bk.id = b.block_id
             LEFT JOIN gram_panchayats gp ON gp.id = b.gram_panchayat_id
             LEFT JOIN villages v ON v.id = b.village_id
            WHERE b.id = :id
              AND b.deleted_at IS NULL
            LIMIT 1',
            [
                'id' => $beneficiaryId,
            ]
        );

        if (!$beneficiary) {
            return null;
        }

        // Fetch all confirmed 'Eligible' schemes for this beneficiary
        $eligibleSchemes = $this->db->select(
            "SELECT
                m.id AS match_id,
                m.match_percent,
                m.eligibility_status,
                m.reason_text,
                m.matched_at,
                s.id AS scheme_id,
                s.scheme_code,
                s.name AS scheme_name,
                s.short_name AS scheme_short_name,
                s.description AS scheme_description,
                s.scheme_level,
                s.benefit_type,
                s.benefit_description,
                s.benefit_amount,
                s.benefit_amount_text,
                s.benefit_mode,
                s.benefit_frequency,
                s.application_mode,
                s.application_process,
                s.portal_url,
                s.source_url,
                s.source_website,
                s.helpline_number,
                th.id AS theme_id,
                th.name AS theme_name,
                th.color AS theme_color,
                th.icon AS theme_icon,
                msf.id AS followup_id,
                COALESCE(msf.status, 'Pending') AS follow_up_status,
                CASE
                    WHEN msf.status = 'Applied' THEN NULL
                    WHEN msf.status = 'Complete' THEN NULL
                    WHEN msf.pending_reason IS NOT NULL THEN msf.pending_reason
                    ELSE 'Not applied yet'
                END AS pending_reason,
                msf.document_type_id,
                dt.name AS document_name,
                dt.code AS document_code,
                msf.document_issue_type,
                msf.document_issue_description,
                msf.document_issue_date,
                msf.application_number,
                msf.submission_date,
                msf.benefit_received_date,
                msf.received_amount,
                msf.next_followup_date,
                msf.notes,
                msf.updated_at AS last_updated_at,
                u.full_name AS updated_by_name
             FROM beneficiary_scheme_matches m
             INNER JOIN schemes s ON s.id = m.scheme_id
             LEFT JOIN scheme_themes th ON th.id = s.theme_id
             LEFT JOIN mobile_scheme_followups msf
                    ON msf.beneficiary_id = m.beneficiary_id
                   AND msf.scheme_id = m.scheme_id
             LEFT JOIN document_types dt ON dt.id = msf.document_type_id
             LEFT JOIN users u ON u.id = msf.field_user_id
            WHERE m.beneficiary_id = :beneficiary_id
              AND m.is_dismissed = 0
              AND m.eligibility_status = 'Eligible'
              AND s.deleted_at IS NULL
            ORDER BY msf.status ASC, s.name ASC",
            ['beneficiary_id' => $beneficiaryId]
        );

        $schemesList = [];
        foreach ($eligibleSchemes as $row) {
            $schemeId = (int) $row['scheme_id'];

            // Fetch required documents for this scheme
            $docs = $this->db->select(
                'SELECT
                    sd.id AS scheme_document_id,
                    sd.is_mandatory,
                    sd.validity_required,
                    sd.remarks AS document_remarks,
                    dt.id AS document_type_id,
                    dt.code AS document_code,
                    dt.name AS document_name,
                    dt.category,
                    dt.description
                 FROM scheme_documents sd
                 INNER JOIN document_types dt ON dt.id = sd.document_type_id
                WHERE sd.scheme_id = :scheme_id
                ORDER BY sd.is_mandatory DESC, sd.sort_order ASC, dt.name ASC',
                ['scheme_id' => $schemeId]
            );

            $schemesList[] = [
                'scheme_id'          => $schemeId,
                'scheme_code'        => $row['scheme_code'],
                'scheme_name'        => $row['scheme_name'],
                'short_name'         => $row['scheme_short_name'],
                'description'        => $row['scheme_description'],
                'scheme_level'       => $row['scheme_level'],
                'theme'              => [
                    'id'    => $row['theme_id'] !== null ? (int) $row['theme_id'] : null,
                    'name'  => $row['theme_name'],
                    'color' => $row['theme_color'],
                    'icon'  => $row['theme_icon'],
                ],
                'benefit'            => [
                    'type'        => $row['benefit_type'],
                    'description' => $row['benefit_description'],
                    'amount'      => $row['benefit_amount'] !== null ? (float) $row['benefit_amount'] : null,
                    'amount_text' => $row['benefit_amount_text'],
                    'mode'        => $row['benefit_mode'],
                    'frequency'   => $row['benefit_frequency'],
                ],
                'application'        => [
                    'mode'            => $row['application_mode'],
                    'process'         => $row['application_process'],
                    'portal_url'      => $row['portal_url'],
                    'source_url'      => $row['source_url'],
                    'source_website'  => $row['source_website'],
                    'helpline_number' => $row['helpline_number'],
                ],
                'required_documents' => array_map(function (array $d): array {
                    return [
                        'document_type_id'  => (int) $d['document_type_id'],
                        'document_code'     => $d['document_code'],
                        'document_name'     => $d['document_name'],
                        'category'          => $d['category'],
                        'is_mandatory'      => (bool) $d['is_mandatory'],
                        'validity_required' => (bool) $d['validity_required'],
                        'remarks'           => $d['document_remarks'],
                    ];
                }, $docs),
                'tracking'           => [
                    'followup_id'           => $row['followup_id'] !== null ? (int) $row['followup_id'] : null,
                    'status'                => $row['follow_up_status'],
                    'pending_reason'        => $row['pending_reason'],
                    'document_issue'        => $row['document_type_id'] ? [
                        'document_type_id' => (int) $row['document_type_id'],
                        'document_name'    => $row['document_name'],
                        'document_code'    => $row['document_code'],
                        'issue_type'       => $row['document_issue_type'],
                        'description'      => $row['document_issue_description'],
                        'recorded_date'    => $row['document_issue_date'],
                    ] : null,
                    'application_number'    => $row['application_number'],
                    'submission_date'       => $row['submission_date'],
                    'benefit_received_date' => $row['benefit_received_date'],
                    'received_amount'       => (float) ($row['received_amount'] ?? 0.00),
                    'next_followup_date'    => $row['next_followup_date'],
                    'notes'                 => $row['notes'],
                    'last_updated_by'       => $row['updated_by_name'],
                    'last_updated_at'       => $row['last_updated_at'],
                ],
            ];
        }

        return [
            'beneficiary' => [
                'id'                 => (int) $beneficiary['id'],
                'beneficiary_code'   => $beneficiary['beneficiary_code'],
                'name'               => $beneficiary['name'],
                'gender'             => $beneficiary['gender'],
                'dob'                => $beneficiary['dob'],
                'age'                => $beneficiary['age'] !== null ? (int) $beneficiary['age'] : null,
                'mobile'             => $beneficiary['mobile'],
                'alt_mobile'         => $beneficiary['alt_mobile'],
                'relation_type'      => $beneficiary['relation_type'],
                'relation_name'      => $beneficiary['relation_name'],
                'state_id'           => $beneficiary['state_id'] !== null ? (int) $beneficiary['state_id'] : null,
                'state_name'         => $beneficiary['state_name'],
                'district_id'        => $beneficiary['district_id'] !== null ? (int) $beneficiary['district_id'] : null,
                'district_name'      => $beneficiary['district_name'],
                'block_id'           => $beneficiary['block_id'] !== null ? (int) $beneficiary['block_id'] : null,
                'block_name'         => $beneficiary['block_name'],
                'gram_panchayat_id'  => $beneficiary['gram_panchayat_id'] !== null ? (int) $beneficiary['gram_panchayat_id'] : null,
                'gram_panchayat_name'=> $beneficiary['gram_panchayat_name'],
                'village_id'         => $beneficiary['village_id'] !== null ? (int) $beneficiary['village_id'] : null,
                'village_name'       => $beneficiary['village_name'],
                'area_type'          => $beneficiary['area_type'],
                'record_status'      => $beneficiary['record_status'],
                'assessment_status'  => $beneficiary['assessment_status'],
                'registration_date'  => $beneficiary['registration_date'],
                'last_matched_at'    => $beneficiary['last_matched_at'],
            ],
            'eligible_schemes_count' => count($schemesList),
            'eligible_schemes'       => $schemesList,
        ];
    }

    /**
     * Manually record or update follow-up progress for a specific beneficiary + scheme combination.
     * Supports:
     * - Scenario A: Not applied yet (Status: Pending, Reason: Not applied yet, Next followup date)
     * - Scenario B: Applied (Status: Applied, Submission date, Application reference number, Notes)
     * - Scenario C: Document issue (Status: Pending, Reason: Document issue, Document type, Issue type & description, Next followup date)
     * - Scenario D: Complete (Status: Complete, Benefit received date, Confirmation notes)
     */
    public function recordFollowup(int $userId, array $data): array
    {
        $beneficiaryId = (int) ($data['beneficiary_id'] ?? $data['beneficiaryId'] ?? $data['beneficiaryID'] ?? 0);
        $schemeId      = (int) ($data['scheme_id'] ?? $data['schemeId'] ?? $data['schemeID'] ?? 0);

        if ($beneficiaryId <= 0 || $schemeId <= 0) {
            throw new \InvalidArgumentException('Both beneficiary_id and scheme_id are required.');
        }

        // Verify beneficiary exists
        $beneficiary = $this->db->selectOne(
            'SELECT id, name, beneficiary_code, field_user_id, state_id, district_id
               FROM beneficiaries
              WHERE id = :id AND deleted_at IS NULL
              LIMIT 1',
            ['id' => $beneficiaryId]
        );

        if (!$beneficiary) {
            throw new \RuntimeException('Beneficiary not found.');
        }

        // Verify scheme exists in schemes table
        $scheme = $this->db->selectOne(
            'SELECT id, name, short_name, scheme_code, is_active
               FROM schemes
              WHERE id = :id AND deleted_at IS NULL
              LIMIT 1',
            ['id' => $schemeId]
        );

        if (!$scheme) {
            throw new \RuntimeException('Scheme not found.');
        }

        // Ensure scheme match row exists or is acknowledged
        $match = $this->db->selectOne(
            "SELECT id, scheme_id, eligibility_status
               FROM beneficiary_scheme_matches
              WHERE beneficiary_id = :beneficiary_id
                AND scheme_id = :scheme_id
                AND is_dismissed = 0
              LIMIT 1",
            [
                'beneficiary_id' => $beneficiaryId,
                'scheme_id'      => $schemeId,
            ]
        );

        if (!$match) {
            // Auto-create match entry as Eligible for offline evaluations or newly matched schemes
            $this->db->insert('beneficiary_scheme_matches', [
                'beneficiary_id'          => $beneficiaryId,
                'scheme_id'               => $schemeId,
                'eligibility_status'      => 'Eligible',
                'match_percentage'        => 100.00,
                'matched_criteria_count'  => 1,
                'total_criteria_count'    => 1,
                'missing_documents_count' => 0,
                'is_dismissed'            => 0,
                'evaluated_at'            => date('Y-m-d H:i:s'),
                'created_at'              => date('Y-m-d H:i:s'),
                'updated_at'              => date('Y-m-d H:i:s'),
            ]);
        }

        // Validate status
        $status = ucfirst(strtolower(trim((string) ($data['status'] ?? 'Pending'))));
        if (!in_array($status, ['Pending', 'Applied', 'Complete'], true)) {
            throw new \InvalidArgumentException('Status must be one of: Pending, Applied, Complete.');
        }

        $pendingReason            = null;
        $documentTypeId           = null;
        $documentIssueType        = null;
        $documentIssueDescription = null;
        $documentIssueDate        = null;
        $submissionDate           = null;
        $benefitReceivedDate      = null;
        $nextFollowupDate         = null;

        $applicationNumber = null;
        foreach (['application_number', 'applicationNumber', 'application_code', 'applicationCode'] as $k) {
            if (!empty($data[$k])) {
                $applicationNumber = trim((string)$data[$k]);
                break;
            }
        }

        $notes = null;
        foreach (['notes', 'remarks', 'comment'] as $k) {
            if (!empty($data[$k])) {
                $notes = trim((string)$data[$k]);
                break;
            }
        }

        // Read and validate received_amount
        $rawAmount = null;
        foreach (['received_amount', 'receivedAmount', 'amount'] as $k) {
            if (array_key_exists($k, $data)) {
                $rawAmount = $data[$k];
                break;
            }
        }

        if ($rawAmount === null || $rawAmount === '') {
            $receivedAmount = 0.00;
        } else {
            if (!is_numeric($rawAmount)) {
                throw new \InvalidArgumentException('received_amount must be a valid numeric amount.');
            }
            $numAmount = (float) $rawAmount;
            if ($numAmount < 0) {
                throw new \InvalidArgumentException('received_amount cannot be negative.');
            }
            $receivedAmount = round($numAmount, 2);
        }

        // Apply scenario-specific validation and field assignment
        if ($status === 'Pending') {
            $reason = 'Not applied yet';
            foreach (['pending_reason', 'pendingReason'] as $k) {
                if (isset($data[$k]) && $data[$k] !== '') {
                    $reason = trim((string)$data[$k]);
                    break;
                }
            }

            $validReasons = ['Not applied yet', 'Application pending', 'Document issue', 'Verification pending'];
            if (!in_array($reason, $validReasons, true)) {
                $reason = 'Not applied yet';
            }
            $pendingReason = $reason;

            if ($reason === 'Document issue') {
                // Scenario C: Document issue
                $docTypeId = 0;
                foreach (['document_type_id', 'documentTypeId'] as $k) {
                    if (!empty($data[$k])) {
                        $docTypeId = (int)$data[$k];
                        break;
                    }
                }

                if ($docTypeId <= 0) {
                    throw new \InvalidArgumentException('document_type_id is required when recording a document issue.');
                }
                $docExists = $this->db->scalar('SELECT id FROM document_types WHERE id = :id', ['id' => $docTypeId]);
                if (!$docExists) {
                    throw new \InvalidArgumentException('Invalid document_type_id provided.');
                }
                $documentTypeId = $docTypeId;

                $issueTypeRaw = 'Missing';
                foreach (['document_issue_type', 'documentIssueType'] as $k) {
                    if (!empty($data[$k])) {
                        $issueTypeRaw = $data[$k];
                        break;
                    }
                }
                $issueType = ucfirst(strtolower(trim((string)$issueTypeRaw)));
                $validIssueTypes = ['Missing', 'Incorrect', 'Expired', 'Rejected', 'Other'];
                $documentIssueType = in_array($issueType, $validIssueTypes, true) ? $issueType : 'Missing';

                foreach (['document_issue_description', 'documentIssueDescription', 'document_issue_desc'] as $k) {
                    if (!empty($data[$k])) {
                        $documentIssueDescription = trim((string)$data[$k]);
                        break;
                    }
                }

                $rawDocDate = null;
                foreach (['document_issue_date', 'documentIssueDate'] as $k) {
                    if (!empty($data[$k])) {
                        $rawDocDate = $data[$k];
                        break;
                    }
                }
                $documentIssueDate = !empty($rawDocDate)
                    ? $this->validateDate($rawDocDate, 'document_issue_date', false)
                    : date('Y-m-d');

                $rawNext = null;
                foreach (['next_followup_date', 'nextFollowupDate'] as $k) {
                    if (!empty($data[$k])) {
                        $rawNext = $data[$k];
                        break;
                    }
                }
                if (!empty($rawNext)) {
                    $nextFollowupDate = $this->validateDate($rawNext, 'next_followup_date', true);
                } else {
                    $nextFollowupDate = date('Y-m-d', strtotime('+7 days'));
                }
            } else {
                // Scenario A or other pending reasons
                $rawNext = null;
                foreach (['next_followup_date', 'nextFollowupDate'] as $k) {
                    if (!empty($data[$k])) {
                        $rawNext = $data[$k];
                        break;
                    }
                }
                if (!empty($rawNext)) {
                    $nextFollowupDate = $this->validateDate($rawNext, 'next_followup_date', true);
                }
            }

            // Carry forward submission_date if previously submitted
            $rawSub = null;
            foreach (['submission_date', 'submissionDate'] as $k) {
                if (!empty($data[$k])) {
                    $rawSub = $data[$k];
                    break;
                }
            }
            if (!empty($rawSub)) {
                $submissionDate = $this->validateDate($rawSub, 'submission_date', false);
            }
        } elseif ($status === 'Applied') {
            // Scenario B: Beneficiary has applied
            $rawSub = null;
            foreach (['submission_date', 'submissionDate'] as $k) {
                if (!empty($data[$k])) {
                    $rawSub = $data[$k];
                    break;
                }
            }
            $submissionDate = !empty($rawSub)
                ? $this->validateDate($rawSub, 'submission_date', false)
                : date('Y-m-d');

            $rawNext = null;
            foreach (['next_followup_date', 'nextFollowupDate'] as $k) {
                if (!empty($data[$k])) {
                    $rawNext = $data[$k];
                    break;
                }
            }
            if (!empty($rawNext)) {
                $nextFollowupDate = $this->validateDate($rawNext, 'next_followup_date', true);
            }
            // Document issue is cleared upon successful application
            $pendingReason = null;
        } elseif ($status === 'Complete') {
            // Scenario D: Benefit received
            $rawBen = null;
            foreach (['benefit_received_date', 'benefitReceivedDate'] as $k) {
                if (!empty($data[$k])) {
                    $rawBen = $data[$k];
                    break;
                }
            }
            $benefitReceivedDate = !empty($rawBen)
                ? $this->validateDate($rawBen, 'benefit_received_date', false)
                : date('Y-m-d');

            // Carry forward or accept submission date if available
            $rawSub = null;
            foreach (['submission_date', 'submissionDate'] as $k) {
                if (!empty($data[$k])) {
                    $rawSub = $data[$k];
                    break;
                }
            }
            if (!empty($rawSub)) {
                $submissionDate = $this->validateDate($rawSub, 'submission_date', false);
            }
            $pendingReason = null;
            $nextFollowupDate = null;
        }

        // Save or update in mobile_scheme_followups and sync to application_followups
        return $this->db->transaction(function () use (
            $userId, $data, $beneficiaryId, $schemeId, $beneficiary,
            $status, $pendingReason, $documentTypeId, $documentIssueType,
            $documentIssueDescription, $documentIssueDate, $applicationNumber,
            $submissionDate, $benefitReceivedDate, $receivedAmount, $nextFollowupDate, $notes
        ) {
            // Check if there is an existing application in beneficiary_scheme_applications
            $existingAppId = (int) $this->db->scalar(
                'SELECT id FROM beneficiary_scheme_applications
                  WHERE beneficiary_id = :b_id AND scheme_id = :s_id AND deleted_at IS NULL
                  ORDER BY id DESC LIMIT 1',
                ['b_id' => $beneficiaryId, 's_id' => $schemeId]
            );
            $applicationId = $existingAppId > 0 ? $existingAppId : (!empty($data['application_id']) ? (int) $data['application_id'] : null);

            // Save or update in mobile_scheme_followups using prepared UPSERT
            $upsertSql = "INSERT INTO mobile_scheme_followups (
                            beneficiary_id, scheme_id, application_id, status, pending_reason,
                            document_type_id, document_issue_type, document_issue_description, document_issue_date,
                            application_number, submission_date, benefit_received_date, received_amount, next_followup_date,
                            notes, field_user_id
                          ) VALUES (
                            :b_id, :s_id, :app_id, :status, :pending_reason,
                            :doc_id, :doc_type, :doc_desc, :doc_date,
                            :app_num, :sub_date, :ben_date, :rec_amount, :next_date,
                            :notes, :user_id
                          ) ON DUPLICATE KEY UPDATE
                            application_id = COALESCE(VALUES(application_id), application_id),
                            status = VALUES(status),
                            pending_reason = VALUES(pending_reason),
                            document_type_id = VALUES(document_type_id),
                            document_issue_type = VALUES(document_issue_type),
                            document_issue_description = VALUES(document_issue_description),
                            document_issue_date = VALUES(document_issue_date),
                            application_number = COALESCE(VALUES(application_number), application_number),
                            submission_date = COALESCE(VALUES(submission_date), submission_date),
                            benefit_received_date = VALUES(benefit_received_date),
                            received_amount = VALUES(received_amount),
                            next_followup_date = VALUES(next_followup_date),
                            notes = VALUES(notes),
                            field_user_id = VALUES(field_user_id),
                            updated_at = CURRENT_TIMESTAMP";

            $bindings = [
                'b_id'           => $beneficiaryId,
                's_id'           => $schemeId,
                'app_id'         => $applicationId,
                'status'         => $status,
                'pending_reason' => $pendingReason,
                'doc_id'         => $documentTypeId,
                'doc_type'       => $documentIssueType,
                'doc_desc'       => $documentIssueDescription,
                'doc_date'       => $documentIssueDate,
                'app_num'        => $applicationNumber,
                'sub_date'       => $submissionDate,
                'ben_date'       => $benefitReceivedDate,
                'rec_amount'     => $receivedAmount,
                'next_date'      => $nextFollowupDate,
                'notes'          => $notes,
                'user_id'        => $userId,
            ];

            $this->db->run($upsertSql, $bindings);

            // Fetch the fresh persisted record
            $record = $this->db->selectOne(
                "SELECT msf.*,
                        b.name AS beneficiary_name, b.beneficiary_code,
                        s.name AS scheme_name, s.scheme_code,
                        dt.name AS document_name, dt.code AS document_code,
                        u.full_name AS updated_by_name
                   FROM mobile_scheme_followups msf
                   JOIN beneficiaries b ON b.id = msf.beneficiary_id
                   JOIN schemes s ON s.id = msf.scheme_id
                   LEFT JOIN document_types dt ON dt.id = msf.document_type_id
                   LEFT JOIN users u ON u.id = msf.field_user_id
                  WHERE msf.beneficiary_id = :b_id AND msf.scheme_id = :s_id
                  LIMIT 1",
                ['b_id' => $beneficiaryId, 's_id' => $schemeId]
            );

            // Derive mapping for application_followups (Web Follow-up Register)
            $rawFollDate = null;
            foreach (['followup_date', 'followupDate'] as $k) {
                if (!empty($data[$k])) {
                    $rawFollDate = $data[$k];
                    break;
                }
            }
            $followupDate = !empty($rawFollDate)
                ? $this->validateDate($rawFollDate, 'followup_date', false)
                : date('Y-m-d');

            $rawFollType = null;
            foreach (['followup_type', 'followupType'] as $k) {
                if (!empty($data[$k])) {
                    $rawFollType = $data[$k];
                    break;
                }
            }
            $allowedTypes = ['Phone Call', 'Home Visit', 'Department Visit', 'Document Collection', 'SMS/WhatsApp', 'Camp', 'Other'];
            if (!empty($rawFollType) && in_array(trim((string)$rawFollType), $allowedTypes, true)) {
                $followupType = trim((string)$rawFollType);
            } elseif ($status === 'Pending' && $pendingReason === 'Document issue') {
                $followupType = 'Document Collection';
            } elseif ($status === 'Applied') {
                $followupType = 'Department Visit';
            } elseif ($status === 'Complete') {
                $followupType = 'Home Visit';
            } else {
                $followupType = 'Phone Call';
            }

            // Map application status ID & outcome
            if ($status === 'Complete') {
                $statusId = 10; // BENEFIT_RECEIVED
                $outcome = 'Resolved';
            } elseif ($status === 'Applied') {
                $statusId = 6; // SUBMITTED
                $outcome = empty($nextFollowupDate) ? 'Resolved' : 'Pending';
            } else {
                // Pending
                $outcome = 'Pending';
                if ($pendingReason === 'Document issue') {
                    $statusId = 3; // DOCUMENTS_PENDING
                } elseif ($pendingReason === 'Verification pending') {
                    $statusId = 7; // UNDER_VERIFICATION
                } elseif ($pendingReason === 'Application pending') {
                    $statusId = 5; // INITIATED
                } else {
                    $statusId = 4; // READY_TO_APPLY
                }
            }

            // Construct meaningful discussion narrative
            $parts = [];
            if ($status === 'Pending') {
                if ($pendingReason === 'Document issue') {
                    $docName = $record['document_name'] ?? 'Document';
                    $parts[] = "Document issue: [{$documentIssueType}] {$docName}" . ($documentIssueDescription ? " - {$documentIssueDescription}" : '');
                } else {
                    $parts[] = "Follow-up: {$pendingReason}";
                }
            } elseif ($status === 'Applied') {
                $appRef = $applicationNumber ? " (Application No: {$applicationNumber})" : '';
                $subOn = $submissionDate ? " on {$submissionDate}" : '';
                $parts[] = "Application submitted{$appRef}{$subOn}";
            } elseif ($status === 'Complete') {
                $recOn = $benefitReceivedDate ? " on {$benefitReceivedDate}" : '';
                $amtStr = $receivedAmount > 0 ? " (Amount: ₹" . number_format($receivedAmount, 2) . ")" : '';
                $parts[] = "Benefit received confirmation{$recOn}{$amtStr}";
            }

            if ($notes) {
                $parts[] = "Notes: {$notes}";
            }
            $discussion = implode('. ', $parts);

            $stateId = !empty($beneficiary['state_id']) ? (int)$beneficiary['state_id'] : null;
            $districtId = !empty($beneficiary['district_id']) ? (int)$beneficiary['district_id'] : null;

            // Idempotency check: see if an identical follow-up interaction occurred within 5 minutes (prevents duplicate spam on double-clicks / retries)
            $existingFollId = (int) $this->db->scalar(
                'SELECT id FROM application_followups
                  WHERE beneficiary_id = :b_id
                    AND scheme_id = :s_id
                    AND followup_date = :f_date
                    AND status_id = :status_id
                    AND (responsible_user_id = :u_id OR created_by = :u_id2)
                    AND created_at >= DATE_SUB(NOW(), INTERVAL 5 MINUTE)
                  ORDER BY id DESC LIMIT 1',
                [
                    'b_id'      => $beneficiaryId,
                    's_id'      => $schemeId,
                    'f_date'    => $followupDate,
                    'status_id' => $statusId,
                    'u_id'      => $userId,
                    'u_id2'     => $userId,
                ]
            );

            if ($existingFollId > 0) {
                $this->db->run(
                    'UPDATE application_followups SET
                        application_id = COALESCE(:app_id, application_id),
                        followup_type = :f_type,
                        discussion = :discussion,
                        status_id = :status_id,
                        outcome = :outcome,
                        next_followup_date = :next_date,
                        state_id = :state_id,
                        district_id = :district_id,
                        responsible_user_id = :u_id,
                        updated_at = CURRENT_TIMESTAMP
                     WHERE id = :id',
                    [
                        'id'          => $existingFollId,
                        'app_id'      => $applicationId,
                        'f_type'      => $followupType,
                        'discussion'  => $discussion,
                        'status_id'   => $statusId,
                        'outcome'     => $outcome,
                        'next_date'   => $nextFollowupDate,
                        'state_id'    => $stateId,
                        'district_id' => $districtId,
                        'u_id'        => $userId,
                    ]
                );
            } else {
                $this->db->run(
                    'INSERT INTO application_followups (
                        application_id, beneficiary_id, scheme_id, followup_date, followup_type,
                        discussion, status_id, outcome, next_followup_date, responsible_user_id,
                        state_id, district_id, created_by, created_at, updated_at
                     ) VALUES (
                        :app_id, :b_id, :s_id, :f_date, :f_type,
                        :discussion, :status_id, :outcome, :next_date, :u_id,
                        :state_id, :district_id, :created_by, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
                     )',
                    [
                        'app_id'      => $applicationId,
                        'b_id'        => $beneficiaryId,
                        's_id'        => $schemeId,
                        'f_date'      => $followupDate,
                        'f_type'      => $followupType,
                        'discussion'  => $discussion,
                        'status_id'   => $statusId,
                        'outcome'     => $outcome,
                        'next_date'   => $nextFollowupDate,
                        'u_id'        => $userId,
                        'state_id'    => $stateId,
                        'district_id' => $districtId,
                        'created_by'  => $userId,
                    ]
                );
            }

            // If an application exists in beneficiary_scheme_applications, keep it in sync
            if ($applicationId > 0) {
                $appUpdate = [
                    'next_followup_date' => $nextFollowupDate,
                    'status_id'          => $statusId,
                    'updated_at'         => date('Y-m-d H:i:s'),
                ];
                if ($submissionDate) {
                    $appUpdate['submission_date'] = $submissionDate;
                }
                if ($applicationNumber) {
                    $appUpdate['application_number'] = $applicationNumber;
                }
                if ($status === 'Complete') {
                    $appUpdate['benefit_received'] = 1;
                    $appUpdate['benefit_date']     = $benefitReceivedDate;
                    if ($receivedAmount > 0) {
                        $appUpdate['benefit_amount'] = $receivedAmount;
                    }
                }
                $this->db->update('beneficiary_scheme_applications', $appUpdate, ['id' => $applicationId]);

                $this->db->insert('application_status_history', [
                    'application_id' => $applicationId,
                    'from_status_id' => null,
                    'to_status_id'   => $statusId,
                    'remarks'        => 'Updated via mobile follow-up: ' . $discussion,
                    'changed_by'     => $userId,
                ]);
            }

            try {
                Audit::log('Followup', 'Modified', [
                    'entity_type'  => 'BeneficiarySchemeFollowup',
                    'entity_id'    => (int) $record['id'],
                    'entity_label' => sprintf('%s - %s', $beneficiary['beneficiary_code'], $record['scheme_name']),
                    'description'  => sprintf(
                        'Follow-up updated by user #%d: Status=%s, Reason=%s',
                        $userId,
                        $status,
                        $pendingReason ?: 'None'
                    ),
                ]);
            } catch (\Throwable $e) {
                // Non-critical audit logging must never abort transaction
            }

            return [
                'id'                     => (int) $record['id'],
                'followup_id'            => (int) $record['id'],
                'beneficiary_id'         => (int) $record['beneficiary_id'],
                'beneficiary_code'       => $record['beneficiary_code'],
                'beneficiary_name'       => $record['beneficiary_name'],
                'scheme_id'              => (int) $record['scheme_id'],
                'scheme_code'            => $record['scheme_code'],
                'scheme_name'            => $record['scheme_name'],
                'application_id'         => $record['application_id'] ? (int) $record['application_id'] : null,
                'status'                 => $record['status'],
                'pending_reason'         => $record['pending_reason'],
                'document_issue'         => $record['document_type_id'] ? [
                    'document_type_id' => (int) $record['document_type_id'],
                    'document_name'    => $record['document_name'],
                    'document_code'    => $record['document_code'],
                    'issue_type'       => $record['document_issue_type'],
                    'description'      => $record['document_issue_description'],
                    'recorded_date'    => $record['document_issue_date'],
                ] : null,
                'application_number'     => $record['application_number'],
                'submission_date'        => $record['submission_date'],
                'benefit_received_date'  => $record['benefit_received_date'],
                'received_amount'        => (float) ($record['received_amount'] ?? 0.00),
                'next_followup_date'     => $record['next_followup_date'],
                'notes'                  => $record['notes'],
                'field_user_id'          => (int) $record['field_user_id'],
                'last_updated_by'        => $record['updated_by_name'],
                'updated_at'             => $record['updated_at'],
            ];
        });
    }

    /**
     * Active document types list for populating dropdowns during document issue recording.
     */
    public function documentTypes(): array
    {
        return $this->db->select(
            'SELECT id, code, name, category, description, requires_number, validity_required
               FROM document_types
              WHERE is_active = 1
              ORDER BY category ASC, sort_order ASC, name ASC'
        );
    }

    /**
     * Fetch required and optional documents for a specific scheme.
     */
    public function schemeDocuments(int $schemeId): array
    {
        return $this->db->select(
            'SELECT
                sd.id AS scheme_document_id,
                sd.is_mandatory,
                sd.validity_required,
                sd.remarks,
                dt.id AS document_type_id,
                dt.code AS document_code,
                dt.name AS document_name,
                dt.category,
                dt.description
             FROM scheme_documents sd
             INNER JOIN document_types dt ON dt.id = sd.document_type_id
            WHERE sd.scheme_id = :scheme_id
            ORDER BY sd.is_mandatory DESC, sd.sort_order ASC, dt.name ASC',
            ['scheme_id' => $schemeId]
        );
    }

    /**
     * Validate date string format (YYYY-MM-DD), gracefully handling ISO 8601 strings and datetimes.
     */
    private function validateDate(mixed $dateStr, string $fieldLabel, bool $allowFuture = true): string
    {
        if (empty($dateStr)) {
            throw new \InvalidArgumentException("{$fieldLabel} cannot be empty.");
        }
        $dateStr = trim((string)$dateStr);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $dateStr, $matches)) {
            $dateStr = $matches[1];
        } else {
            $ts = strtotime($dateStr);
            if ($ts !== false) {
                $dateStr = date('Y-m-d', $ts);
            } else {
                throw new \InvalidArgumentException("{$fieldLabel} must be a valid date in YYYY-MM-DD format.");
            }
        }

        $y = (int) substr($dateStr, 0, 4);
        $m = (int) substr($dateStr, 5, 2);
        $d = (int) substr($dateStr, 8, 2);

        if (!checkdate($m, $d, $y)) {
            throw new \InvalidArgumentException("{$fieldLabel} contains an invalid calendar date.");
        }

        if (!$allowFuture && $dateStr > date('Y-m-d')) {
            throw new \InvalidArgumentException("{$fieldLabel} cannot be a future date.");
        }

        return $dateStr;
    }

    /**
     * Fetch mobile-consistent Already Applied Schemes checklist state for a beneficiary.
     * Displays ONLY 100% Eligible schemes (Potentially Eligible, Needs Verification, Not Eligible excluded).
     */
    public function alreadyAppliedState(int $beneficiaryId): array
    {
        $selectExtra = $this->hasSurveyCompletionColumns()
            ? ', b.already_applied_survey_completed, b.already_applied_survey_at, b.already_applied_survey_by'
            : '';

        $beneficiary = $this->db->selectOne(
            "SELECT b.id, b.beneficiary_code, b.name, b.field_user_id, b.state_id, b.district_id, b.last_matched_at{$selectExtra}
               FROM beneficiaries b
              WHERE b.id = :id AND b.deleted_at IS NULL
              LIMIT 1",
            ['id' => $beneficiaryId]
        );
        if (!$beneficiary) {
            throw new \RuntimeException('Beneficiary not found.');
        }

        // Only 100% Eligible schemes are included in the Already Applied checklist.
        // Deduplicate by scheme_id so child-level matches map 1:1 to mobile_scheme_followups (beneficiary_id, scheme_id).
        $eligibleRows = $this->db->select(
            "SELECT m.scheme_id, m.member_id, m.member_name, m.eligibility_status, m.match_percent,
                    s.scheme_code, s.name AS scheme_name, s.short_name, s.scheme_level, s.priority_id,
                    th.name AS theme_name, th.color AS theme_color
               FROM beneficiary_scheme_matches m
               JOIN schemes s ON s.id = m.scheme_id
               LEFT JOIN scheme_themes th ON th.id = s.theme_id
              WHERE m.beneficiary_id = :b_id
                AND m.is_dismissed = 0
                AND m.eligibility_status = 'Eligible'
                AND s.deleted_at IS NULL
              ORDER BY
                CASE WHEN s.priority_id IS NULL THEN 1 ELSE 0 END ASC,
                s.priority_id ASC,
                s.id ASC,
                m.member_id ASC",
            ['b_id' => $beneficiaryId]
        );

        $msfRows = $this->db->select(
            'SELECT scheme_id, application_id, status, pending_reason, benefit_received_date, received_amount, notes, updated_at
               FROM mobile_scheme_followups
              WHERE beneficiary_id = :b_id',
            ['b_id' => $beneficiaryId]
        );
        $msfByScheme = [];
        foreach ($msfRows as $r) {
            $msfByScheme[(int)$r['scheme_id']] = $r;
        }

        $benefitRows = $this->db->select(
            'SELECT scheme_id, id, received_date, amount
               FROM benefits_received
              WHERE beneficiary_id = :b_id',
            ['b_id' => $beneficiaryId]
        );
        $benefitByScheme = [];
        foreach ($benefitRows as $r) {
            $benefitByScheme[(int)$r['scheme_id']] = $r;
        }

        $appRows = $this->db->select(
            'SELECT a.id, a.scheme_id, a.status_id, a.benefit_received, a.benefit_amount, st.code AS status_code, st.name AS status_name
               FROM beneficiary_scheme_applications a
               LEFT JOIN application_statuses st ON st.id = a.status_id
              WHERE a.beneficiary_id = :b_id AND a.deleted_at IS NULL',
            ['b_id' => $beneficiaryId]
        );
        $appByScheme = [];
        foreach ($appRows as $r) {
            $appByScheme[(int)$r['scheme_id']] = $r;
        }

        $schemesById = [];
        foreach ($eligibleRows as $row) {
            $sid = (int)$row['scheme_id'];
            if (!isset($schemesById[$sid])) {
                $schemesById[$sid] = [
                    'scheme_id'     => $sid,
                    'scheme_code'   => $row['scheme_code'],
                    'scheme_name'   => $row['scheme_name'],
                    'short_name'    => $row['short_name'],
                    'scheme_level'  => $row['scheme_level'],
                    'theme_name'    => $row['theme_name'],
                    'theme_color'   => $row['theme_color'],
                    'child_names'   => [],
                ];
            }
            if (!empty($row['member_id']) && !empty($row['member_name'])) {
                $schemesById[$sid]['child_names'][] = $row['member_name'];
            }
        }

        $checklist = [];
        $selectedIds = [];
        $lockedIds = [];

        foreach ($schemesById as $sid => $item) {
            $msf = $msfByScheme[$sid] ?? null;
            $ben = $benefitByScheme[$sid] ?? null;
            $app = $appByScheme[$sid] ?? null;

            $notesTrimmed = trim((string)($msf['notes'] ?? ''));
            $msfIsAlreadyApplied = $msf !== null
                && $msf['status'] === 'Complete'
                && $notesTrimmed === self::ALREADY_APPLIED_NOTES
                && (float)($msf['received_amount'] ?? 0) == 0.0;

            $isGenuineBenefit = false;
            $lockedReason = null;

            if ($ben !== null) {
                $isGenuineBenefit = true;
                $lockedReason = 'Benefit received record exists';
            } elseif ($msf !== null && $msf['status'] === 'Complete' && !$msfIsAlreadyApplied) {
                $isGenuineBenefit = true;
                $lockedReason = ((float)($msf['received_amount'] ?? 0) > 0)
                    ? 'Benefit amount already recorded'
                    : 'Scheme already completed in follow-up';
            } elseif ($app !== null && (int)$app['benefit_received'] === 1 && !$msfIsAlreadyApplied) {
                $isGenuineBenefit = true;
                $lockedReason = 'Application marked Benefit Received';
            } elseif ($app !== null && !empty($app['benefit_amount']) && (float)$app['benefit_amount'] > 0) {
                $isGenuineBenefit = true;
                $lockedReason = 'Application benefit amount recorded';
            }

            $isAlreadyApplied = !$isGenuineBenefit && $msfIsAlreadyApplied;

            if ($isAlreadyApplied) {
                $selectedIds[] = $sid;
            }
            if ($isGenuineBenefit) {
                $lockedIds[] = $sid;
            }

            $item['child_names'] = array_values(array_unique($item['child_names']));
            $item['is_already_applied'] = $isAlreadyApplied;
            $item['is_locked'] = $isGenuineBenefit;
            $item['locked_reason'] = $lockedReason;
            $item['followup_status'] = $msf['status'] ?? null;
            $item['benefit_received_date'] = $msf['benefit_received_date'] ?? null;
            $checklist[] = $item;
        }

        // Determine survey_completed flag (column if migrated, else audit log fallback, or existing mobile selections)
        $surveyCompleted = false;
        $surveyCompletedAt = null;
        if ($this->hasSurveyCompletionColumns()) {
            $surveyCompleted = (int)($beneficiary['already_applied_survey_completed'] ?? 0) === 1;
            $surveyCompletedAt = $beneficiary['already_applied_survey_at'] ?? null;
        } else {
            $auditRow = $this->db->selectOne(
                "SELECT created_at FROM audit_logs
                  WHERE entity_type = 'AlreadyAppliedSurvey' AND entity_id = :b_id
                  ORDER BY id DESC LIMIT 1",
                ['b_id' => $beneficiaryId]
            );
            if ($auditRow) {
                $surveyCompleted = true;
                $surveyCompletedAt = $auditRow['created_at'];
            }
        }

        // Backward compatibility with Mobile app (which sets Complete rows without setting survey_completed column)
        if (!$surveyCompleted && count($selectedIds) > 0) {
            $surveyCompleted = true;
        }

        return [
            'beneficiary_id'            => $beneficiaryId,
            'survey_completed'          => $surveyCompleted,
            'survey_completed_at'       => $surveyCompletedAt,
            'eligible_schemes'          => $checklist,
            'selected_scheme_ids'       => $selectedIds,
            'locked_scheme_ids'         => $lockedIds,
            'eligible_count'            => count($checklist),
            'already_applied_count'     => count($selectedIds),
            'actionable_eligible_count' => max(0, count($checklist) - count($selectedIds) - count($lockedIds)),
        ];
    }

    /**
     * Save Web Admin Already Applied Schemes selection idempotently.
     * - Stores new selections identically to Mobile in mobile_scheme_followups
     *   (status = 'Complete', notes = 'Already applied prior to enrollment', received_amount = 0.00).
     * - Safely reverts unselected previously-applied schemes back to Pending ('Not applied yet', next_followup_date = NULL).
     * - Never overwrites genuine benefit-received records or creates duplicate application_followups history.
     * - Saves server-side survey completion even when 0 schemes are selected.
     */
    public function syncAlreadyAppliedSchemes(int $beneficiaryId, array $selectedSchemeIds, int $actorUserId): array
    {
        $beneficiary = $this->db->selectOne(
            'SELECT id, beneficiary_code, name, field_user_id, state_id, district_id
               FROM beneficiaries
              WHERE id = :id AND deleted_at IS NULL
              LIMIT 1',
            ['id' => $beneficiaryId]
        );
        if (!$beneficiary) {
            throw new \RuntimeException('Beneficiary not found.');
        }

        $requestedIds = array_values(array_unique(array_filter(
            array_map('intval', $selectedSchemeIds),
            static fn(int $id): bool => $id > 0
        )));

        $currentState = $this->alreadyAppliedState($beneficiaryId);
        $validEligibleIds = array_column($currentState['eligible_schemes'], 'scheme_id');
        $lockedIds = $currentState['locked_scheme_ids'];
        $currentlyAppliedIds = $currentState['selected_scheme_ids'];

        $allowedSelectedIds = array_values(array_diff(
            array_intersect($requestedIds, $validEligibleIds),
            $lockedIds
        ));

        $toAdd = array_values(array_diff($allowedSelectedIds, $currentlyAppliedIds));
        $toRemove = array_values(array_diff($currentlyAppliedIds, $allowedSelectedIds));

        $today = date('Y-m-d');
        $stateId = !empty($beneficiary['state_id']) ? (int)$beneficiary['state_id'] : null;
        $districtId = !empty($beneficiary['district_id']) ? (int)$beneficiary['district_id'] : null;
        $responsibleUserId = !empty($beneficiary['field_user_id']) ? (int)$beneficiary['field_user_id'] : $actorUserId;

        $this->db->transaction(function () use (
            $beneficiaryId, $actorUserId, $responsibleUserId, $stateId, $districtId, $today,
            $toAdd, $toRemove
        ) {
            // 1. Mark newly checked schemes as Complete / Already applied prior to enrollment
            foreach ($toAdd as $schemeId) {
                $existingAppId = (int)$this->db->scalar(
                    'SELECT id FROM beneficiary_scheme_applications
                      WHERE beneficiary_id = :b_id AND scheme_id = :s_id AND deleted_at IS NULL
                      ORDER BY id DESC LIMIT 1',
                    ['b_id' => $beneficiaryId, 's_id' => $schemeId]
                );
                $applicationId = $existingAppId > 0 ? $existingAppId : null;

                $this->db->run(
                    "INSERT INTO mobile_scheme_followups (
                        beneficiary_id, scheme_id, application_id, status, pending_reason,
                        document_type_id, document_issue_type, document_issue_description, document_issue_date,
                        benefit_received_date, received_amount, next_followup_date, notes, field_user_id
                     ) VALUES (
                        :b_id, :s_id, :app_id, 'Complete', NULL,
                        NULL, NULL, NULL, NULL,
                        :ben_date, 0.00, NULL, :notes, :user_id
                     ) ON DUPLICATE KEY UPDATE
                        application_id = COALESCE(VALUES(application_id), application_id),
                        status = 'Complete',
                        pending_reason = NULL,
                        document_type_id = NULL,
                        document_issue_type = NULL,
                        document_issue_description = NULL,
                        document_issue_date = NULL,
                        benefit_received_date = VALUES(benefit_received_date),
                        received_amount = 0.00,
                        next_followup_date = NULL,
                        notes = VALUES(notes),
                        field_user_id = VALUES(field_user_id),
                        updated_at = CURRENT_TIMESTAMP",
                    [
                        'b_id'     => $beneficiaryId,
                        's_id'     => $schemeId,
                        'app_id'   => $applicationId,
                        'ben_date' => $today,
                        'notes'    => self::ALREADY_APPLIED_NOTES,
                        'user_id'  => $actorUserId,
                    ]
                );

                // Sync Web Admin follow-up log without overwriting genuine beneficiary_scheme_applications
                // and without duplicating application_followups rows for the same day/status.
                $this->upsertDailyApplicationFollowup(
                    $beneficiaryId,
                    $schemeId,
                    $applicationId,
                    $today,
                    'Home Visit',
                    'Already applied prior to enrollment (recorded via Web Admin). Notes: ' . self::ALREADY_APPLIED_NOTES,
                    10, // BENEFIT_RECEIVED (matches MobileFollowupService::recordFollowup mapping)
                    'Resolved',
                    null,
                    $responsibleUserId,
                    $actorUserId,
                    $stateId,
                    $districtId
                );
            }

            // 2. Safely revert unchecked previously-applied schemes back to Pending (next_followup_date = NULL)
            foreach ($toRemove as $schemeId) {
                $existingRow = $this->db->selectOne(
                    'SELECT id, application_id, status, received_amount, notes
                       FROM mobile_scheme_followups
                      WHERE beneficiary_id = :b_id AND scheme_id = :s_id
                      LIMIT 1',
                    ['b_id' => $beneficiaryId, 's_id' => $schemeId]
                );

                // Double-check genuine-benefit guard before touching row
                if (!$existingRow
                    || $existingRow['status'] !== 'Complete'
                    || trim((string)($existingRow['notes'] ?? '')) !== self::ALREADY_APPLIED_NOTES
                    || (float)($existingRow['received_amount'] ?? 0) != 0.0) {
                    continue;
                }

                $this->db->run(
                    "UPDATE mobile_scheme_followups
                        SET status = 'Pending',
                            pending_reason = 'Not applied yet',
                            benefit_received_date = NULL,
                            received_amount = 0.00,
                            next_followup_date = NULL,
                            notes = :cleared_notes,
                            field_user_id = :user_id,
                            updated_at = CURRENT_TIMESTAMP
                      WHERE id = :id
                        AND status = 'Complete'
                        AND received_amount = 0.00
                        AND notes = :already_notes",
                    [
                        'id'            => (int)$existingRow['id'],
                        'cleared_notes' => self::ALREADY_APPLIED_CLEARED_NOTES,
                        'user_id'       => $actorUserId,
                        'already_notes' => self::ALREADY_APPLIED_NOTES,
                    ]
                );

                $appId = !empty($existingRow['application_id']) ? (int)$existingRow['application_id'] : null;

                // Preserve existing follow-up history; record/update today's reversal entry cleanly as Pending
                $this->upsertDailyApplicationFollowup(
                    $beneficiaryId,
                    $schemeId,
                    $appId,
                    $today,
                    'Phone Call',
                    'Already-applied selection removed via Web Admin; scheme returned to pending follow-up.',
                    4, // READY_TO_APPLY
                    'Pending',
                    null,
                    $responsibleUserId,
                    $actorUserId,
                    $stateId,
                    $districtId
                );
            }

            // 3. Persist server-side survey completion (supports zero selections!)
            if ($this->hasSurveyCompletionColumns()) {
                $this->db->execute(
                    'UPDATE beneficiaries
                        SET already_applied_survey_completed = 1,
                            already_applied_survey_at = NOW(),
                            already_applied_survey_by = :user_id
                      WHERE id = :id',
                    ['user_id' => $actorUserId, 'id' => $beneficiaryId]
                );
            }
        });

        // Audit trail (also acts as zero-selection fallback prior to migration execution)
        if ($toAdd !== [] || $toRemove !== [] || !$currentState['survey_completed']) {
            try {
                Audit::log('Matching', 'Modified', [
                    'entity_type'  => 'AlreadyAppliedSurvey',
                    'entity_id'    => $beneficiaryId,
                    'entity_label' => $beneficiary['beneficiary_code'] . ' - ' . $beneficiary['name'],
                    'description'  => sprintf(
                        'Already-applied schemes survey saved (%d selected, %d added, %d unselected).',
                        count($allowedSelectedIds),
                        count($toAdd),
                        count($toRemove)
                    ),
                    'new_values'   => [
                        'selected_scheme_ids' => $allowedSelectedIds,
                        'added_scheme_ids'    => $toAdd,
                        'removed_scheme_ids'  => $toRemove,
                    ],
                ]);
            } catch (\Throwable $e) {
                // Non-critical audit log failure should not break workflow
            }
        }

        $updatedState = $this->alreadyAppliedState($beneficiaryId);
        $updatedState['added_count'] = count($toAdd);
        $updatedState['removed_count'] = count($toRemove);
        return $updatedState;
    }

    /**
     * Upsert today's application_followups record for a beneficiary-scheme-status combination
     * so repeated submissions or same-day toggles never create duplicate history rows.
     */
    private function upsertDailyApplicationFollowup(
        int $beneficiaryId,
        int $schemeId,
        ?int $applicationId,
        string $followupDate,
        string $followupType,
        string $discussion,
        int $statusId,
        string $outcome,
        ?string $nextFollowupDate,
        int $responsibleUserId,
        int $actorUserId,
        ?int $stateId,
        ?int $districtId
    ): void {
        $existingId = (int)$this->db->scalar(
            'SELECT id FROM application_followups
              WHERE beneficiary_id = :b_id
                AND scheme_id = :s_id
                AND followup_date = :f_date
                AND status_id = :status_id
              ORDER BY id DESC LIMIT 1',
            [
                'b_id'      => $beneficiaryId,
                's_id'      => $schemeId,
                'f_date'    => $followupDate,
                'status_id' => $statusId,
            ]
        );

        if ($existingId > 0) {
            $this->db->run(
                'UPDATE application_followups SET
                    application_id = COALESCE(:app_id, application_id),
                    followup_type = :f_type,
                    discussion = :discussion,
                    outcome = :outcome,
                    next_followup_date = :next_date,
                    responsible_user_id = :resp_id,
                    state_id = :state_id,
                    district_id = :district_id,
                    updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id',
                [
                    'id'          => $existingId,
                    'app_id'      => $applicationId,
                    'f_type'      => $followupType,
                    'discussion'  => $discussion,
                    'outcome'     => $outcome,
                    'next_date'   => $nextFollowupDate,
                    'resp_id'     => $responsibleUserId,
                    'state_id'    => $stateId,
                    'district_id' => $districtId,
                ]
            );
            return;
        }

        $this->db->run(
            'INSERT INTO application_followups (
                application_id, beneficiary_id, scheme_id, followup_date, followup_type,
                discussion, status_id, outcome, next_followup_date, responsible_user_id,
                state_id, district_id, created_by, created_at, updated_at
             ) VALUES (
                :app_id, :b_id, :s_id, :f_date, :f_type,
                :discussion, :status_id, :outcome, :next_date, :resp_id,
                :state_id, :district_id, :created_by, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
             )',
            [
                'app_id'      => $applicationId,
                'b_id'        => $beneficiaryId,
                's_id'        => $schemeId,
                'f_date'      => $followupDate,
                'f_type'      => $followupType,
                'discussion'  => $discussion,
                'status_id'   => $statusId,
                'outcome'     => $outcome,
                'next_date'   => $nextFollowupDate,
                'resp_id'     => $responsibleUserId,
                'state_id'    => $stateId,
                'district_id' => $districtId,
                'created_by'  => $actorUserId,
            ]
        );
    }
}
