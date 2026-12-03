<?php
namespace JanKavach\Models;

use JanKavach\Core\Auth;
use JanKavach\Core\Model;
use JanKavach\Core\Paginator;
use JanKavach\Core\Scope;

/**
 * Follow-up register (specification section 22).
 */
class Followup extends Model
{
    protected string $table = 'application_followups';

    protected array $fillable = [
        'application_id', 'beneficiary_id', 'scheme_id', 'followup_date', 'followup_type',
        'discussion', 'status_id', 'outcome', 'next_followup_date', 'responsible_user_id',
        'state_id', 'district_id',
    ];

    public const SORTS = [
        'date'        => 'f.followup_date',
        'beneficiary' => 'b.name',
        'scheme'      => 's.name',
        'type'        => 'f.followup_type',
        'outcome'     => 'f.outcome',
        'next'        => 'f.next_followup_date',
        'district'    => 'd.name',
        'user'        => 'u.full_name',
    ];

    private const BASE_SELECT =
        'SELECT f.*, b.name AS beneficiary_name, b.beneficiary_code, b.mobile AS beneficiary_mobile,
                s.name AS scheme_name, s.short_name AS scheme_short_name,
                COALESCE(a.application_code, msf.application_number) AS application_code,
                ast.name AS status_name, ast.color AS status_color,
                u.full_name AS responsible_name, cu.full_name AS created_by_name,
                st.name AS state_name, d.name AS district_name
           FROM application_followups f
           JOIN beneficiaries b ON b.id = f.beneficiary_id
           LEFT JOIN schemes s  ON s.id = f.scheme_id
           LEFT JOIN beneficiary_scheme_applications a ON a.id = f.application_id
           LEFT JOIN mobile_scheme_followups msf ON msf.beneficiary_id = f.beneficiary_id AND msf.scheme_id = f.scheme_id
           LEFT JOIN application_statuses ast ON ast.id = f.status_id
           LEFT JOIN users u  ON u.id  = f.responsible_user_id
           LEFT JOIN users cu ON cu.id = f.created_by
           LEFT JOIN states st ON st.id = f.state_id
           LEFT JOIN districts d ON d.id = f.district_id';

    private const BASE_FROM =
        'FROM application_followups f
           JOIN beneficiaries b ON b.id = f.beneficiary_id
           LEFT JOIN schemes s  ON s.id = f.scheme_id
           LEFT JOIN beneficiary_scheme_applications a ON a.id = f.application_id
           LEFT JOIN mobile_scheme_followups msf ON msf.beneficiary_id = f.beneficiary_id AND msf.scheme_id = f.scheme_id
           LEFT JOIN application_statuses ast ON ast.id = f.status_id
           LEFT JOIN users u  ON u.id  = f.responsible_user_id
           LEFT JOIN users cu ON cu.id = f.created_by
           LEFT JOIN states st ON st.id = f.state_id
           LEFT JOIN districts d ON d.id = f.district_id';

    public function paginate(array $filters, int $page, int $perPage, string $sortColumn, string $sortDir, array $queryString = []): Paginator
    {
        [$where, $bindings] = $this->buildFilters($filters);
        $order = $sortColumn . ' ' . ($sortDir === 'DESC' ? 'DESC' : 'ASC') . ', f.id DESC';

        return $this->paginateQuery(self::BASE_SELECT, self::BASE_FROM, $where, $bindings, $order, $page, $perPage, $queryString);
    }

    public function allFiltered(array $filters, string $sortColumn = 'f.followup_date', string $sortDir = 'DESC', int $limit = 20000): array
    {
        [$where, $bindings] = $this->buildFilters($filters);
        return $this->db->select(
            self::BASE_SELECT . " WHERE {$where} ORDER BY {$sortColumn} "
            . ($sortDir === 'DESC' ? 'DESC' : 'ASC') . ' LIMIT ' . (int)$limit,
            $bindings
        );
    }

