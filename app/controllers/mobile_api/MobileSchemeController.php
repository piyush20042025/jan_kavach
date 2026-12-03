<?php

namespace JanKavach\Controllers\mobile_api;

use JanKavach\Core\Controller;
use JanKavach\Models\Scheme;

class MobileSchemeController extends Controller
{
    private Scheme $schemes;

    public function __construct($request = null)
    {
        parent::__construct($request);

        $this->schemes = new Scheme();
    }

    /**
     * GET /schemes
     * Return the scheme catalogue with pagination.
     */
    public function index(): void
    {
        $page = max(1, $this->request->int('page') ?: 1);

        $perPage = $this->request->int('per_page') ?: 20;
        $perPage = min(100, max(1, $perPage));

        $search = trim((string) $this->request->input('search', ''));

        $where = ['s.deleted_at IS NULL'];
        $bindings = [];

        // Show all non-deleted schemes, including dormant or discontinued
        // schemes. The status is returned so the app can display it.
        if ($search !== '') {
            $where[] = '(
                s.name LIKE :search_name
                OR s.short_name LIKE :search_short
                OR s.scheme_code LIKE :search_code
                OR s.keywords LIKE :search_keywords
            )';

            $term = '%' . $search . '%';

            $bindings = [
                'search_name' => $term,
                'search_short' => $term,
                'search_code' => $term,
                'search_keywords' => $term,
            ];
        }

        $whereSql = implode(' AND ', $where);
        $offset = ($page - 1) * $perPage;

        $countRow = $this->db->selectOne(
            "SELECT COUNT(*) AS total
             FROM schemes s
             WHERE {$whereSql}",
            $bindings
        );

        $total = (int) ($countRow['total'] ?? 0);

        $items = $this->db->select(
            "SELECT
                s.id,
                s.scheme_code,
                s.name,
                s.short_name,
                s.description,
                s.scheme_level,
                s.state_id,
                st.name AS state_name,
                s.scheme_status,
                s.active_enrollment,
                s.launch_year,
                s.target_group_summary,
                s.eligibility_summary,
                s.benefit_type,
                s.benefit_description,
                s.benefit_amount,
                s.benefit_amount_text,
                s.application_mode,
                s.portal_url,
                s.source_url,
                s.source_website,
                s.last_verified_date,
                s.updated_at,
                th.name AS theme_name,
                th.color AS theme_color,
                th.icon AS theme_icon
             FROM schemes s
             LEFT JOIN states st ON st.id = s.state_id
             LEFT JOIN scheme_themes th ON th.id = s.theme_id
             WHERE {$whereSql}
             ORDER BY s.name ASC, s.id ASC
             LIMIT {$perPage} OFFSET {$offset}",
            $bindings
        );

