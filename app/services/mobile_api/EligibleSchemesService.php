<?php

namespace JanKavach\Services\mobile_api;

use JanKavach\Core\Audit;
use JanKavach\Core\Database;
use JanKavach\Libraries\EligibilityEngine;
use JanKavach\Models\Beneficiary;

class EligibleSchemesService
{
    private Database $db;
    private EligibilityEngine $engine;
    private Beneficiary $beneficiaries;

    /**
     * Map canonical document_types.code to beneficiary_profile_attributes availability keys.
     *
     * Rules:
     * - `has_bank_account` = Yes satisfies `BANK_DETAILS` ("Bank Account Details").
     * - `BANK_PASSBOOK` is consolidated into `BANK_DETAILS` because the project only uses
     *   Bank Account Details (`has_bank_account`) without a separate Bank Passbook option.
     */
    private const DOCUMENT_ATTRIBUTE_MAP = [
        'AADHAAR'         => ['doc_aadhaar', 'doc_aadhaar_card', 'has_aadhaar'],
        'BIRTH_CERT'      => ['doc_birth_certificate'],
        'PAN'             => ['doc_pan'],
        'VOTER_ID'        => ['doc_voter_id'],
        'CASTE_CERT'      => ['has_caste_certificate', 'doc_caste', 'doc_caste_certificate'],
        'INCOME_CERT'     => ['has_income_certificate', 'doc_income', 'doc_income_certificate'],
        'RATION_CARD'     => ['doc_ration_aay', 'doc_ration_phh', 'has_ration_card'],
        'DEATH_CERT'      => ['doc_death_certificate'],
        'BANK_DETAILS'    => ['has_bank_account', 'bank_account_available', 'doc_bank_details', 'doc_bank_account_details', 'bank_details_available', 'bank_account_details_available'],
        'DISABILITY_CERT' => ['has_disability_certificate', 'doc_disability_card', 'doc_disability_certificate'],
        'UDID'            => ['doc_udid', 'has_disability_certificate', 'doc_disability_card'],
        'ESHRAM'          => ['has_eshram', 'doc_eshram'],
        'JOB_CARD'        => ['has_job_card', 'doc_job_card'],
        'ABHA'            => ['has_abha', 'doc_abha'],
        'RESIDENCE'       => ['doc_domicile_certificate', 'has_domicile_certificate'],
        'ADDRESS_PROOF'   => ['doc_address_proof', 'address_proof'],
    ];

    private const CODE_ALIASES = [
        'AADHAAR_CARD'         => 'AADHAAR',
        'ADHAAR'               => 'AADHAAR',
        'ADHAAR_CARD'          => 'AADHAAR',
        'BANK_ACCOUNT_DETAILS' => 'BANK_DETAILS',
        'BANK_ACCOUNT_DETAIL'  => 'BANK_DETAILS',
        'BANK_PASSBOOK'        => 'BANK_DETAILS',
        'BANK_PASS_BOOK'       => 'BANK_DETAILS',
        'DOMICILE'             => 'RESIDENCE',
        'DOMICILE_CERT'        => 'RESIDENCE',
    ];