    private function buildFilters(array $filters): array
    {
        // Follow-up scoping:
        // Super Admin sees all ('1 = 1').
        // State Admin sees their state.
        // District Admin sees their district.
        // Field User sees records where they are responsible/creator OR the beneficiary is theirs.
        $scope = Auth::dataScope();
        $bindings = [];
        $where = ['b.deleted_at IS NULL'];

        switch ($scope) {
            case 'all':
                $where[] = '1 = 1';
                break;
            case 'state':
                $stateId = Auth::stateId();
                if ($stateId) {
                    $where[] = '(f.state_id = :scope_state OR b.state_id = :scope_state2)';
                    $bindings['scope_state'] = $stateId;
                    $bindings['scope_state2'] = $stateId;
                } else {
                    $where[] = '1 = 0';
                }
                break;
            case 'district':
                $districtId = Auth::districtId();
                $stateId = Auth::stateId();
                if ($districtId) {
                    $where[] = '(f.district_id = :scope_dist OR b.district_id = :scope_dist2)';
                    $bindings['scope_dist'] = $districtId;
                    $bindings['scope_dist2'] = $districtId;
                } elseif ($stateId) {
                    $where[] = '(f.state_id = :scope_state OR b.state_id = :scope_state2)';
                    $bindings['scope_state'] = $stateId;
                    $bindings['scope_state2'] = $stateId;
                } else {
                    $where[] = '1 = 0';
                }
                break;
            case 'own':
            default:
                $userId = Auth::id();
                if ($userId) {
                    $where[] = '(b.field_user_id = :scope_u1 OR b.created_by = :scope_u2 OR f.responsible_user_id = :scope_u3 OR f.created_by = :scope_u4)';
                    $bindings['scope_u1'] = $userId;
                    $bindings['scope_u2'] = $userId;
                    $bindings['scope_u3'] = $userId;
                    $bindings['scope_u4'] = $userId;
                } else {
                    $where[] = '1 = 0';
                }
                break;
        }

        if (!empty($filters['search'])) {
            $where[] = '(b.name LIKE :s1 OR b.beneficiary_code LIKE :s2 OR f.discussion LIKE :s3 OR s.name LIKE :s4 OR msf.application_number LIKE :s5 OR a.application_code LIKE :s6)';
            $like = '%' . $filters['search'] . '%';
            foreach (['s1', 's2', 's3', 's4', 's5', 's6'] as $k) {
                $bindings[$k] = $like;
            }
        }
        foreach ([
            'state_id'       => 'f.state_id',
            'district_id'    => 'f.district_id',
            'scheme_id'      => 'f.scheme_id',
            'beneficiary_id' => 'f.beneficiary_id',
            'application_id' => 'f.application_id',
            'status_id'      => 'f.status_id',
            'responsible_user_id' => 'f.responsible_user_id',
        ] as $key => $column) {
            if (!empty($filters[$key])) {
                $where[] = "{$column} = :f_{$key}";
                $bindings['f_' . $key] = (int)$filters[$key];
            }
        }
        if (!empty($filters['followup_type'])) {
            $where[] = 'f.followup_type = :f_type';
            $bindings['f_type'] = $filters['followup_type'];
        }
        if (!empty($filters['outcome'])) {
            $where[] = 'f.outcome = :f_outcome';
            $bindings['f_outcome'] = $filters['outcome'];
        }
        if (!empty($filters['date_from'])) {
            $where[] = 'f.followup_date >= :f_from';
            $bindings['f_from'] = $filters['date_from'];
        }
        if (!empty($filters['date_to'])) {
            $where[] = 'f.followup_date <= :f_to';
            $bindings['f_to'] = $filters['date_to'];
        }
        if (!empty($filters['due'])) {
            $where[] = match ($filters['due']) {
                'overdue'  => 'f.next_followup_date < CURDATE()',
                'today'    => 'f.next_followup_date = CURDATE()',
                'upcoming' => 'f.next_followup_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)',
                default    => '1 = 1',
            };
        }

        return [implode(' AND ', $where), $bindings];
    }

    public function findDetailed(int $id): ?array
    {
        return $this->db->selectOne(self::BASE_SELECT . ' WHERE f.id = :id', ['id' => $id]);
    }