        $this->jsonSuccess([
            'items' => array_map(
                static function (array $row): array {
                    return [
                        'id' => (int) $row['id'],
                        'code' => $row['scheme_code'],
                        'name' => $row['name'],
                        'short_name' => $row['short_name'],
                        'description' => $row['description'],
                        'level' => $row['scheme_level'],
                        'state' => [
                            'id' => $row['state_id'] !== null
                                ? (int) $row['state_id']
                                : null,
                            'name' => $row['state_name'],
                        ],
                        'status' => $row['scheme_status'],
                        'active_enrollment' =>
                            (bool) $row['active_enrollment'],
                        'launch_year' => $row['launch_year'] !== null
                            ? (int) $row['launch_year']
                            : null,
                        'theme' => [
                            'name' => $row['theme_name'],
                            'color' => $row['theme_color'],
                            'icon' => $row['theme_icon'],
                        ],
                        'target_group_summary' =>
                            $row['target_group_summary'],
                        'eligibility_summary' =>
                            $row['eligibility_summary'],
                        'benefit' => [
                            'type' => $row['benefit_type'],
                            'description' => $row['benefit_description'],
                            'amount' => $row['benefit_amount'] !== null
                                ? (float) $row['benefit_amount']
                                : null,
                            'amount_text' => $row['benefit_amount_text'],
                        ],
                        'application_mode' => $row['application_mode'],
                        'portal_url' => $row['portal_url'],
                        'source_url' => $row['source_url'],
                        'source_website' => $row['source_website'],
                        'last_verified_date' =>
                            $row['last_verified_date'],
                        'updated_at' => $row['updated_at'],
                    ];
                },
                $items
            ),
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $total > 0
                    ? (int) ceil($total / $perPage)
                    : 0,
            ],
            'filters' => [
                'search' => $search !== '' ? $search : null,
            ],
        ], 'Schemes fetched successfully.');
    }

    /**
     * GET /schemes/{id}
     * Return the complete details of one scheme.
     */
    public function show(string $id): void
    {
        if (!ctype_digit($id) || (int) $id < 1) {
            $this->jsonError('Invalid scheme ID.', null, 422);
            return;
        }

        $scheme = $this->schemes->findDetailed((int) $id);

        if (!$scheme) {
            $this->jsonError('Scheme not found.', null, 404);
            return;
        }

        $this->jsonSuccess([
            'id' => (int) $scheme['id'],
            'code' => $scheme['scheme_code'],
            'name' => $scheme['name'],
            'short_name' => $scheme['short_name'],
            'slug' => $scheme['slug'],
            'description' => $scheme['description'],
            'source_url' => $scheme['source_url'],
            'source_website' => $scheme['source_website'],

            'classification' => [
                'level' => $scheme['scheme_level'],
                'status' => $scheme['scheme_status'],
                'is_active' => (bool) $scheme['is_active'],
                'active_enrollment' =>
                    (bool) $scheme['active_enrollment'],
                'launch_year' => $scheme['launch_year'] !== null
                    ? (int) $scheme['launch_year']
                    : null,
            ],

            'geography' => [
                'primary_state' => [
                    'id' => $scheme['state_id'] !== null
                        ? (int) $scheme['state_id']
                        : null,
                    'name' => $scheme['state_name'],
                ],
                'applicable_states' => array_map(
                    static fn(array $state): array => [
                        'id' => (int) $state['id'],
                        'name' => $state['name'],
                        'code' => $state['state_code'],
                    ],
                    $scheme['states']
                ),
            ],

            'themes' => array_map(
                static fn(array $theme): array => [
                    'id' => (int) $theme['id'],
                    'name' => $theme['name'],
                    'code' => $theme['code'],
                    'color' => $theme['color'],
                    'icon' => $theme['icon'],
                    'is_primary' => (bool) $theme['is_primary'],
                ],
                $scheme['themes']
            ),

            'beneficiary_types' => $scheme['beneficiary_types'],
            'target_groups' => $scheme['target_groups'],

            'target_group_summary' => $scheme['target_group_summary'],
            'eligibility_summary' => $scheme['eligibility_summary'],

            'benefits' => array_map(
                static fn(array $benefit): array => [
                    'id' => (int) $benefit['id'],
                    'type' => $benefit['benefit_type'],
                    'description' => $benefit['description'],
                    'amount' => $benefit['amount'] !== null
                        ? (float) $benefit['amount']
                        : null,
                    'amount_text' => $benefit['amount_text'],
                    'mode' => $benefit['mode'],
                    'frequency' => $benefit['frequency'],
                    'conditions' => $benefit['conditions'] ?? null,
                ],
                $scheme['benefits']
            ),

            'application' => [
                'mode' => $scheme['application_mode'],
                'process' => $scheme['application_process'],
                'instructions' => $scheme['application_instructions'],
                'portal_url' => $scheme['portal_url'],
                'source_url' => $scheme['source_url'],
                'csc_available' => (bool) $scheme['csc_available'],
                'physical_office' => $scheme['physical_office'],
                'helpline' => $scheme['helpline_number'],
            ],

            'documents' => array_map(
                static fn(array $document): array => [
                    'id' => (int) $document['document_type_id'],
                    'name' => $document['name'],
                    'code' => $document['code'],
                    'category' => $document['category'],
                    'description' => $document['doc_description'],
                    'mandatory' => (bool) $document['is_mandatory'],
                    'sensitive' => (bool) $document['is_sensitive'],
                    'remarks' => $document['remarks'],
                ],
                $scheme['documents']
            ),

            'eligibility_rules' => array_map(
                static fn(array $rule): array => [
                    'id' => (int) $rule['id'],
                    'group' => (int) $rule['rule_group'],
                    'attribute' => $rule['attribute_key'],
                    'attribute_label' => $rule['attribute_label'],
                    'data_type' => $rule['data_type'],
                    'lookup_key' => $rule['lookup_key'],
                    'operator' => $rule['operator'],
                    'value1' => $rule['value1'],
                    'value2' => $rule['value2'],
                    'value_list' => !empty($rule['value_list'])
                        ? explode(',', $rule['value_list'])
                        : [],
                    'mandatory' => (bool) $rule['is_mandatory'],
                    'weight' => (int) $rule['weight'],
                    'description' => $rule['description'],
                ],
                $scheme['rules']
            ),

            'service_approach' => [
                'id' => $scheme['service_approach_id'] !== null
                    ? (int) $scheme['service_approach_id']
                    : null,
                'name' => $scheme['service_approach_name'],
            ],
            'priority' => [
                'id' => $scheme['priority_id'] !== null
                    ? (int) $scheme['priority_id']
                    : null,
                'name' => $scheme['priority_name'],
                'rank' => $scheme['priority_rank'],
            ],
            'feasibility' => [
                'id' => $scheme['feasibility_id'] !== null
                    ? (int) $scheme['feasibility_id']
                    : null,
                'name' => $scheme['feasibility_name'],
                'rank' => $scheme['feasibility_rank'],
            ],

            'ministry' => $scheme['ministry_agency']
                ?? $scheme['ministry_name'],
            'department' => $scheme['department_agency']
                ?? $scheme['department_name'],

            'source' => [
                'url' => $scheme['source_url'],
                'website' => $scheme['source_website'],
                'last_verified_date' => $scheme['last_verified_date'],
                'verified_by' => $scheme['verified_by'],
            ],

            'keywords' => $scheme['keywords'],
            'created_at' => $scheme['created_at'],
            'updated_at' => $scheme['updated_at'],
        ], 'Scheme details fetched successfully.');
    }

    /**
     * GET /schemes/sync or /schemes/catalog-sync
     * Returns full versioned scheme catalog, rules, rule groups, document requirements,
     * eligibility attributes, and lookup vocabulary for atomic offline persistence.
     */
    public function catalogSync(): void
    {
        // 1. Fetch active schemes
        $schemes = $this->db->select(
            "SELECT s.id, s.scheme_code, s.name, s.short_name, s.description,
                    s.scheme_level, s.state_id, st.name AS state_name,
                    s.scheme_status, s.active_enrollment, s.launch_year,
                    s.priority_id, pl.rank_value AS priority_rank,
                    s.theme_id, th.name AS theme_name, th.color AS theme_color, th.icon AS theme_icon,
                    s.benefit_type, s.benefit_amount, s.benefit_description, s.application_mode,
                    s.portal_url, s.source_url, s.updated_at
               FROM schemes s
               LEFT JOIN states st ON st.id = s.state_id
               LEFT JOIN scheme_themes th ON th.id = s.theme_id
               LEFT JOIN priority_levels pl ON pl.id = s.priority_id
              WHERE s.deleted_at IS NULL
                AND s.is_active = 1
                AND s.scheme_status <> 'Discontinued'
              ORDER BY s.id ASC"
        );

        $schemeIds = array_column($schemes, 'id');

        // 2. Fetch scheme states
        $schemeStatesMap = [];
        if ($schemeIds !== []) {
            [$h, $b] = \JanKavach\Core\Database::inClause($schemeIds, 'sid');
            $stateRows = $this->db->select("SELECT scheme_id, state_id FROM scheme_states WHERE scheme_id IN ($h)", $b);
            foreach ($stateRows as $sr) {
                $schemeStatesMap[(int)$sr['scheme_id']][] = (int)$sr['state_id'];
            }
        }

        // 3. Fetch rules
        $rulesMap = [];
        $engine = new \JanKavach\Libraries\EligibilityEngine($this->db);
        $ruleRows = [];
        if ($schemeIds !== []) {
            [$h, $b] = \JanKavach\Core\Database::inClause($schemeIds, 'sid');
            $ruleRows = $this->db->select(
                "SELECT id, scheme_id, rule_group, attribute_key, operator, value1, value2, value_list,
                        weight, is_mandatory, description, sort_order
                   FROM scheme_eligibility_rules
                  WHERE is_active = 1 AND scheme_id IN ($h)
                  ORDER BY scheme_id, rule_group, sort_order, id",
                $b
            );
            foreach ($ruleRows as $rr) {
                $isChild = $engine->isChildAttribute($rr['attribute_key']);
                $rulesMap[(int)$rr['scheme_id']][] = [
                    'id'            => (int)$rr['id'],
                    'rule_group'    => (int)$rr['rule_group'],
                    'attribute_key' => $rr['attribute_key'],
                    'operator'      => $rr['operator'],
                    'value1'        => $rr['value1'],
                    'value2'        => $rr['value2'],
                    'value_list'    => $rr['value_list'],
                    'weight'        => (int)$rr['weight'],
                    'is_mandatory'  => (bool)$rr['is_mandatory'],
                    'description'   => $rr['description'],
                    'rule_scope'    => $isChild ? 'member' : 'household',
                ];
            }
        }

        // 4. Fetch scheme documents
        $documentsMap = [];
        if ($schemeIds !== []) {
            [$h, $b] = \JanKavach\Core\Database::inClause($schemeIds, 'sid');
            $docRows = $this->db->select(
                "SELECT sd.scheme_id, sd.document_type_id, dt.name AS document_name, sd.is_mandatory
                   FROM scheme_documents sd
                   JOIN document_types dt ON dt.id = sd.document_type_id
                  WHERE sd.scheme_id IN ($h)
                  ORDER BY sd.scheme_id, sd.sort_order",
                $b
            );
            foreach ($docRows as $dr) {
                $documentsMap[(int)$dr['scheme_id']][] = [
                    'document_type_id' => (int)$dr['document_type_id'],
                    'document_name'    => $dr['document_name'],
                    'is_mandatory'     => (bool)$dr['is_mandatory'],
                ];
            }
        }

        // Assemble schemes with rules and documents
        $formattedSchemes = [];
        $maxTimestamp = 0;
        foreach ($schemes as $s) {
            $sid = (int)$s['id'];
            $rules = $rulesMap[$sid] ?? [];
            $applicableStates = $schemeStatesMap[$sid] ?? [];
            if ($s['state_id'] !== null) {
                $applicableStates[] = (int)$s['state_id'];
            }
            $applicableStates = array_values(array_unique($applicableStates));

            // Determine residence basis
            $residenceBasis = 'national';
            if ($s['scheme_level'] === 'State' || !empty($applicableStates)) {
                $residenceBasis = 'domicile_required';
                foreach ($rules as $r) {
                    if ($r['attribute_key'] === 'current_state_id') {
                        $residenceBasis = 'current_accepted';
                        break;
                    }
                    if ($r['attribute_key'] === 'residence_state_id') {
                        $residenceBasis = 'either_accepted';
                        break;
                    }
                }
            }

            $isChildScoped = $engine->isChildScopedScheme($rules);

            $ts = strtotime((string)$s['updated_at']) ?: 0;
            if ($ts > $maxTimestamp) {
                $maxTimestamp = $ts;
            }

            $formattedSchemes[] = [
                'id'                => $sid,
                'scheme_code'       => $s['scheme_code'],
                'name'              => $s['name'],
                'short_name'        => $s['short_name'],
                'description'       => $s['description'],
                'scheme_level'      => $s['scheme_level'],
                'state_id'          => $s['state_id'] !== null ? (int)$s['state_id'] : null,
                'state_name'        => $s['state_name'],
                'applicable_states' => $applicableStates,
                'residence_basis'   => $residenceBasis,
                'evaluation_scope'  => $isChildScoped ? 'member' : 'household',
                'priority_id'       => $s['priority_id'] !== null ? (int)$s['priority_id'] : null,
                'priority_rank'     => $s['priority_rank'] !== null ? (int)$s['priority_rank'] : null,
                'theme'             => [
                    'id'    => $s['theme_id'] !== null ? (int)$s['theme_id'] : null,
                    'name'  => $s['theme_name'],
                    'color' => $s['theme_color'],
                    'icon'  => $s['theme_icon'],
                ],
                'benefit'           => [
                    'type'        => $s['benefit_type'],
                    'amount'      => $s['benefit_amount'] !== null ? (float)$s['benefit_amount'] : null,
                    'description' => $s['benefit_description'],
                ],
                'rules'             => $rules,
                'documents'         => $documentsMap[$sid] ?? [],
                'updated_at'        => $s['updated_at'],
            ];
        }

        // 5. Fetch attributes catalog
        $attributes = $engine->attributes();

        // 6. Fetch lookups
        $lookupRows = $this->db->select("SELECT lookup_key, code, label, numeric_value FROM lookup_options ORDER BY lookup_key, sort_order");
        $lookups = [];
        foreach ($lookupRows as $lr) {
            $lookups[$lr['lookup_key']][] = [
                'code'          => $lr['code'],
                'label'         => $lr['label'],
                'numeric_value' => $lr['numeric_value'] !== null ? (float)$lr['numeric_value'] : null,
            ];
        }

        $versionStr = 'v_' . ($maxTimestamp ?: time()) . '_' . count($formattedSchemes);
        $checksum = md5(json_encode($formattedSchemes));

        $this->jsonSuccess([
            'catalog_version' => $versionStr,
            'last_updated'    => date('c', $maxTimestamp ?: time()),
            'schemes'         => $formattedSchemes,
            'attributes'      => array_values($attributes),
            'lookup_values'   => $lookups,
            'sync_metadata'   => [
                'total_schemes'   => count($formattedSchemes),
                'total_rules'     => count($ruleRows),
                'checksum'        => $checksum,
                'generated_at'    => date('c'),
            ],
        ], 'Scheme catalog synchronized successfully.');
    }
}