    private const NAME_TO_CANON_CODE = [
        'aadhaar'                           => 'AADHAAR',
        'aadhaar card'                      => 'AADHAAR',
        'adhaar card'                       => 'AADHAAR',
        'voter id (epic)'                   => 'VOTER_ID',
        'voter id'                          => 'VOTER_ID',
        'pan card'                          => 'PAN',
        'passport size photograph'          => 'PHOTO',
        'birth certificate'                 => 'BIRTH_CERT',
        'age proof'                         => 'AGE_PROOF',
        'death certificate'                 => 'DEATH_CERT',
        'residence / domicile certificate'  => 'RESIDENCE',
        'domicile certificate'              => 'RESIDENCE',
        'address proof'                     => 'ADDRESS_PROOF',
        'ration card'                       => 'RATION_CARD',
        'bpl certificate'                   => 'BPL_CERT',
        'income certificate'                => 'INCOME_CERT',
        'caste certificate'                 => 'CASTE_CERT',
        'minority community certificate'    => 'MINORITY_CERT',
        'ews certificate'                   => 'EWS_CERT',
        'bank passbook'                     => 'BANK_DETAILS',
        'bank account'                      => 'BANK_DETAILS',
        'bank details'                      => 'BANK_DETAILS',
        'bank account details'              => 'BANK_DETAILS',
        'bank account detail'               => 'BANK_DETAILS',
        'disability certificate'            => 'DISABILITY_CERT',
        'disability certificate / udid'     => 'DISABILITY_CERT',
        'udid card'                         => 'UDID',
        'medical records'                   => 'MEDICAL_RECORD',
        'pregnancy proof / mcp card'        => 'PREGNANCY_PROOF',
        'abha (health id)'                  => 'ABHA',
        'land records'                      => 'LAND_RECORD',
        'kisan credit card'                 => 'KISAN_CARD',
        'soil health card'                  => 'SOIL_CARD',
        'school / college id card'          => 'SCHOOL_ID',
        'previous year marksheet'           => 'MARKSHEET',
        'bonafide student certificate'      => 'BONAFIDE',
        'fee receipt'                       => 'FEE_RECEIPT',
        'marriage certificate'              => 'MARRIAGE_CERT',
        'widow certificate'                 => 'WIDOW_CERT',
        'weaver id card'                    => 'WEAVER_ID',
        'worker id / bocw registration card'=> 'WORKER_ID',
        'e-shram card'                      => 'ESHRAM',
        'mgnrega job card'                  => 'JOB_CARD',
        'electricity bill'                  => 'ELECTRICITY',
        'pension payment order'             => 'PPO',
        'self declaration'                  => 'SELF_DECL',
        'guardian consent'                  => 'GUARDIAN_CONSENT',
        'fir / police report copy'          => 'FIR_COPY',
        'enterprise / udyam registration'   => 'ENTERPRISE_DOC',
        'other supporting document'         => 'OTHER',
    ];

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->engine = new EligibilityEngine($this->db);
        $this->beneficiaries = new Beneficiary();
    }

    /**
     * Evaluate and return ONLY Eligible schemes
     * for a beneficiary owned by the authenticated Field User (serviceman).
     */
    public function evaluateForUser(
        int $beneficiaryId,
        int $userId,
        array $payload = [],
        bool $recalculate = true
    ): ?array {
        $beneficiary = $this->findOwnedBeneficiary($beneficiaryId, $userId);

        if (!$beneficiary) {
            return null;
        }

        // If the mobile client submits or updates questionnaire answers in this step,
        // persist them before running the eligibility engine.
        if (
            isset($payload['answers']) &&
            is_array($payload['answers']) &&
            $payload['answers'] !== []
        ) {
            $complete = isset($payload['complete'])
                ? filter_var($payload['complete'], FILTER_VALIDATE_BOOLEAN)
                : true;

            $this->beneficiaries->saveAssessment(
                $beneficiaryId,
                $payload['answers'],
                $userId,
                $complete
            );
        }

        // Run matching when requested (POST) or when the beneficiary has never been matched.
        if ($recalculate || empty($beneficiary['last_matched_at'])) {
            $results = $this->engine->matchAndStore($beneficiaryId, true);

            // Stamp matched_by with the authenticated mobile field user ID.
            $this->db->execute(
                'UPDATE beneficiary_scheme_matches
                    SET matched_by = :user_id
                  WHERE beneficiary_id = :beneficiary_id',
                [
                    'user_id' => $userId,
                    'beneficiary_id' => $beneficiaryId,
                ]
            );

            $eligibleCount = count(array_filter(
                $results,
                static fn(array $r): bool => $r['eligibility_status'] === EligibilityEngine::ELIGIBLE
            ));

            Audit::log('API', 'Matched', [
                'entity_type' => 'Beneficiary',
                'entity_id' => $beneficiaryId,
                'entity_label' => $beneficiary['name'],
                'description' => sprintf(
                    'Mobile scheme matching run by user #%d: %d scheme(s) evaluated, %d Eligible.',
                    $userId,
                    count($results),
                    $eligibleCount
                ),
            ]);

            // Refresh beneficiary timestamps/status after matching.
            $beneficiary = $this->findOwnedBeneficiary($beneficiaryId, $userId) ?? $beneficiary;
        }

        // Summary counts for this beneficiary.
        $summary = $this->matchSummary($beneficiaryId);

        // Fetch matching schemes ordered strictly by priority (Priority 1 first, Priority 2 second, Priority NULL last).
        $statusFilter = (string) ($payload['status'] ?? ($_GET['status'] ?? 'Eligible'));
        $rows = $this->fetchEligibleSchemeMatches($beneficiaryId, $statusFilter);

        // Batch-fetch and partition required documents into available & missing lists
        $schemeIds = array_values(array_unique(array_map(
            static fn(array $r): int => (int) $r['scheme_id'],
            $rows
        )));
        $schemeDocumentsMap = $this->fetchSchemeDocumentsMap($schemeIds, $beneficiaryId);

        $eligibleSchemes = [];
        foreach ($rows as $row) {
            $schemeId = (int) $row['scheme_id'];
            $documents = $schemeDocumentsMap[$schemeId] ?? [
                'available_documents' => [],
                'missing_documents'   => [],
            ];
            $eligibleSchemes[] = $this->formatSchemeMatch($row, $documents);
        }

        return [
            'beneficiary' => [
                'id' => (int) $beneficiary['id'],
                'beneficiary_code' => $beneficiary['beneficiary_code'],
                'name' => $beneficiary['name'],
                'gender' => $beneficiary['gender'],
                'dob' => $beneficiary['dob'],
                'age' => $beneficiary['age'] !== null ? (int) $beneficiary['age'] : null,
                'mobile' => $beneficiary['mobile'],
                'state_id' => $beneficiary['state_id'] !== null ? (int) $beneficiary['state_id'] : null,
                'state_name' => $beneficiary['state_name'],
                'district_id' => $beneficiary['district_id'] !== null ? (int) $beneficiary['district_id'] : null,
                'district_name' => $beneficiary['district_name'],
                'village_id' => $beneficiary['village_id'] !== null ? (int) $beneficiary['village_id'] : null,
                'village_name' => $beneficiary['village_name'],
                'area_type' => $beneficiary['area_type'],
                'record_status' => $beneficiary['record_status'],
                'assessment_status' => $beneficiary['assessment_status'],
                'last_assessed_at' => $beneficiary['last_assessed_at'],
                'last_matched_at' => $beneficiary['last_matched_at'],
            ],
            'summary' => $summary,
            'eligible_schemes' => $eligibleSchemes,
        ];
    }

    /**
     * Strictly enforce that the beneficiary belongs to the authenticated serviceman.
     */
    private function findOwnedBeneficiary(int $beneficiaryId, int $userId): ?array
    {
        return $this->db->selectOne(
            'SELECT
                b.id,
                b.beneficiary_code,
                b.name,
                b.gender,
                b.dob,
                b.age,
                b.mobile,
                b.state_id,
                st.name AS state_name,
                b.district_id,
                d.name AS district_name,
                b.block_id,
                b.gram_panchayat_id,
                b.village_id,
                COALESCE(v.name, b.village_name) AS village_name,
                b.area_type,
                b.record_status,
                b.assessment_status,
                b.last_assessed_at,
                b.last_matched_at,
                b.field_user_id
             FROM beneficiaries b
             LEFT JOIN states st ON st.id = b.state_id
             LEFT JOIN districts d ON d.id = b.district_id
             LEFT JOIN villages v ON v.id = b.village_id
             WHERE b.id = :beneficiary_id
               AND (b.field_user_id = :user_id OR b.created_by = :user_id2)
               AND b.deleted_at IS NULL
             LIMIT 1',
            [
                'beneficiary_id' => $beneficiaryId,
                'user_id' => $userId,
                'user_id2' => $userId,
            ]
        );
    }

    /**
     * Count stored matches for the beneficiary.
     */
    private function matchSummary(int $beneficiaryId): array
    {
        $rows = $this->db->select(
            'SELECT
                m.eligibility_status,
                COUNT(*) AS total
             FROM beneficiary_scheme_matches m
             INNER JOIN schemes s ON s.id = m.scheme_id
             WHERE m.beneficiary_id = :beneficiary_id
               AND m.is_dismissed = 0
               AND s.deleted_at IS NULL
             GROUP BY m.eligibility_status',
            ['beneficiary_id' => $beneficiaryId]
        );

        $totalEvaluated = 0;
        $eligibleCount = 0;
        $potentialCount = 0;
        $verifyCount = 0;
        $notEligibleCount = 0;

        foreach ($rows as $row) {
            $count = (int) $row['total'];
            $totalEvaluated += $count;

            if ($row['eligibility_status'] === EligibilityEngine::ELIGIBLE) {
                $eligibleCount = $count;
            } elseif ($row['eligibility_status'] === EligibilityEngine::POTENTIAL) {
                $potentialCount = $count;
            } elseif ($row['eligibility_status'] === EligibilityEngine::VERIFY) {
                $verifyCount = $count;
            } elseif ($row['eligibility_status'] === EligibilityEngine::NOT) {
                $notEligibleCount = $count;
            }
        }

        return [
            'total_evaluated' => $totalEvaluated,
            'eligible_count' => $eligibleCount,
            'potential_count' => $potentialCount,
            'verify_count' => $verifyCount,
            'not_eligible_count' => $notEligibleCount,
        ];
    }

    /**
     * Query matching schemes for the beneficiary ordered strictly by priority:
     * Priority ID 1 first, Priority ID 2 second, ascending for other non-null priority IDs,
     * NULL priority IDs last, with secondary tie-break on match percentage and scheme ID.
     */
    public function fetchEligibleSchemeMatches(int $beneficiaryId, ?string $statusFilter = 'Eligible'): array
    {
        $statusClause = "AND m.eligibility_status = 'Eligible'";
        $normalized = strtolower(trim((string)$statusFilter));

        if ($normalized === 'all' || $normalized === 'any' || $normalized === '*') {
            $statusClause = "";
        } elseif ($normalized === 'positive' || $normalized === 'both') {
            $statusClause = "AND m.eligibility_status IN ('Eligible', 'Potentially Eligible')";
        } elseif ($normalized === 'potentially eligible' || $normalized === 'potential') {
            $statusClause = "AND m.eligibility_status = 'Potentially Eligible'";
        } elseif ($normalized === 'needs verification' || $normalized === 'verify') {
            $statusClause = "AND m.eligibility_status = 'Needs Verification'";
        } elseif ($normalized === 'not eligible' || $normalized === 'not') {
            $statusClause = "AND m.eligibility_status = 'Not Eligible'";
        }

        return $this->db->select(
            "SELECT
                m.id AS match_id,
                m.beneficiary_id,
                m.scheme_id,
                m.match_percent,
                m.eligibility_status,
                m.rules_total,
                m.rules_passed,
                m.rules_failed,
                m.rules_unknown,
                m.passed_reasons,
                m.failed_reasons,
                m.unknown_reasons,
                m.missing_documents,
                m.missing_doc_count,
                m.reason_text,
                m.matched_at,
                s.scheme_code,
                s.name AS scheme_name,
                s.short_name,
                s.description,
                s.scheme_level,
                s.state_id,
                st.name AS state_name,
                s.scheme_status,
                s.target_group_summary,
                s.eligibility_summary,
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
                s.priority_id,
                pl.name AS priority_name,
                pl.rank_value AS priority_rank,
                sa.name AS service_approach,
                (
                    SELECT a.id
                    FROM beneficiary_scheme_applications a
                    WHERE a.beneficiary_id = m.beneficiary_id
                      AND a.scheme_id = m.scheme_id
                      AND a.deleted_at IS NULL
                    LIMIT 1
                ) AS application_id
             FROM beneficiary_scheme_matches m
             INNER JOIN schemes s ON s.id = m.scheme_id
             LEFT JOIN states st ON st.id = s.state_id
             LEFT JOIN scheme_themes th ON th.id = s.theme_id
             LEFT JOIN priority_levels pl ON pl.id = s.priority_id
             LEFT JOIN service_approaches sa ON sa.id = s.service_approach_id
             WHERE m.beneficiary_id = :beneficiary_id
               AND m.is_dismissed = 0
               AND s.deleted_at IS NULL
               {$statusClause}
             ORDER BY
               FIELD(
                   m.eligibility_status,
                   'Eligible',
                   'Potentially Eligible',
                   'Needs Verification',
                   'Not Eligible'
               ) ASC,
               CASE WHEN m.eligibility_status = 'Potentially Eligible' THEN m.missing_doc_count ELSE 0 END ASC,
               CASE WHEN s.priority_id IS NULL THEN 1 ELSE 0 END ASC,
               s.priority_id ASC,
               s.id ASC,
               m.member_id ASC",
            ['beneficiary_id' => $beneficiaryId]
        );
    }

    /**
     * Format a single scheme match row for the mobile JSON response.
     */
    private function formatSchemeMatch(array $row, ?array $documents = null): array
    {
        return [
            'match_id' => (int) $row['match_id'],
            'scheme_id' => (int) $row['scheme_id'],
            'member_id' => !empty($row['member_id']) ? (int)$row['member_id'] : null,
            'member_name' => $row['member_name'] ?? null,
            'is_child_specific' => !empty($row['member_id']),
            'scheme_code' => $row['scheme_code'],
            'scheme_name' => $row['scheme_name'],
            'short_name' => $row['short_name'],
            'description' => $row['description'],
            'scheme_level' => $row['scheme_level'],
            'state_id' => $row['state_id'] !== null ? (int) $row['state_id'] : null,
            'state_name' => $row['state_name'],
            'scheme_status' => $row['scheme_status'],
            'source_url' => $row['source_url'],
            'source_website' => $row['source_website'],
            'theme' => [
                'id' => $row['theme_id'] !== null ? (int) $row['theme_id'] : null,
                'name' => $row['theme_name'],
                'color' => $row['theme_color'],
                'icon' => $row['theme_icon'],
            ],
            'priority' => [
                'id' => $row['priority_id'] !== null ? (int) $row['priority_id'] : null,
                'name' => $row['priority_name'],
                'rank' => $row['priority_rank'] !== null ? (int) $row['priority_rank'] : null,
            ],
            'service_approach' => $row['service_approach'],
            'eligibility_status' => $row['eligibility_status'],
            'match_percent' => (float) $row['match_percent'],
            'rules' => [
                'total' => (int) $row['rules_total'],
                'passed' => (int) $row['rules_passed'],
                'failed' => (int) $row['rules_failed'],
                'unknown' => (int) $row['rules_unknown'],
            ],
            'reason_text' => $row['reason_text'],
            'passed_reasons' => $this->decodeJsonList($row['passed_reasons'] ?? null),
            'failed_reasons' => $this->decodeJsonList($row['failed_reasons'] ?? null),
            'unknown_reasons' => $this->decodeJsonList($row['unknown_reasons'] ?? null),
            'missing_documents' => $topMissingDocs = $this->reconcileTopMissingDocuments(
                $this->decodeJsonList($row['missing_documents'] ?? null),
                $documents
            ),
            'missing_doc_count' => count($topMissingDocs),
            'documents' => $documents ?? [
                'available_documents' => [],
                'missing_documents'   => [],
            ],
            'benefit' => [
                'type' => $row['benefit_type'],
                'description' => $row['benefit_description'],
                'amount' => $row['benefit_amount'] !== null ? (float) $row['benefit_amount'] : null,
                'amount_text' => $row['benefit_amount_text'],
                'mode' => $row['benefit_mode'],
                'frequency' => $row['benefit_frequency'],
            ],
            'application' => [
                'mode' => $row['application_mode'],
                'process' => $row['application_process'],
                'portal_url' => $row['portal_url'],
                'source_url' => $row['source_url'],
                'source_website' => $row['source_website'],
                'helpline_number' => $row['helpline_number'],
                'application_id' => $row['application_id'] !== null ? (int) $row['application_id'] : null,
            ],
            'matched_at' => $row['matched_at'],
        ];
    }

    /**
     * Efficiently fetch required documents for all returned schemes and partition them
     * into deduplicated available_documents and missing_documents using canonical
     * document identities (Required minus Available).
     *
     * @param int[] $schemeIds
     * @return array<int, array{available_documents: array, missing_documents: array}>
     */
    private function fetchSchemeDocumentsMap(array $schemeIds, int $beneficiaryId): array
    {
        $schemeIds = array_values(array_unique(array_filter(
            array_map('intval', $schemeIds),
            static fn(int $id): bool => $id > 0
        )));

        if (empty($schemeIds)) {
            return [];
        }

        // 1. Uploaded non-rejected physical documents from beneficiary_documents
        $uploadedRows = $this->db->select(
            "SELECT DISTINCT bd.document_type_id, dt.code, dt.name
               FROM beneficiary_documents bd
               INNER JOIN document_types dt ON dt.id = bd.document_type_id
              WHERE bd.beneficiary_id = :beneficiary_id
                AND bd.verification_status <> 'Rejected'
                AND dt.is_active = 1",
            ['beneficiary_id' => $beneficiaryId]
        );
        $uploadedTypeIds = [];
        $uploadedCanonKeys = [];
        foreach ($uploadedRows as $ur) {
            $uploadedTypeIds[(int) $ur['document_type_id']] = true;
            $canonKey = $this->canonicalDocumentKey(
                (int) $ur['document_type_id'],
                (string) ($ur['code'] ?? ''),
                (string) ($ur['name'] ?? '')
            );
            $uploadedCanonKeys[$canonKey] = true;
        }

        // 2. Beneficiary core Aadhaar presence
        $benRow = $this->db->selectOne(
            'SELECT has_aadhaar, aadhaar_last4, aadhaar_hash
               FROM beneficiaries
              WHERE id = :id
              LIMIT 1',
            ['id' => $beneficiaryId]
        );
        $beneficiaryHasAadhaar = $benRow !== null && (
            (int) ($benRow['has_aadhaar'] ?? 0) === 1
            || trim((string) ($benRow['aadhaar_last4'] ?? '')) !== ''
            || trim((string) ($benRow['aadhaar_hash'] ?? '')) !== ''
        );

        // 3. Beneficiary profile attributes (explicit document availability answers)
        $attrRows = $this->db->select(
            'SELECT attribute_key, value_text, value_bool
               FROM beneficiary_profile_attributes
              WHERE beneficiary_id = :beneficiary_id',
            ['beneficiary_id' => $beneficiaryId]
        );

        $beneficiaryAttributes = [];
        foreach ($attrRows as $row) {
            $beneficiaryAttributes[strtolower(trim((string) $row['attribute_key']))] = $row;
        }

        // 4. Required documents for all requested schemes
        $bindings = [];
        $placeholders = [];
        foreach ($schemeIds as $idx => $sid) {
            $param = 'sid_' . $idx;
            $placeholders[] = ':' . $param;
            $bindings[$param] = $sid;
        }
        $placeholderStr = implode(',', $placeholders);

        $schemeDocRows = $this->db->select(
            "SELECT
                sd.scheme_id,
                sd.document_type_id,
                sd.is_mandatory,
                sd.sort_order,
                dt.code,
                dt.name AS document_name
             FROM scheme_documents sd
             INNER JOIN document_types dt ON dt.id = sd.document_type_id
             WHERE sd.scheme_id IN ({$placeholderStr})
               AND dt.is_active = 1
             ORDER BY sd.scheme_id ASC, sd.is_mandatory DESC, sd.sort_order ASC, dt.name ASC, sd.id ASC",
            $bindings
        );

        $docsByScheme = [];
        foreach ($schemeDocRows as $docRow) {
            $sid = (int) $docRow['scheme_id'];
            $docsByScheme[$sid][] = $docRow;
        }

        $schemeDocumentsMap = [];
        foreach ($schemeIds as $schemeId) {
            $docsForScheme = $docsByScheme[$schemeId] ?? [];
            $requiredByCanon = [];

            foreach ($docsForScheme as $doc) {
                $docTypeId = (int) $doc['document_type_id'];
                $rawCode = (string) ($doc['code'] ?? '');
                $cleanName = (string) preg_replace('/\s+/', ' ', trim((string) ($doc['document_name'] ?? '')));
                $canonCode = $this->canonicalCode($rawCode, $cleanName);
                $canonKey = $this->canonicalDocumentKey($docTypeId, $canonCode, $cleanName);
                $isMandatory = ((int) $doc['is_mandatory'] === 1);
                $displayCode = $canonCode !== '' ? $canonCode : strtoupper(trim($rawCode));
                $displayName = $canonCode === 'BANK_DETAILS' ? 'Bank Account Details' : $cleanName;
                $isPreferredBankRow = ($canonCode === 'BANK_DETAILS' && strtoupper(trim($rawCode)) === 'BANK_DETAILS');

                $isAvailable = $this->isDocumentAvailable(
                    $docTypeId,
                    $canonCode,
                    $canonKey,
                    $uploadedTypeIds,
                    $uploadedCanonKeys,
                    $beneficiaryHasAadhaar,
                    $beneficiaryAttributes
                );

                if (isset($requiredByCanon[$canonKey])) {
                    // Merge duplicate rows: preserve mandatory flag, prefer BANK_DETAILS row ID, and keep available=true if any match holds
                    $requiredByCanon[$canonKey]['is_mandatory'] = $requiredByCanon[$canonKey]['is_mandatory'] || $isMandatory;
                    $requiredByCanon[$canonKey]['is_available'] = $requiredByCanon[$canonKey]['is_available'] || $isAvailable;
                    if ($isPreferredBankRow) {
                        $requiredByCanon[$canonKey]['document_type_id'] = $docTypeId;
                        $requiredByCanon[$canonKey]['code'] = 'BANK_DETAILS';
                        $requiredByCanon[$canonKey]['document_name'] = 'Bank Account Details';
                    }
                    continue;
                }

                $requiredByCanon[$canonKey] = [
                    'document_type_id' => $docTypeId,
                    'code'             => $displayCode,
                    'document_name'    => $displayName,
                    'is_mandatory'     => $isMandatory,
                    'is_available'     => $isAvailable,
                ];
            }

            $availableByCanon = [];
            foreach ($requiredByCanon as $canonKey => $docItem) {
                if ($docItem['is_available']) {
                    $availableByCanon[$canonKey] = $docItem;
                }
            }

            // Missing Documents = Required Documents minus Available Documents
            $missingByCanon = array_diff_key($requiredByCanon, $availableByCanon);

            $schemeDocumentsMap[$schemeId] = [
                'available_documents' => array_values($availableByCanon),
                'missing_documents'   => array_values($missingByCanon),
            ];
        }

        return $schemeDocumentsMap;
    }

    /**
     * Keep top-level `missing_documents` aligned with `documents`:
     * any document present in `available_documents` must never appear in `missing_documents`,
     * and remaining missing document names are deduplicated by canonical identity.
     */
    private function reconcileTopMissingDocuments(array $ruleMissingNames, ?array $documents): array
    {
        if ($documents === null) {
            return array_values(array_unique(array_filter(array_map('trim', $ruleMissingNames))));
        }

        $availableDocs = $documents['available_documents'] ?? [];
        $missingDocs = $documents['missing_documents'] ?? [];

        $availableCanonKeys = [];
        $availableNormNames = [];
        foreach ($availableDocs as $avail) {
            $availName = (string) preg_replace('/\s+/', ' ', trim((string) ($avail['document_name'] ?? '')));
            $canonKey = $this->canonicalDocumentKey(
                isset($avail['document_type_id']) ? (int) $avail['document_type_id'] : null,
                (string) ($avail['code'] ?? ''),
                $availName
            );
            $availableCanonKeys[$canonKey] = true;
            if ($availName !== '') {
                $availableNormNames[strtolower($availName)] = true;
            }
        }

        $resultByCanon = [];
        $seenNormNames = [];
        foreach ($missingDocs as $miss) {
            $name = (string) preg_replace('/\s+/', ' ', trim((string) ($miss['document_name'] ?? '')));
            if ($name === '') {
                continue;
            }
            $normName = strtolower($name);
            $canonKey = $this->canonicalDocumentKey(
                isset($miss['document_type_id']) ? (int) $miss['document_type_id'] : null,
                (string) ($miss['code'] ?? ''),
                $name
            );
            if (isset($availableCanonKeys[$canonKey]) || isset($availableNormNames[$normName])) {
                continue;
            }
            if (!isset($resultByCanon[$canonKey]) && !isset($seenNormNames[$normName])) {
                $resultByCanon[$canonKey] = ($canonKey === 'code:BANK_DETAILS') ? 'Bank Account Details' : $name;
                $seenNormNames[$normName] = true;
                if ($canonKey === 'code:BANK_DETAILS') {
                    $seenNormNames['bank account details'] = true;
                }
            }
        }

        foreach ($ruleMissingNames as $rawName) {
            $name = (string) preg_replace('/\s+/', ' ', trim((string) $rawName));
            if ($name === '') {
                continue;
            }
            $normName = strtolower($name);
            $canonKey = $this->canonicalDocumentKey(null, '', $name);
            if (isset($availableCanonKeys[$canonKey]) || isset($availableNormNames[$normName])) {
                continue;
            }
            if (!isset($resultByCanon[$canonKey]) && !isset($seenNormNames[$normName])) {
                $resultByCanon[$canonKey] = ($canonKey === 'code:BANK_DETAILS') ? 'Bank Account Details' : $name;
                $seenNormNames[$normName] = true;
                if ($canonKey === 'code:BANK_DETAILS') {
                    $seenNormNames['bank account details'] = true;
                }
            }
        }

        return array_values($resultByCanon);
    }

    private function canonicalCode(string $rawCode, string $cleanName): string
    {
        $code = strtoupper((string) preg_replace('/\s+/', '_', trim($rawCode)));
        if ($code !== '' && isset(self::CODE_ALIASES[$code])) {
            return self::CODE_ALIASES[$code];
        }
        if ($code !== '') {
            return $code;
        }
        $normName = strtolower((string) preg_replace('/\s+/', ' ', trim($cleanName)));
        return self::NAME_TO_CANON_CODE[$normName] ?? '';
    }

    private function canonicalDocumentKey(?int $documentTypeId, string $code, string $name): string
    {
        $canonCode = $this->canonicalCode($code, $name);
        if ($canonCode !== '') {
            return 'code:' . $canonCode;
        }
        $normName = strtolower((string) preg_replace('/\s+/', ' ', trim($name)));
        if ($normName !== '') {
            return 'name:' . $normName;
        }
        return 'id:' . (int) ($documentTypeId ?? 0);
    }

    /**
     * Determine whether a required scheme document is genuinely available via:
     * 1. Uploaded non-rejected file in `beneficiary_documents`, or
     * 2. Explicit Aadhaar presence on `beneficiaries`, or
     * 3. Document availability attribute in `beneficiary_profile_attributes`
     *    (`has_bank_account = Yes` satisfies `BANK_DETAILS`, not `BANK_PASSBOOK`).
     */
    private function isDocumentAvailable(
        int $docTypeId,
        string $canonCode,
        string $canonKey,
        array $uploadedTypeIds,
        array $uploadedCanonKeys,
        bool $beneficiaryHasAadhaar,
        array $beneficiaryAttributes
    ): bool {
        if ($docTypeId > 0 && isset($uploadedTypeIds[$docTypeId])) {
            return true;
        }
        if (isset($uploadedCanonKeys[$canonKey])) {
            return true;
        }

        if ($canonCode === 'AADHAAR' && $beneficiaryHasAadhaar) {
            return true;
        }

        $mappedKeys = isset(self::DOCUMENT_ATTRIBUTE_MAP[$canonCode])
            ? (array) self::DOCUMENT_ATTRIBUTE_MAP[$canonCode]
            : [];

        if ($canonCode !== '' && !isset(self::DOCUMENT_ATTRIBUTE_MAP[$canonCode])) {
            $slug = strtolower($canonCode);
            $mappedKeys[] = 'doc_' . $slug;
            $mappedKeys[] = $slug . '_available';
        }

        foreach ($mappedKeys as $attrKey) {
            $normKey = strtolower(trim((string) $attrKey));
            if (!isset($beneficiaryAttributes[$normKey])) {
                continue;
            }

            $attr = $beneficiaryAttributes[$normKey];

            if (isset($attr['value_bool']) && $attr['value_bool'] !== null) {
                if ((int) $attr['value_bool'] === 1) {
                    return true;
                }
                continue;
            }

            if (isset($attr['value_text']) && $attr['value_text'] !== null) {
                $val = strtoupper(trim((string) $attr['value_text']));
                if (in_array($val, ['YES', '1', 'TRUE', 'Y'], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function decodeJsonList(?string $json): array
    {
        if ($json === null || trim($json) === '') {
            return [];
        }

        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }
}