    /**
     * Follow-ups pending across the scoped geography, bucketed for the
     * dashboard: overdue / today / upcoming.
     */
    public function dueSummary(array $filters = []): array
    {
        // Web-entered follow-ups are stored on applications. Mobile follow-ups
        // are stored separately in mobile_scheme_followups. Count both sources
        // so records submitted by the mobile app appear on the web dashboard.
        [$scopeSql, $bindings] = Scope::clause('b');
        $where = [$scopeSql, 'a.deleted_at IS NULL', 'b.deleted_at IS NULL',
                  'a.next_followup_date IS NOT NULL', 'a.benefit_received = 0',
                  "NOT EXISTS (SELECT 1 FROM mobile_scheme_followups msf_done WHERE msf_done.beneficiary_id = a.beneficiary_id AND msf_done.scheme_id = a.scheme_id AND msf_done.status = 'Complete')"];

        if (!empty($filters['state_id'])) {
            $where[] = 'a.state_id = :d_state';
            $bindings['d_state'] = (int)$filters['state_id'];
        }
        if (!empty($filters['district_id'])) {
            $where[] = 'a.district_id = :d_district';
            $bindings['d_district'] = (int)$filters['district_id'];
        }

        $webRow = $this->db->selectOne(
            'SELECT
                SUM(CASE WHEN a.next_followup_date < CURDATE() THEN 1 ELSE 0 END) AS overdue,
                SUM(CASE WHEN a.next_followup_date = CURDATE() THEN 1 ELSE 0 END) AS today,
                SUM(CASE WHEN a.next_followup_date > CURDATE()
                          AND a.next_followup_date <= DATE_ADD(CURDATE(), INTERVAL 7 DAY) THEN 1 ELSE 0 END) AS upcoming,
                COUNT(*) AS total
             FROM beneficiary_scheme_applications a
             JOIN beneficiaries b ON b.id = a.beneficiary_id
             WHERE ' . implode(' AND ', $where),
            $bindings
        ) ?: [];

        [$mobileScopeSql, $mobileBindings] = Scope::clause('mb');
        $mobileWhere = [
            $mobileScopeSql,
            'mb.deleted_at IS NULL',
            "msf.status = 'Pending'",
            'msf.application_id IS NULL',
            'NOT EXISTS (SELECT 1 FROM beneficiary_scheme_applications a2 WHERE a2.beneficiary_id = msf.beneficiary_id AND a2.scheme_id = msf.scheme_id AND a2.deleted_at IS NULL)',
        ];
        if (!empty($filters['state_id'])) {
            $mobileWhere[] = 'mb.state_id = :m_state';
            $mobileBindings['m_state'] = (int)$filters['state_id'];
        }
        if (!empty($filters['district_id'])) {
            $mobileWhere[] = 'mb.district_id = :m_district';
            $mobileBindings['m_district'] = (int)$filters['district_id'];
        }

        $mobileRow = $this->db->selectOne(
            'SELECT
                SUM(CASE WHEN msf.next_followup_date IS NOT NULL AND msf.next_followup_date < CURDATE() THEN 1 ELSE 0 END) AS overdue,
                SUM(CASE WHEN msf.next_followup_date IS NOT NULL AND msf.next_followup_date = CURDATE() THEN 1 ELSE 0 END) AS today,
                SUM(CASE WHEN msf.next_followup_date IS NOT NULL AND msf.next_followup_date > CURDATE()
                          AND msf.next_followup_date <= DATE_ADD(CURDATE(), INTERVAL 7 DAY) THEN 1 ELSE 0 END) AS upcoming,
                COUNT(*) AS total
             FROM mobile_scheme_followups msf
             JOIN beneficiaries mb ON mb.id = msf.beneficiary_id
             WHERE ' . implode(' AND ', $mobileWhere),
            $mobileBindings
        ) ?: [];

        return [
            'overdue'  => (int)($webRow['overdue'] ?? 0) + (int)($mobileRow['overdue'] ?? 0),
            'today'    => (int)($webRow['today'] ?? 0) + (int)($mobileRow['today'] ?? 0),
            'upcoming' => (int)($webRow['upcoming'] ?? 0) + (int)($mobileRow['upcoming'] ?? 0),
            'total'    => (int)($webRow['total'] ?? 0) + (int)($mobileRow['total'] ?? 0),
        ];
    }

    /** The actual applications/mobile scheme follow-ups needing attention. */
    public function dueList(string $bucket = 'overdue', int $limit = 10, array $filters = []): array
    {
        [$scopeSql, $bindings] = Scope::clause('b');
        $where = [$scopeSql, 'a.deleted_at IS NULL', 'b.deleted_at IS NULL',
                  'a.next_followup_date IS NOT NULL', 'a.benefit_received = 0',
                  "NOT EXISTS (SELECT 1 FROM mobile_scheme_followups msf_done WHERE msf_done.beneficiary_id = a.beneficiary_id AND msf_done.scheme_id = a.scheme_id AND msf_done.status = 'Complete')"];
        $where[] = match ($bucket) {
            'today'    => 'a.next_followup_date = CURDATE()',
            'upcoming' => 'a.next_followup_date > CURDATE() AND a.next_followup_date <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)',
            default    => 'a.next_followup_date < CURDATE()',
        };
        if (!empty($filters['state_id'])) {
            $where[] = 'a.state_id = :l_state';
            $bindings['l_state'] = (int)$filters['state_id'];
        }
        if (!empty($filters['district_id'])) {
            $where[] = 'a.district_id = :l_district';
            $bindings['l_district'] = (int)$filters['district_id'];
        }

        $webRows = $this->db->select(
            'SELECT a.id, a.application_code, a.next_followup_date,
                    DATEDIFF(CURDATE(), a.next_followup_date) AS days_overdue,
                    b.id AS beneficiary_id, b.name AS beneficiary_name, b.mobile,
                    COALESCE(s.short_name, s.name) AS scheme_name,
                    ast.name AS status_name, ast.color AS status_color,
                    d.name AS district_name, u.full_name AS assigned_to_name,
                    CONCAT("/applications/", a.id) AS detail_url
               FROM beneficiary_scheme_applications a
               JOIN beneficiaries b ON b.id = a.beneficiary_id
               JOIN schemes s ON s.id = a.scheme_id
               JOIN application_statuses ast ON ast.id = a.status_id
               LEFT JOIN districts d ON d.id = a.district_id
               LEFT JOIN users u ON u.id = a.assigned_to
              WHERE ' . implode(' AND ', $where) . '
              ORDER BY a.next_followup_date ASC LIMIT ' . (int)$limit,
            $bindings
        );

        // Mobile app stores its follow-up register in mobile_scheme_followups,
        // not beneficiary_scheme_applications. Read that table as well.
        [$mobileScopeSql, $mobileBindings] = Scope::clause('mb');
        $mobileWhere = [
            $mobileScopeSql,
            'mb.deleted_at IS NULL',
            "msf.status = 'Pending'",
            'msf.next_followup_date IS NOT NULL',
            'msf.application_id IS NULL',
            'NOT EXISTS (SELECT 1 FROM beneficiary_scheme_applications a2 WHERE a2.beneficiary_id = msf.beneficiary_id AND a2.scheme_id = msf.scheme_id AND a2.deleted_at IS NULL)',
        ];
        $mobileWhere[] = match ($bucket) {
            'today' => 'msf.next_followup_date = CURDATE()',
            'upcoming' => 'msf.next_followup_date > CURDATE() AND msf.next_followup_date <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)',
            default => 'msf.next_followup_date < CURDATE()',
        };
        if (!empty($filters['state_id'])) {
            $mobileWhere[] = 'mb.state_id = :ml_state';
            $mobileBindings['ml_state'] = (int)$filters['state_id'];
        }
        if (!empty($filters['district_id'])) {
            $mobileWhere[] = 'mb.district_id = :ml_district';
            $mobileBindings['ml_district'] = (int)$filters['district_id'];
        }

        $mobileRows = $this->db->select(
            'SELECT mb.id AS id, msf.application_number AS application_code,
                    msf.next_followup_date,
                    DATEDIFF(CURDATE(), msf.next_followup_date) AS days_overdue,
                    mb.id AS beneficiary_id, mb.name AS beneficiary_name, mb.mobile,
                    COALESCE(s.short_name, s.name) AS scheme_name,
                    msf.status AS status_name, "#f0ad4e" AS status_color,
                    d.name AS district_name, u.full_name AS assigned_to_name,
                    CONCAT("/beneficiaries/", mb.id) AS detail_url
               FROM mobile_scheme_followups msf
               JOIN beneficiaries mb ON mb.id = msf.beneficiary_id
               JOIN schemes s ON s.id = msf.scheme_id
               LEFT JOIN districts d ON d.id = mb.district_id
               LEFT JOIN users u ON u.id = msf.field_user_id
              WHERE ' . implode(' AND ', $mobileWhere) . '
              ORDER BY msf.next_followup_date ASC LIMIT ' . (int)$limit,
            $mobileBindings
        );

        $rows = array_merge($webRows, $mobileRows);
        usort($rows, static function (array $left, array $right): int {
            return strcmp((string)$left['next_followup_date'], (string)$right['next_followup_date']);
        });
        return array_slice($rows, 0, max(1, $limit));
    }

    /**
     * Save a follow-up, and push the linked application's status and next
     * follow-up date forward so the two never disagree.
     */
    public function record(array $data, ?int $userId): int
    {
        return $this->db->transaction(function () use ($data, $userId) {
            $data['created_by'] = $userId;
            $id = $this->db->insert($this->table, $this->filterFillable($data) + ['created_by' => $userId]);

            if (!empty($data['application_id'])) {
                $update = ['next_followup_date' => $data['next_followup_date'] ?? null];
                if (!empty($data['status_id'])) {
                    $update['status_id'] = (int)$data['status_id'];
                }
                $this->db->update('beneficiary_scheme_applications', $update, ['id' => (int)$data['application_id']]);

                if (!empty($data['status_id'])) {
                    $this->db->insert('application_status_history', [
                        'application_id' => (int)$data['application_id'],
                        'from_status_id' => null,
                        'to_status_id'   => (int)$data['status_id'],
                        'remarks'        => 'Updated during follow-up on ' . ($data['followup_date'] ?? date('Y-m-d')),
                        'changed_by'     => $userId,
                    ]);
                }
            }

            // Keep mobile_scheme_followups in sync with web follow-up entries
            $beneficiaryId = !empty($data['beneficiary_id']) ? (int)$data['beneficiary_id'] : 0;
            $schemeId = !empty($data['scheme_id']) ? (int)$data['scheme_id'] : 0;
            if ($beneficiaryId > 0 && empty($schemeId) && !empty($data['application_id'])) {
                $schemeId = (int)$this->db->scalar(
                    'SELECT scheme_id FROM beneficiary_scheme_applications WHERE id = :id',
                    ['id' => (int)$data['application_id']]
                );
            }

            if ($beneficiaryId > 0 && $schemeId > 0) {
                $statusId = !empty($data['status_id']) ? (int)$data['status_id'] : null;
                $mobileStatus = 'Pending';
                $pendingReason = 'Application pending';
                $benefitReceivedDate = null;
                if ($statusId === 10) {
                    $mobileStatus = 'Complete';
                    $pendingReason = null;
                    $benefitReceivedDate = $data['followup_date'] ?? date('Y-m-d');
                } elseif ($statusId === 6) {
                    $mobileStatus = 'Applied';
                    $pendingReason = null;
                } elseif ($statusId === 3) {
                    $mobileStatus = 'Pending';
                    $pendingReason = 'Document issue';
                }

                $appId = !empty($data['application_id']) ? (int)$data['application_id'] : null;
                $nextDate = !empty($data['next_followup_date']) ? $data['next_followup_date'] : null;
                $notes = !empty($data['discussion']) ? $data['discussion'] : null;

                $this->db->run(
                    "INSERT INTO mobile_scheme_followups (
                        beneficiary_id, scheme_id, application_id, status, pending_reason,
                        benefit_received_date, next_followup_date, notes, field_user_id
                     ) VALUES (
                        :b_id, :s_id, :app_id, :status, :pending_reason,
                        :ben_date, :next_date, :notes, :user_id
                     ) ON DUPLICATE KEY UPDATE
                        application_id = COALESCE(VALUES(application_id), application_id),
                        status = VALUES(status),
                        pending_reason = VALUES(pending_reason),
                        benefit_received_date = COALESCE(VALUES(benefit_received_date), benefit_received_date),
                        next_followup_date = VALUES(next_followup_date),
                        notes = COALESCE(VALUES(notes), notes),
                        field_user_id = COALESCE(VALUES(field_user_id), field_user_id),
                        updated_at = CURRENT_TIMESTAMP",
                    [
                        'b_id'           => $beneficiaryId,
                        's_id'           => $schemeId,
                        'app_id'         => $appId,
                        'status'         => $mobileStatus,
                        'pending_reason' => $pendingReason,
                        'ben_date'       => $benefitReceivedDate,
                        'next_date'      => $nextDate,
                        'notes'          => $notes,
                        'user_id'        => $userId,
                    ]
                );
            }
            return $id;
        });
    }

    public function types(): array
    {
        return ['Phone Call', 'Home Visit', 'Department Visit', 'Document Collection',
                'SMS/WhatsApp', 'Camp', 'Other'];
    }

    public function outcomes(): array
    {
        return ['Resolved', 'Pending', 'Escalated', 'Not Reachable', 'Rescheduled'];
    }
}
