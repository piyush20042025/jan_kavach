<?php
namespace JanKavach\Libraries;

use JanKavach\Core\Auth;
use JanKavach\Core\Config;
use JanKavach\Core\Database;
use JanKavach\Core\Logger;

/**
 * SCHEME ELIGIBILITY / MATCHING ENGINE
 *
 * Implements Model 1: Deterministic Two-Tier Matching:
 * - Tier 1: Intrinsic Qualification Gate (Pass, Fail -> Not Eligible 0%, Unknown -> Needs Verification 0%)
 * - Tier 2: Document / Proof Verification Gate (Pass all qualifications -> Eligible 100% if all docs present,
 *           Potentially Eligible 100% if required documents/proof pending)
 *
 * Evaluation Scopes:
 * - Household-level schemes (evaluated against household profile and counts)
 * - Individual-child-level schemes (evaluated per child using child attributes)
 *
 * Residence Bases:
 * - Permanent domicile required
 * - Current residence accepted
 * - Either permanent or current state accepted
 * - National scheme
 * - Multiple explicitly applicable states
 */
class EligibilityEngine
{
    public const ELIGIBLE   = 'Eligible';
    public const POTENTIAL  = 'Potentially Eligible';
    public const VERIFY     = 'Needs Verification';
    public const NOT        = 'Not Eligible';

    private Database $db;
    private array $attributes = [];      // attribute_key => definition
    private array $lookupLabels = [];    // lookup_key => [code => label]
    private array $stateNames = [];
    private array $districtNames = [];
    private int $eligibleThreshold;
    private int $potentialThreshold;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->loadVocabulary();

        $this->eligibleThreshold  = (int)(Config::setting('eligible_threshold')
                                     ?? Config::get('matching.eligible_threshold', 90));
        $this->potentialThreshold = (int)(Config::setting('potential_threshold')
                                     ?? Config::get('matching.potential_threshold', 60));
    }

    // =================================================================
    // PROFILE ASSEMBLY
    // =================================================================

    /**
     * Build the attribute map the rules are evaluated against.
     * Values are returned raw; comparison handles typing.
     */
    public function buildProfile(int $beneficiaryId): array
    {
        $beneficiary = $this->db->selectOne(
            'SELECT b.*, h.annual_income, h.family_size, h.bpl_status, h.ration_card_type,
                    h.land_holding_acres, h.has_electricity, h.has_toilet, h.house_type AS hh_house_type,
                    h.earning_members, h.livestock_count
               FROM beneficiaries b
               LEFT JOIN beneficiary_households h ON h.beneficiary_id = b.id
              WHERE b.id = :id AND b.deleted_at IS NULL',
            ['id' => $beneficiaryId]
        );
        if (!$beneficiary) {
            return [];
        }

        $profile = [];

        // ---- columns that live on beneficiaries / households ---------
        foreach ($this->attributes as $key => $attr) {
            if (!in_array($attr['source'], ['beneficiary', 'household', 'geo'], true)) {
                continue;
            }
            $column = $attr['source_column'] ?: $key;
            if (array_key_exists($column, $beneficiary) && $beneficiary[$column] !== null) {
                $profile[$key] = $beneficiary[$column];
            }
        }
        // land_holding maps onto a differently named column
        if ($beneficiary['land_holding_acres'] !== null) {
            $profile['land_holding'] = $beneficiary['land_holding_acres'];
        }
        if (!empty($beneficiary['aadhaar_last4']) && empty($profile['aadhaar_last4'])) {
            $profile['aadhaar_last4'] = $beneficiary['aadhaar_last4'];
        }

        // ---- Address and Residence fields ----------------------------
        $profile['state_id'] = isset($beneficiary['state_id']) ? (int)$beneficiary['state_id'] : null;
        $profile['permanent_state_id'] = $profile['state_id'];
        $profile['district_id'] = isset($beneficiary['district_id']) ? (int)$beneficiary['district_id'] : null;
        $profile['permanent_district_id'] = $profile['district_id'];
        $profile['same_as_permanent_address'] = (int)($beneficiary['same_as_permanent_address'] ?? 0);

        $currState = $profile['same_as_permanent_address'] === 1
            ? $profile['state_id']
            : (isset($beneficiary['current_state_id']) && $beneficiary['current_state_id'] !== null ? (int)$beneficiary['current_state_id'] : null);
        $currDistrict = $profile['same_as_permanent_address'] === 1
            ? $profile['district_id']
            : (isset($beneficiary['current_district_id']) && $beneficiary['current_district_id'] !== null ? (int)$beneficiary['current_district_id'] : null);

        $profile['current_state_id'] = $currState;
        $profile['current_district_id'] = $currDistrict;

        $resStates = array_values(array_unique(array_filter([$profile['state_id'], $profile['current_state_id']])));
        $profile['residence_state_id'] = $resStates;

        // ---- assessment answers & profile attributes -----------------
        $rows = $this->db->select(
            'SELECT attribute_key, value_text, value_number, value_bool, value_date
               FROM beneficiary_profile_attributes WHERE beneficiary_id = :id',
            ['id' => $beneficiaryId]
        );
        foreach ($rows as $row) {
            $value = null;
            if ($row['value_bool'] !== null) {
                $value = (int)$row['value_bool'];
            } elseif ($row['value_number'] !== null) {
                $value = $row['value_number'] + 0;
            } elseif ($row['value_text'] !== null && $row['value_text'] !== '') {
                $value = $row['value_text'];
            } elseif ($row['value_date'] !== null) {
                $value = $row['value_date'];
            }
            if ($value !== null) {
                $profile[$row['attribute_key']] = $value;
            }
        }

        // ---- Household Members and Individual Child Profiles ----------
        $memberRows = $this->db->select(
            'SELECT id, beneficiary_id, name, relation, gender, dob, age, education_level, occupation, is_disabled, is_student, remarks
               FROM beneficiary_members
              WHERE beneficiary_id = :id
              ORDER BY id',
            ['id' => $beneficiaryId]
        );

        $children = [];
        foreach ($memberRows as $m) {
            $dobAge = (!empty($m['dob']) && function_exists('age_from_dob')) ? age_from_dob($m['dob']) : null;
            if ($dobAge === null && !empty($m['dob'])) {
                try {
                    $dobAge = (new \DateTime($m['dob']))->diff(new \DateTime('today'))->y;
                } catch (\Throwable $e) {}
            }
            $calcAge = ($dobAge !== null) ? $dobAge : ($m['age'] !== null ? (int)$m['age'] : null);

            $m['age'] = $calcAge;
            $m['is_student'] = (int)($m['is_student'] ?? 0);
            $m['is_disabled'] = (int)($m['is_disabled'] ?? 0);

            $rel = strtolower((string)($m['relation'] ?? ''));
            $isChild = in_array($rel, ['son', 'daughter', 'child'], true)
                       || ($calcAge !== null && $calcAge < 18);
            if ($isChild) {
                $children[] = $m;
            }
        }
        $profile['_children'] = $children;
        $profile['members']   = $memberRows;

        // ---- age falls back to the date of birth ---------------------
        if (empty($profile['age']) && !empty($beneficiary['dob'])) {
            $dobAge = function_exists('age_from_dob') ? age_from_dob($beneficiary['dob']) : null;
            if ($dobAge === null) {
                try {
                    $dobAge = (new \DateTime($beneficiary['dob']))->diff(new \DateTime('today'))->y;
                } catch (\Throwable $e) {}
            }
            $profile['age'] = $dobAge;
        }

        return $this->applyDerived($profile);
    }

    /**
     * Compute the attributes whose source is 'derived'. Keeping these in
     * one place means a scheme rule can use derived facts without separate inputs.
     */
    public function applyDerived(array $profile): array
    {
        // Senior citizen
        if (isset($profile['age']) && $profile['age'] !== '') {
            $profile['senior_citizen'] = ((int)$profile['age'] >= 60) ? 1 : 0;
        }

        // Disability
        if (isset($profile['disability_status'])) {
            $profile['has_disability'] = (strtoupper((string)$profile['disability_status']) !== 'NONE') ? 1 : 0;
        } elseif (isset($profile['disability_percent'])) {
            $profile['has_disability'] = ((float)$profile['disability_percent'] >= 40) ? 1 : 0;
        }
        if (isset($profile['doc_disability_card']) && $profile['doc_disability_card'] !== '' && $this->toBool($profile['doc_disability_card'])) {
            $profile['has_disability'] = 1;
        }

        // Farmer
        $farmerCat  = strtoupper((string)($profile['farmer_category'] ?? ''));
        $occupation = strtoupper((string)($profile['occupation'] ?? ''));
        if ($farmerCat !== '' || $occupation !== '') {
            $isFarmer = ($farmerCat !== '' && $farmerCat !== 'NOT_FARMER')
                     || in_array($occupation, ['CULTIVATOR', 'AGRI_LABOUR'], true);
            $profile['is_farmer'] = $isFarmer ? 1 : 0;
        }

        // Minority
        $category = strtoupper((string)($profile['social_category'] ?? ''));
        $religion = strtoupper((string)($profile['religion'] ?? ''));
        if ($category !== '' || $religion !== '') {
            $profile['is_minority'] = ($category === 'MIN'
                || in_array($religion, ['MUSLIM', 'CHRISTIAN', 'SIKH', 'BUDDHIST', 'JAIN', 'PARSI'], true)) ? 1 : 0;
        }

        // Ration card & BPL derivation from doc_ration_aay / doc_ration_phh
        $docRationAay = $profile['doc_ration_aay'] ?? '';
        $docRationPhh = $profile['doc_ration_phh'] ?? '';
        $isAay = $docRationAay !== '' && $this->toBool($docRationAay);
        $isPhh = $docRationPhh !== '' && $this->toBool($docRationPhh);
        $rationType = trim((string)($profile['ration_card_type'] ?? ''));
        if ($isAay || $isPhh || ($rationType !== '' && strtoupper($rationType) !== 'NONE')) {
            $profile['has_ration_card'] = 1;
            $profile['bpl_status'] = 'Yes';
            if ($rationType === '') {
                $profile['ration_card_type'] = $isAay ? 'AAY' : 'PHH';
            }
        } elseif (isset($profile['has_ration_card']) && $profile['has_ration_card'] !== '') {
            $profile['has_ration_card'] = $this->toBool($profile['has_ration_card']) ? 1 : 0;
        } elseif (strtoupper($rationType) === 'NONE') {
            $profile['has_ration_card'] = 0;
        }

        // Aadhaar, Bank Account & Certificate derivations
        if (!isset($profile['has_aadhaar']) || $profile['has_aadhaar'] === '') {
            if (
                !empty($profile['aadhaar_number'])
                || !empty($profile['aadhaar_last4'])
                || (isset($profile['doc_aadhaar']) && $profile['doc_aadhaar'] !== '' && $this->toBool($profile['doc_aadhaar']))
                || (isset($profile['doc_aadhaar_card']) && $profile['doc_aadhaar_card'] !== '' && $this->toBool($profile['doc_aadhaar_card']))
                || (isset($profile['phone_aadhaar_linked']) && $profile['phone_aadhaar_linked'] !== '' && $this->toBool($profile['phone_aadhaar_linked']))
            ) {
                $profile['has_aadhaar'] = 1;
            } elseif (isset($profile['doc_aadhaar']) && $profile['doc_aadhaar'] !== '' && !$this->toBool($profile['doc_aadhaar'])) {
                $profile['has_aadhaar'] = 0;
            }
        } else {
            $profile['has_aadhaar'] = $this->toBool($profile['has_aadhaar']) ? 1 : 0;
        }

        if (isset($profile['has_bank_account']) && $profile['has_bank_account'] !== '') {
            $rawBank = strtoupper(trim((string)$profile['has_bank_account']));
            if (in_array($rawBank, ['UNKNOWN', 'NA', 'N/A', 'NULL'], true)) {
                unset($profile['has_bank_account']);
            } else {
                $profile['has_bank_account'] = $this->toBool($profile['has_bank_account']) ? 1 : 0;
            }
        }

        if ((!isset($profile['has_income_certificate']) || $profile['has_income_certificate'] === '')
            && isset($profile['doc_income']) && $profile['doc_income'] !== '' && $this->toBool($profile['doc_income'])) {
            $profile['has_income_certificate'] = 1;
        }

        if ((!isset($profile['has_caste_certificate']) || $profile['has_caste_certificate'] === '')
            && isset($profile['doc_caste']) && $profile['doc_caste'] !== '' && $this->toBool($profile['doc_caste'])) {
            $profile['has_caste_certificate'] = 1;
        }

        // Earning status -> Annual income fallback
        $earningStatus = strtoupper(trim((string)($profile['earning_status'] ?? '')));
        if (in_array($earningStatus, ['NO', 'UNEMPLOYED'], true)
            && (!isset($profile['annual_income']) || $profile['annual_income'] === '')) {
            $profile['annual_income'] = 0;
        }

        // Transgender
        if (isset($profile['gender'])) {
            $profile['is_transgender'] = (strtolower((string)$profile['gender']) === 'other') ? 1 : 0;
        }

        // Residence state list
        $resStates = array_values(array_unique(array_filter([
            $profile['state_id'] ?? null,
            $profile['current_state_id'] ?? null
        ])));
        $profile['residence_state_id'] = $resStates;

        // Total children derivation
        // Derive total_children from girl_child_count + boy_child_count only when both source counts are known,
        // unless a verified total is explicitly supplied. Do not overwrite an explicitly recorded count.
        if (isset($profile['total_children']) && $profile['total_children'] !== '') {
            $profile['total_children'] = (int)$profile['total_children'];
        } elseif (array_key_exists('girl_child_count', $profile) && $profile['girl_child_count'] !== null && $profile['girl_child_count'] !== ''
               && array_key_exists('boy_child_count', $profile) && $profile['boy_child_count'] !== null && $profile['boy_child_count'] !== '') {
            $profile['total_children'] = (int)$profile['girl_child_count'] + (int)$profile['boy_child_count'];
        }

        // Check discrepancy between household counts and individual child roster
        $hasGirlCount  = array_key_exists('girl_child_count', $profile) && $profile['girl_child_count'] !== null && $profile['girl_child_count'] !== '';
        $hasBoyCount   = array_key_exists('boy_child_count', $profile) && $profile['boy_child_count'] !== null && $profile['boy_child_count'] !== '';
        $hasTotalCount = array_key_exists('total_children', $profile) && $profile['total_children'] !== null && $profile['total_children'] !== '';
        $childList     = $profile['_children'] ?? [];

        if ($hasTotalCount || $hasGirlCount || $hasBoyCount) {
            $rosterTotal = count($childList);
            $rosterGirls = count(array_filter($childList, fn($c) => strtolower((string)($c['gender'] ?? '')) === 'female'));
            $rosterBoys  = count(array_filter($childList, fn($c) => strtolower((string)($c['gender'] ?? '')) === 'male'));
            $discrepancy = false;
            $details = [];

            if ($hasTotalCount && (int)$profile['total_children'] !== $rosterTotal) {
                $discrepancy = true;
                $details[] = "Recorded total children (" . (int)$profile['total_children'] . ") differs from roster profiles ($rosterTotal)";
            }
            if ($hasGirlCount && (int)$profile['girl_child_count'] !== $rosterGirls) {
                $discrepancy = true;
                $details[] = "Recorded girl children (" . (int)$profile['girl_child_count'] . ") differs from roster girls ($rosterGirls)";
            }
            if ($hasBoyCount && (int)$profile['boy_child_count'] !== $rosterBoys) {
                $discrepancy = true;
                $details[] = "Recorded boy children (" . (int)$profile['boy_child_count'] . ") differs from roster boys ($rosterBoys)";
            }

            $profile['_child_discrepancy'] = $discrepancy;
            $profile['_child_discrepancy_details'] = $details;
        }

        return $profile;
    }

    // =================================================================
    // DOCUMENT & CHILD SCOPE CLASSIFICATION
    // =================================================================

    /**
     * Check if an attribute is a Document or Verification attribute (Tier 2).
     */
    public function isDocumentAttribute(string $key): bool
    {
        $attr = $this->attributes[$key] ?? null;
        if ($attr && strtolower((string)($attr['group_label'] ?? '')) === 'documents') {
            return true;
        }
        $lower = strtolower($key);
        if (str_starts_with($lower, 'doc_') || str_starts_with($lower, 'has_doc_')) {
            return true;
        }
        if (str_contains($lower, 'certificate') || str_contains($lower, '_cert')) {
            return true;
        }
        if (in_array($lower, [
            'has_aadhaar',
            'has_bank_account',
            'bank_aadhaar_linked',
            'phone_aadhaar_linked',
            'has_ration_card',
            'address_verification_status',
            'aadhaar_address_verification_status',
            'address_proof',
        ], true)) {
            return true;
        }
        return false;
    }

    /**
     * Clean document label using existing attribute labels where possible.
     */
    public function cleanDocumentLabel(string $attributeKey): string
    {
        static $known = [
            'has_aadhaar'                         => 'Aadhaar Card',
            'doc_aadhaar'                         => 'Aadhaar Card',
            'doc_pan'                             => 'PAN Card',
            'doc_voter_id'                        => 'Voter ID (EPIC)',
            'doc_birth_certificate'               => 'Birth Certificate',
            'doc_death_certificate'               => 'Death Certificate',
            'doc_ration_aay'                      => 'Ration Card',
            'doc_ration_phh'                      => 'Ration Card',
            'has_ration_card'                     => 'Ration Card',
            'doc_disability_card'                 => 'Disability Certificate / UDID',
            'has_income_certificate'              => 'Income Certificate',
            'has_caste_certificate'               => 'Caste Certificate',
            'has_disability_certificate'          => 'Disability Certificate / UDID',
            'has_bank_account'                    => 'Bank Account Details',
            'bank_account_available'              => 'Bank Account Details',
            'doc_bank_details'                    => 'Bank Account Details',
            'doc_bank_account_details'            => 'Bank Account Details',
            'bank_details_available'              => 'Bank Account Details',
            'doc_bank_passbook'                   => 'Bank Account Details',
            'bank_passbook_available'             => 'Bank Account Details',
            'has_bank_passbook'                   => 'Bank Account Details',
            'bank_aadhaar_linked'                 => 'Aadhaar-linked Bank Account',
            'phone_aadhaar_linked'                => 'Phone Linked to Aadhaar',
            'has_eshram'                          => 'e-Shram Card',
            'has_job_card'                        => 'MGNREGA Job Card',
            'has_abha'                            => 'ABHA (Health ID)',
            'address_verification_status'         => 'Address Proof / Verification',
            'aadhaar_address_verification_status' => 'Aadhaar Address Verification',
            'address_proof'                       => 'Address Proof',
            'doc_domicile_certificate'            => 'Domicile Certificate',
            'has_domicile_certificate'            => 'Domicile Certificate',
        ];

        if (isset($known[$attributeKey])) {
            return $known[$attributeKey];
        }

        $label = $this->attributeLabel($attributeKey);
        if (str_starts_with($label, 'Holds ')) {
            $label = substr($label, 6);
        }
        if (str_ends_with($label, ' Available')) {
            $label = substr($label, 0, -10);
        }
        return trim($label);
    }

    /**
     * Canonical document identity key for attribute-level document rules so aliases
     * deduplicate cleanly and never appear in both available and missing lists.
     */
    private function canonicalDocumentKey(string $attributeKey): string
    {
        static $map = [
            'has_aadhaar'                         => 'AADHAAR',
            'doc_aadhaar'                         => 'AADHAAR',
            'doc_aadhaar_card'                    => 'AADHAAR',
            'doc_pan'                             => 'PAN',
            'doc_voter_id'                        => 'VOTER_ID',
            'doc_birth_certificate'               => 'BIRTH_CERT',
            'doc_death_certificate'               => 'DEATH_CERT',
            'doc_ration_aay'                      => 'RATION_CARD',
            'doc_ration_phh'                      => 'RATION_CARD',
            'has_ration_card'                     => 'RATION_CARD',
            'doc_disability_card'                 => 'DISABILITY_CERT',
            'has_disability_certificate'          => 'DISABILITY_CERT',
            'has_income_certificate'              => 'INCOME_CERT',
            'doc_income'                          => 'INCOME_CERT',
            'has_caste_certificate'               => 'CASTE_CERT',
            'doc_caste'                           => 'CASTE_CERT',
            'doc_bank_details'                    => 'BANK_DETAILS',
            'doc_bank_account_details'            => 'BANK_DETAILS',
            'bank_account_available'              => 'BANK_DETAILS',
            'bank_details_available'              => 'BANK_DETAILS',
            'has_bank_account'                    => 'BANK_DETAILS',
            'doc_bank_passbook'                   => 'BANK_DETAILS',
            'bank_passbook_available'             => 'BANK_DETAILS',
            'has_bank_passbook'                   => 'BANK_DETAILS',
            'bank_aadhaar_linked'                 => 'ATTR_BANK_AADHAAR_LINKED',
            'phone_aadhaar_linked'                => 'ATTR_PHONE_AADHAAR_LINKED',
            'has_eshram'                          => 'ESHRAM',
            'has_job_card'                        => 'JOB_CARD',
            'has_abha'                            => 'ABHA',
            'doc_domicile_certificate'            => 'RESIDENCE',
            'has_domicile_certificate'            => 'RESIDENCE',
            'address_proof'                       => 'ADDRESS_PROOF',
            'address_verification_status'         => 'ADDRESS_VERIFICATION',
            'aadhaar_address_verification_status' => 'AADHAAR_ADDRESS_VERIFICATION',
        ];

        $lower = strtolower(trim($attributeKey));
        return $map[$lower] ?? ('ATTR_' . strtoupper($lower));
    }

    /**
     * Check if an attribute is scoped to an individual child/member.
     */
    public function isChildAttribute(string $key): bool
    {
        $lower = strtolower($key);
        return str_starts_with($lower, 'child_')
            || in_array($lower, ['child_gender', 'child_age', 'child_is_student', 'child_education_level', 'child_is_disabled'], true);
    }

    /**
     * Check if a scheme contains rules that apply to individual children.
     */
    public function isChildScopedScheme(array $rules): bool
    {
        foreach ($rules as $r) {
            $attr = $r['attribute_key'] ?? '';
            if ($this->isChildAttribute($attr)) {
                return true;
            }
            if (isset($r['rule_scope']) && in_array(strtolower((string)$r['rule_scope']), ['member', 'child'], true)) {
                return true;
            }
        }
        return false;
    }

    // =================================================================
    // EVALUATION ENGINE
    // =================================================================

    /**
     * Evaluate one scheme against a profile using Model 1: Deterministic Two-Tier Matching.
     * Supports both Household-level schemes and Individual-child-level schemes.
     */
    public function evaluateScheme(array $profile, int $schemeId, ?array $rules = null): array
    {
        if ($rules === null) {
            $rules = $this->rulesFor($schemeId);
        }

        if ($rules === []) {
            return [
                'scheme_id'                  => $schemeId,
                'match_percent'              => 0.0,
                'eligibility_status'         => self::VERIFY,
                'member_id'                  => 0,
                'member_name'                => null,
                'is_child_specific'          => false,
                'missing_documents'          => [],
                'available_documents'        => [],
                'missing_doc_count'          => 0,
                'passed'                     => [],
                'failed'                     => [],
                'unknown'                    => [],
                'qualification_failed'       => false,
                'qualification_unknown'      => true,
                'qualification_count'        => 0,
                'passed_qualification_count' => 0,
                'rules_total'                => 0,
                'rules_passed'               => 0,
                'rules_failed'               => 0,
                'rules_unknown'              => 0,
                'passed_reasons'             => [],
                'failed_reasons'             => [],
                'unknown_reasons'            => [],
                'reason_text'                => 'No eligibility rules have been configured for this scheme yet, so eligibility must be confirmed manually.',
            ];
        }

        // If scheme is scoped to individual children, evaluate child context
        if ($this->isChildScopedScheme($rules)) {
            $childOutcomes = $this->evaluateSchemeForChildren($profile, $schemeId, $rules);
            // Return the first/best qualifying outcome for single evaluation calls
            return $childOutcomes[0] ?? $this->evaluateSchemeSingle($profile, $schemeId, $rules);
        }

        $outcome = $this->evaluateSchemeSingle($profile, $schemeId, $rules);
        $outcome['member_id'] = 0;
        $outcome['member_name'] = null;
        $outcome['is_child_specific'] = false;
        return $outcome;
    }

    /**
     * Evaluate an individual-child-level scheme for all children in the household.
     * Returns an array of child outcomes (one per qualifying child, or best outcome if none qualify).
     */
    public function evaluateSchemeForChildren(array $profile, int $schemeId, array $rules): array
    {
        $children = $profile['_children'] ?? [];

        if ($children === []) {
            $hasChildren = $profile['has_children'] ?? null;
            $status = ($hasChildren === 0 || $hasChildren === 'No' || $hasChildren === false) ? self::NOT : self::VERIFY;
            return [[
                'scheme_id'                  => $schemeId,
                'match_percent'              => 0.0,
                'eligibility_status'         => $status,
                'member_id'                  => 0,
                'member_name'                => null,
                'is_child_specific'          => true,
                'missing_documents'          => [],
                'available_documents'        => [],
                'missing_doc_count'          => 0,
                'passed'                     => [],
                'failed'                     => [],
                'unknown'                    => [],
                'qualification_failed'       => $status === self::NOT,
                'qualification_unknown'      => $status === self::VERIFY,
                'qualification_count'        => 0,
                'passed_qualification_count' => 0,
                'rules_total'                => count($rules),
                'rules_passed'               => 0,
                'rules_failed'               => $status === self::NOT ? count($rules) : 0,
                'rules_unknown'              => $status === self::VERIFY ? count($rules) : 0,
                'passed_reasons'             => [],
                'failed_reasons'             => [],
                'unknown_reasons'            => [],
                'reason_text'                => $status === self::NOT
                    ? 'Not eligible because no children are recorded for this beneficiary.'
                    : 'Child eligibility could not be verified because child records are not yet complete.',
            ]];
        }

        $allOutcomes = [];
        $qualifying = [];

        foreach ($children as $child) {
            $childProfile = $profile;
            $childProfile['child_id']              = (int)$child['id'];
            $childProfile['child_name']            = $child['name'];
            $dobAge = (!empty($child['dob']) && function_exists('age_from_dob')) ? age_from_dob($child['dob']) : null;
            if ($dobAge === null && !empty($child['dob'])) {
                try {
                    $dobAge = (new \DateTime($child['dob']))->diff(new \DateTime('today'))->y;
                } catch (\Throwable $e) {}
            }
            $calcAge = ($dobAge !== null) ? $dobAge : (isset($child['age']) && $child['age'] !== null && $child['age'] !== '' ? (int)$child['age'] : null);

            $childProfile['child_gender']          = $child['gender'] ?? null;
            $childProfile['child_age']             = $calcAge;
            $childProfile['child_is_student']      = (int)($child['is_student'] ?? 0);
            $childProfile['child_education_level'] = $child['education_level'] ?? null;
            $childProfile['child_is_disabled']     = (int)($child['is_disabled'] ?? 0);

            // Also map general gender/age in child context
            $childProfile['gender']                = $child['gender'];
            $childProfile['age']                   = $calcAge;

            $outcome = $this->evaluateSchemeSingle($childProfile, $schemeId, $rules);
            $outcome['member_id']         = (int)$child['id'];
            $outcome['member_name']       = $child['name'];
            $outcome['is_child_specific'] = true;

            // Prefix reason with child name for clarity
            if (!empty($outcome['reason_text'])) {
                $outcome['reason_text'] = "[Child: {$child['name']}] " . $outcome['reason_text'];
            }

            $allOutcomes[] = $outcome;
            if ($outcome['eligibility_status'] === self::ELIGIBLE || $outcome['eligibility_status'] === self::POTENTIAL) {
                $qualifying[] = $outcome;
            }
        }

        if ($qualifying !== []) {
            return $qualifying;
        }

        $best = null;
        foreach ($allOutcomes as $cand) {
            if ($best === null || $this->isBetter($cand, $best)) {
                $best = $cand;
            }
        }
        return [$best];
    }

    /**
     * Evaluate a scheme against a single profile (household or child profile).
     */
    public function evaluateSchemeSingle(array $profile, int $schemeId, array $rules): array
    {
        $groups = [];
        foreach ($rules as $rule) {
            $groups[(int)$rule['rule_group']][] = $rule;
        }

        $best = null;
        foreach ($groups as $groupNo => $groupRules) {
            $outcome = $this->evaluateGroup($profile, $groupRules);
            $outcome['rule_group'] = $groupNo;

            if ($best === null || $this->isBetter($outcome, $best)) {
                $best = $outcome;
            }
        }

        $status  = $this->grade($best);
        $percent = (float)$best['percent'];

        return [
            'scheme_id'                  => $schemeId,
            'match_percent'              => $percent,
            'eligibility_status'         => $status,
            'missing_documents'          => $best['missing_documents'],
            'available_documents'        => $best['available_documents'],
            'missing_doc_count'          => count($best['missing_documents']),
            'passed'                     => $best['passed'],
            'failed'                     => $best['failed'],
            'unknown'                    => $best['unknown'],
            'qualification_failed'       => (bool)$best['qualification_failed'],
            'qualification_unknown'      => (bool)$best['qualification_unknown'],
            'qualification_count'        => (int)$best['qualification_count'],
            'passed_qualification_count' => (int)$best['passed_qualification_count'],
            'rules_total'                => count($best['passed']) + count($best['failed']) + count($best['unknown']),
            'rules_passed'               => count($best['passed']),
            'rules_failed'               => count($best['failed']),
            'rules_unknown'              => count($best['unknown']),
            'passed_reasons'             => $best['passed'],
            'failed_reasons'             => $best['failed'],
            'unknown_reasons'            => $best['unknown'],
            'reason_text'                => $this->explain($status, $best),
        ];
    }

    /**
     * Evaluate the rules of one group using Model 1: Deterministic Two-Tier Matching.
     *
     * Tier 1 (Qualification Gate):
     * - Every qualification condition must pass.
     * - If any qualification fails -> Not Eligible, 0% match.
     * - If any qualification is unknown -> Needs Verification, 0% match.
     * - Document requirements do not cause Tier 1 disqualification.
     *
     * Tier 2 (Document Gate):
     * - Evaluated only after all qualifications pass.
     * - If all required documents are available -> Eligible, 100% match.
     * - If required documents are missing -> Potentially Eligible, 100% match.
     */
    /**
     * Evaluate the rules of one group using Model 1: Deterministic Two-Tier Matching.
     *
     * TIER 1 — QUALIFICATION GATE:
     * - Evaluate all applicable intrinsic qualification conditions.
     * - If any mandatory qualification condition fails -> Not Eligible (0.0%).
     * - If any mandatory/required qualification attribute is missing or unknown -> Needs Verification (0.0%).
     * - Do not use rule weights to calculate qualification percentages.
     * - Do not reduce eligibility percentage when a soft rule fails.
     *
     * TIER 2 — DOCUMENT AND VERIFICATION GATE:
     * Only executed after all required qualification conditions pass (Tier 1 Gate passed).
     * - If required documents are missing or required address verification is pending -> Potentially Eligible (100.0%).
     * - If all required documents and verification conditions are satisfied -> Eligible (100.0%).
     */
    private function evaluateGroup(array $profile, array $rules): array
    {
        $passed = [];
        $failed = [];
        $unknown = [];
        $mandatoryCount = 0;
        $qualificationCount = 0;
        $passedQualificationCount = 0;
        $qualificationFailed = false;
        $qualificationUnknown = false;
        $missingByCanon = [];
        $availableByCanon = [];

        foreach ($rules as $rule) {
            $isMandatory = (int)($rule['is_mandatory'] ?? 0) === 1;
            if ($isMandatory) {
                $mandatoryCount++;
            }

            $key   = $rule['attribute_key'];
            $value = $profile[$key] ?? null;
            $label = $this->attributeLabel($key);
            $expected = $this->describeExpectation($rule);
            $isDoc = $this->isDocumentAttribute($key);

            if ($isDoc) {
                $docName  = $this->cleanDocumentLabel($key);
                $canonKey = $this->canonicalDocumentKey($key);

                if (!in_array($rule['operator'], ['is_set', 'not_set'], true)
                    && ($value === null || $value === '')) {
                    if ($docName !== '' && !isset($missingByCanon[$canonKey])) {
                        $missingByCanon[$canonKey] = $docName;
                    }
                    $unknown[] = [
                        'attribute'   => $key,
                        'label'       => $label,
                        'expected'    => $expected,
                        'message'     => $label . ' has not been recorded for this beneficiary',
                        'rule'        => $rule['description'],
                        'mandatory'   => $isMandatory,
                        'is_document' => true,
                    ];
                    continue;
                }

                if ($this->test($value, $rule)) {
                    if ($docName !== '' && !isset($availableByCanon[$canonKey])) {
                        $availableByCanon[$canonKey] = $docName;
                    }
                    $passed[] = [
                        'attribute'   => $key,
                        'label'       => $label,
                        'actual'      => $this->displayValue($key, $value),
                        'expected'    => $expected,
                        'message'     => $label . ' is ' . $this->displayValue($key, $value),
                        'rule'        => $rule['description'],
                        'is_document' => true,
                    ];
                } else {
                    if ($docName !== '' && !isset($missingByCanon[$canonKey])) {
                        $missingByCanon[$canonKey] = $docName;
                    }
                    $failed[] = [
                        'attribute'   => $key,
                        'label'       => $label,
                        'actual'      => $this->displayValue($key, $value),
                        'expected'    => $expected,
                        'message'     => $label . ' is ' . $this->displayValue($key, $value) . ', but the scheme requires ' . $expected,
                        'rule'        => $rule['description'],
                        'mandatory'   => $isMandatory,
                        'is_document' => true,
                    ];
                }
            } else {
                // Tier 1: Intrinsic Qualification Rule
                $qualificationCount++;

                if (!in_array($rule['operator'], ['is_set', 'not_set'], true)
                    && ($value === null || $value === '')) {
                    $qualificationUnknown = true;
                    $unknown[] = [
                        'attribute'   => $key,
                        'label'       => $label,
                        'expected'    => $expected,
                        'message'     => $label . ' has not been recorded for this beneficiary',
                        'rule'        => $rule['description'],
                        'mandatory'   => $isMandatory,
                        'is_document' => false,
                    ];
                    continue;
                }

                if ($this->test($value, $rule)) {
                    $passedQualificationCount++;
                    $passed[] = [
                        'attribute'   => $key,
                        'label'       => $label,
                        'actual'      => $this->displayValue($key, $value),
                        'expected'    => $expected,
                        'message'     => $label . ' is ' . $this->displayValue($key, $value),
                        'rule'        => $rule['description'],
                        'is_document' => false,
                    ];
                } else {
                    $qualificationFailed = true;
                    $failed[] = [
                        'attribute'   => $key,
                        'label'       => $label,
                        'actual'      => $this->displayValue($key, $value),
                        'expected'    => $expected,
                        'message'     => $label . ' is ' . $this->displayValue($key, $value) . ', but the scheme requires ' . $expected,
                        'rule'        => $rule['description'],
                        'mandatory'   => $isMandatory,
                        'is_document' => false,
                    ];
                }
            }
        }

        // Canonical deduplication: Missing = Required - Available; never appear in both.
        $missingByCanon = array_diff_key($missingByCanon, $availableByCanon);
        $missingDocs    = array_values(array_unique(array_filter($missingByCanon)));
        $availableDocs  = array_values(array_unique(array_filter($availableByCanon)));

        // Deterministic Two-Tier Grading: Canonical Model 1
        if ($qualificationFailed) {
            $status  = self::NOT;
            $percent = 0.0;
        } elseif ($qualificationUnknown) {
            $status  = self::VERIFY;
            $percent = 0.0;
        } else {
            // Tier 1 Qualification Gate Passed (100%)!
            $percent = 100.0;
            if (count($missingDocs) > 0) {
                // Tier 2: Required documents or address verification pending
                $status = self::POTENTIAL;
            } else {
                // Tier 2: All qualifications and document/verification requirements satisfied
                $status = self::ELIGIBLE;
            }
        }

        return [
            'passed'                     => $passed,
            'failed'                     => $failed,
            'unknown'                    => $unknown,
            'percent'                    => $percent,
            'status'                     => $status,
            'qualification_failed'       => $qualificationFailed,
            'qualification_unknown'      => $qualificationUnknown,
            'qualification_count'        => $qualificationCount,
            'passed_qualification_count' => $passedQualificationCount,
            'missing_documents'          => $missingDocs,
            'available_documents'        => $availableDocs,
            'missing_doc_count'          => count($missingDocs),
            'rule_count'                 => count($rules),
            'mandatory_count'            => $mandatoryCount,
            'mandatory_failed'           => $qualificationFailed,
        ];
    }

    /**
     * Prefer a group with higher eligibility status, fewer missing documents,
     * higher match percentage, or fewer unknowns.
     */
    private function isBetter(array $candidate, array $current): bool
    {
        $order = [
            self::ELIGIBLE  => 0,
            self::POTENTIAL => 1,
            self::VERIFY    => 2,
            self::NOT       => 3,
        ];

        $rankC = $order[$candidate['status'] ?? self::VERIFY] ?? 99;
        $rankCurrent = $order[$current['status'] ?? self::VERIFY] ?? 99;

        if ($rankC !== $rankCurrent) {
            return $rankC < $rankCurrent;
        }

        if (($candidate['status'] ?? '') === self::POTENTIAL) {
            $countC = count($candidate['missing_documents'] ?? []);
            $countCurrent = count($current['missing_documents'] ?? []);
            if ($countC !== $countCurrent) {
                return $countC < $countCurrent;
            }
        }

        if (abs((float)($candidate['percent'] ?? 0) - (float)($current['percent'] ?? 0)) > 0.001) {
            return (float)($candidate['percent'] ?? 0) > (float)($current['percent'] ?? 0);
        }

        return count($candidate['unknown'] ?? []) < count($current['unknown'] ?? []);
    }

    public function grade(array $outcome): string
    {
        return $outcome['status'] ?? self::VERIFY;
    }

    /**
     * Single comparison. Enum codes compare case-insensitively, numbers
     * numerically, booleans after normalisation.
     */
    private function test($value, array $rule): bool
    {
        $operator = $rule['operator'];
        $attrKey  = $rule['attribute_key'];
        $type     = $this->attributes[$attrKey]['data_type'] ?? 'string';

        $v1 = $rule['value1'];
        $v2 = $rule['value2'];
        $list = array_values(array_filter(array_map('trim',
                explode(',', (string)($rule['value_list'] ?? ''))), fn($s) => $s !== ''));

        switch ($operator) {
            case 'is_set':
                return $value !== null && $value !== '';
            case 'not_set':
                return $value === null || $value === '';
        }

        // Special handling for residence_state_id (array of states)
        if ($attrKey === 'residence_state_id' && is_array($value)) {
            $stateArray = array_map('intval', $value);
            return match ($operator) {
                'eq'      => in_array((int)$v1, $stateArray, true),
                'neq'     => !in_array((int)$v1, $stateArray, true),
                'any_of'  => array_intersect($stateArray, array_map('intval', $list)) !== [],
                'not_in'  => array_intersect($stateArray, array_map('intval', $list)) === [],
                default   => in_array((int)$v1, $stateArray, true),
            };
        }

        if (in_array($type, ['int', 'decimal'], true)) {
            $actual = (float)$value;
            return match ($operator) {
                'eq'      => abs($actual - (float)$v1) < 0.00001,
                'neq'     => abs($actual - (float)$v1) >= 0.00001,
                'gt'      => $actual >  (float)$v1,
                'gte'     => $actual >= (float)$v1,
                'lt'      => $actual <  (float)$v1,
                'lte'     => $actual <= (float)$v1,
                'between' => $actual >= (float)$v1 && $actual <= (float)$v2,
                'any_of'  => in_array((string)(0 + $actual), array_map(fn($x) => (string)(0 + (float)$x), $list), true),
                'not_in'  => !in_array((string)(0 + $actual), array_map(fn($x) => (string)(0 + (float)$x), $list), true),
                'contains'=> str_contains((string)$value, (string)$v1),
                default   => false,
            };
        }

        if ($type === 'bool') {
            $actual = $this->toBool($value);
            $want   = $this->toBool($v1);
            return match ($operator) {
                'eq'     => $actual === $want,
                'neq'    => $actual !== $want,
                'any_of' => in_array($actual ? '1' : '0', array_map(fn($x) => $this->toBool($x) ? '1' : '0', $list), true),
                'not_in' => !in_array($actual ? '1' : '0', array_map(fn($x) => $this->toBool($x) ? '1' : '0', $list), true),
                default  => false,
            };
        }

        if ($type === 'date') {
            $actual = strtotime((string)$value) ?: 0;
            return match ($operator) {
                'eq'      => $actual === (strtotime((string)$v1) ?: -1),
                'neq'     => $actual !== (strtotime((string)$v1) ?: -1),
                'gt'      => $actual >  (strtotime((string)$v1) ?: 0),
                'gte'     => $actual >= (strtotime((string)$v1) ?: 0),
                'lt'      => $actual <  (strtotime((string)$v1) ?: 0),
                'lte'     => $actual <= (strtotime((string)$v1) ?: 0),
                'between' => $actual >= (strtotime((string)$v1) ?: 0) && $actual <= (strtotime((string)$v2) ?: 0),
                default   => false,
            };
        }

        if ($type === 'set') {
            $lower   = fn($x) => mb_strtolower(trim((string)$x));
            $members = array_values(array_filter(
                array_map($lower, explode(',', (string)$value)),
                fn($m) => $m !== ''
            ));
            $wanted = array_map($lower, $list);

            return match ($operator) {
                'eq', 'contains' => in_array($lower($v1), $members, true),
                'neq'            => !in_array($lower($v1), $members, true),
                'any_of'         => array_intersect($members, $wanted) !== [],
                'not_in'         => array_intersect($members, $wanted) === [],
                default          => false,
            };
        }

        // string / enum
        $actual = mb_strtolower(trim((string)$value));
        $lower  = fn($x) => mb_strtolower(trim((string)$x));

        return match ($operator) {
            'eq'       => $actual === $lower($v1),
            'neq'      => $actual !== $lower($v1),
            'contains' => $v1 !== null && $v1 !== '' && str_contains($actual, $lower($v1)),
            'any_of'   => in_array($actual, array_map($lower, $list), true),
            'not_in'   => !in_array($actual, array_map($lower, $list), true),
            'gt', 'gte', 'lt', 'lte', 'between' => $this->compareOrdinal($actual, $rule, $operator),
            default    => false,
        };
    }

    /** Ordered comparison for enums that carry a numeric_value. */
    private function compareOrdinal(string $actual, array $rule, string $operator): bool
    {
        $lookupKey = $this->attributes[$rule['attribute_key']]['lookup_key'] ?? null;
        if (!$lookupKey) {
            return false;
        }
        $ordinals = $this->lookupOrdinals($lookupKey);
        $a = $ordinals[$actual] ?? null;
        $b = $ordinals[mb_strtolower(trim((string)$rule['value1']))] ?? null;
        if ($a === null || $b === null) {
            return false;
        }
        if ($operator === 'between') {
            $c = $ordinals[mb_strtolower(trim((string)$rule['value2']))] ?? null;
            return $c !== null && $a >= $b && $a <= $c;
        }
        return match ($operator) {
            'gt'  => $a >  $b,
            'gte' => $a >= $b,
            'lt'  => $a <  $b,
            'lte' => $a <= $b,
            default => false,
        };
    }

    private function toBool($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        return in_array(mb_strtolower(trim((string)$value)), ['1', 'yes', 'true', 'y', 'on'], true);
    }

    // =================================================================
    // MATCHING A BENEFICIARY AGAINST THE CATALOGUE
    // =================================================================

    /**
     * Evaluate every scheme applicable to the beneficiary's State(s) and National schemes.
     * Supports both permanent domicile and current residence.
     */
    public function matchBeneficiary(int $beneficiaryId, bool $includeNotEligible = true): array
    {
        $profile = $this->buildProfile($beneficiaryId);
        if ($profile === []) {
            return [];
        }

        $stateId = isset($profile['state_id']) ? (int)$profile['state_id'] : null;
        $currStateId = isset($profile['current_state_id']) ? (int)$profile['current_state_id'] : null;

        $schemes = $this->applicableSchemes($stateId, $currStateId);
        $rulesByScheme = $this->rulesForSchemes(array_column($schemes, 'id'));

        $results = [];
        foreach ($schemes as $scheme) {
            $schemeId = (int)$scheme['id'];
            $schemeRules = $rulesByScheme[$schemeId] ?? [];

            if ($this->isChildScopedScheme($schemeRules)) {
                $childOutcomes = $this->evaluateSchemeForChildren($profile, $schemeId, $schemeRules);
                foreach ($childOutcomes as $outcome) {
                    if (!$includeNotEligible && $outcome['eligibility_status'] === self::NOT) {
                        continue;
                    }
                    $outcome = $this->enrichOutcome($outcome, $scheme, $beneficiaryId);
                    $results[] = $outcome;
                }
            } else {
                $outcome = $this->evaluateScheme($profile, $schemeId, $schemeRules);
                if (!$includeNotEligible && $outcome['eligibility_status'] === self::NOT) {
                    continue;
                }
                $outcome = $this->enrichOutcome($outcome, $scheme, $beneficiaryId);
                $results[] = $outcome;
            }
        }

        // Scheme sorting:
        // 1. Eligible, 2. Potentially Eligible (fewer missing docs first), 3. Needs Verification, 4. Not Eligible
        // Ties: scheme priority first (NULL last), then scheme ID ascending, then member_id ascending.
        usort($results, function ($a, $b) {
            $order = [
                self::ELIGIBLE  => 0,
                self::POTENTIAL => 1,
                self::VERIFY    => 2,
                self::NOT       => 3,
            ];
            $cmp = ($order[$a['eligibility_status']] ?? 99) <=> ($order[$b['eligibility_status']] ?? 99);
            if ($cmp !== 0) {
                return $cmp;
            }

            if ($a['eligibility_status'] === self::POTENTIAL) {
                $countA = (int)($a['missing_doc_count'] ?? count($a['missing_documents'] ?? []));
                $countB = (int)($b['missing_doc_count'] ?? count($b['missing_documents'] ?? []));
                if ($countA !== $countB) {
                    return $countA <=> $countB;
                }
            }

            $pA = $a['priority_id'] ?? null;
            $pB = $b['priority_id'] ?? null;
            $hasPA = ($pA !== null && $pA !== '');
            $hasPB = ($pB !== null && $pB !== '');
            if ($hasPA !== $hasPB) {
                return $hasPA ? -1 : 1;
            }
            if ($hasPA && (int)$pA !== (int)$pB) {
                return (int)$pA <=> (int)$pB;
            }

            $idA = (int)($a['scheme_id'] ?? $a['id'] ?? 0);
            $idB = (int)($b['scheme_id'] ?? $b['id'] ?? 0);
            if ($idA !== $idB) {
                return $idA <=> $idB;
            }

            $mA = (int)($a['member_id'] ?? 0);
            $mB = (int)($b['member_id'] ?? 0);
            return $mA <=> $mB;
        });

        return $results;
    }

    /**
     * Enrich an evaluation outcome with scheme catalog metadata.
     */
    private function enrichOutcome(array $outcome, array $scheme, int $beneficiaryId): array
    {
        $outcome['scheme_name']       = $scheme['name'];
        $outcome['scheme_short_name'] = $scheme['short_name'];
        $outcome['scheme_code']       = $scheme['scheme_code'];
        $outcome['scheme_level']      = $scheme['scheme_level'];
        $outcome['theme_name']        = $scheme['theme_name'] ?? null;
        $outcome['priority_id']       = $scheme['priority_id'] ?? null;

        return $outcome;
    }

    /**
     * Run the match and store the outcome, then refresh the beneficiary's
     * status stamps. Returns the recorded outcome rows.
     */
    public function matchAndStore(int $beneficiaryId, bool $includeNotEligible = true): array
    {
        $results = $this->matchBeneficiary($beneficiaryId, $includeNotEligible);
        $now     = date('Y-m-d H:i:s');
        $userId  = Auth::check() ? Auth::id() : null;

        $saveOperation = function () use ($beneficiaryId, $results, $now, $userId) {
            $this->db->execute('DELETE FROM beneficiary_scheme_matches WHERE beneficiary_id = :id',
                ['id' => $beneficiaryId]);

            foreach ($results as $r) {
                $this->db->insert('beneficiary_scheme_matches', [
                    'beneficiary_id'     => $beneficiaryId,
                    'scheme_id'          => $r['scheme_id'],
                    'member_id'          => (int)($r['member_id'] ?? 0),
                    'member_name'        => $r['member_name'] ?? null,
                    'match_percent'      => $r['match_percent'],
                    'eligibility_status' => $r['eligibility_status'],
                    'rules_total'        => $r['rules_total'],
                    'rules_passed'       => $r['rules_passed'],
                    'rules_failed'       => $r['rules_failed'],
                    'rules_unknown'      => $r['rules_unknown'],
                    'passed_reasons'     => $this->jsonReasons($r['passed_reasons']),
                    'failed_reasons'     => $this->jsonReasons($r['failed_reasons']),
                    'unknown_reasons'    => $this->jsonReasons($r['unknown_reasons']),
                    'missing_documents'  => json_encode($r['missing_documents'] ?? [], JSON_UNESCAPED_UNICODE),
                    'missing_doc_count'  => $r['missing_doc_count'] ?? 0,
                    'reason_text'        => mb_substr($r['reason_text'], 0, 1000),
                    'matched_at'         => $now,
                    'matched_by'         => $userId,
                ]);
            }

            $eligible = 0;
            foreach ($results as $r) {
                if ($r['eligibility_status'] !== self::NOT) {
                    $eligible++;
                }
            }

            $update = ['last_matched_at' => $now];
            if ($eligible > 0) {
                $current = $this->db->scalar('SELECT record_status FROM beneficiaries WHERE id = :id',
                    ['id' => $beneficiaryId]);
                if (in_array($current, ['Registered', 'Assessed'], true)) {
                    $update['record_status'] = 'Matched';
                }
            }
            $this->db->update('beneficiaries', $update, ['id' => $beneficiaryId]);
        };

        if ($this->db->pdo()->inTransaction()) {
            $saveOperation();
        } else {
            $this->db->transaction($saveOperation);
        }

        return $results;
    }

    /**
     * Run a match simulation without storing it.
     */
    public function simulate(array $profile, ?int $stateId = null, int $limit = 50): array
    {
        $profile = $this->applyDerived($profile);
        $stateId = $stateId ?: ($profile['state_id'] ?? null);
        $currStateId = $profile['current_state_id'] ?? null;

        $schemes = $this->applicableSchemes($stateId, $currStateId);
        $rulesByScheme = $this->rulesForSchemes(array_column($schemes, 'id'));

        $results = [];
        foreach ($schemes as $scheme) {
            $schemeId = (int)$scheme['id'];
            $schemeRules = $rulesByScheme[$schemeId] ?? [];

            if ($this->isChildScopedScheme($schemeRules)) {
                $childOutcomes = $this->evaluateSchemeForChildren($profile, $schemeId, $schemeRules);
                foreach ($childOutcomes as $outcome) {
                    $outcome['scheme_name']       = $scheme['name'];
                    $outcome['scheme_short_name'] = $scheme['short_name'];
                    $outcome['scheme_code']       = $scheme['scheme_code'];
                    $outcome['scheme_level']      = $scheme['scheme_level'];
                    $outcome['theme_name']        = $scheme['theme_name'] ?? null;
                    $outcome['priority_id']       = $scheme['priority_id'] ?? null;
                    $results[] = $outcome;
                }
            } else {
                $outcome = $this->evaluateScheme($profile, $schemeId, $schemeRules);
                $outcome['scheme_name']       = $scheme['name'];
                $outcome['scheme_short_name'] = $scheme['short_name'];
                $outcome['scheme_code']       = $scheme['scheme_code'];
                $outcome['scheme_level']      = $scheme['scheme_level'];
                $outcome['theme_name']        = $scheme['theme_name'] ?? null;
                $outcome['priority_id']       = $scheme['priority_id'] ?? null;
                $results[] = $outcome;
            }
        }

        usort($results, function ($a, $b) {
            $order = [
                self::ELIGIBLE  => 0,
                self::POTENTIAL => 1,
                self::VERIFY    => 2,
                self::NOT       => 3,
            ];
            $cmp = ($order[$a['eligibility_status']] ?? 99) <=> ($order[$b['eligibility_status']] ?? 99);
            if ($cmp !== 0) {
                return $cmp;
            }

            if ($a['eligibility_status'] === self::POTENTIAL) {
                $countA = (int)($a['missing_doc_count'] ?? count($a['missing_documents'] ?? []));
                $countB = (int)($b['missing_doc_count'] ?? count($b['missing_documents'] ?? []));
                if ($countA !== $countB) {
                    return $countA <=> $countB;
                }
            }

            $pA = $a['priority_id'] ?? null;
            $pB = $b['priority_id'] ?? null;
            $hasPA = ($pA !== null && $pA !== '');
            $hasPB = ($pB !== null && $pB !== '');
            if ($hasPA !== $hasPB) {
                return $hasPA ? -1 : 1;
            }
            if ($hasPA && (int)$pA !== (int)$pB) {
                return (int)$pA <=> (int)$pB;
            }

            $idA = (int)($a['scheme_id'] ?? $a['id'] ?? 0);
            $idB = (int)($b['scheme_id'] ?? $b['id'] ?? 0);
            if ($idA !== $idB) {
                return $idA <=> $idB;
            }

            $mA = (int)($a['member_id'] ?? 0);
            $mB = (int)($b['member_id'] ?? 0);
            return $mA <=> $mB;
        });

        return array_slice($results, 0, $limit);
    }

    // =================================================================
    // SUPPORTING QUERIES
    // =================================================================

    /**
     * Active schemes that apply nationally or in the given State(s).
     * Includes the union of permanent and current state applicability plus national schemes.
     */
    public function applicableSchemes(?int $stateId, ?int $currentStateId = null): array
    {
        $sql = "SELECT s.id, s.scheme_code, s.name, s.short_name, s.scheme_level, s.state_id, s.priority_id,
                       th.name AS theme_name
                  FROM schemes s
                  LEFT JOIN scheme_themes th ON th.id = s.theme_id
                 WHERE s.deleted_at IS NULL
                   AND s.is_active = 1
                   AND s.scheme_status <> 'Discontinued'";
        $bindings = [];

        $states = array_values(array_unique(array_filter([$stateId, $currentStateId])));
        if ($states !== []) {
            $p1 = [];
            $p2 = [];
            foreach ($states as $i => $st) {
                $k1 = 'st1_' . $i;
                $k2 = 'st2_' . $i;
                $p1[] = ':' . $k1;
                $p2[] = ':' . $k2;
                $bindings[$k1] = (int)$st;
                $bindings[$k2] = (int)$st;
            }
            $inList1 = implode(', ', $p1);
            $inList2 = implode(', ', $p2);
            $sql .= " AND (s.scheme_level = 'National'
                           OR s.state_id IN ($inList1)
                           OR EXISTS (SELECT 1 FROM scheme_states ss
                                       WHERE ss.scheme_id = s.id AND ss.state_id IN ($inList2)))";
        } else {
            $sql .= " AND s.scheme_level = 'National'";
        }

        return $this->db->select($sql . ' ORDER BY s.id', $bindings);
    }

    public function rulesFor(int $schemeId): array
    {
        return $this->db->select(
            'SELECT * FROM scheme_eligibility_rules
              WHERE scheme_id = :id AND is_active = 1
              ORDER BY rule_group, sort_order, id',
            ['id' => $schemeId]
        );
    }

    /** One query for many schemes, so matching stays a handful of round trips. */
    private function rulesForSchemes(array $schemeIds): array
    {
        if ($schemeIds === []) {
            return [];
        }
        [$holders, $bindings] = Database::inClause(array_map('intval', $schemeIds), 'sid');
        $rows = $this->db->select(
            "SELECT * FROM scheme_eligibility_rules
              WHERE is_active = 1 AND scheme_id IN ({$holders})
              ORDER BY scheme_id, rule_group, sort_order, id",
            $bindings
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int)$row['scheme_id']][] = $row;
        }
        return $out;
    }

    /**
     * Mandatory scheme documents the beneficiary has not uploaded.
     */
    public function missingDocuments(int $beneficiaryId, int $schemeId): array
    {
        $rows = $this->db->select(
            "SELECT DISTINCT dt.id, dt.code, dt.name
               FROM scheme_documents sd
               JOIN document_types dt ON dt.id = sd.document_type_id
              WHERE sd.scheme_id = :scheme
                AND sd.is_mandatory = 1
                AND dt.is_active = 1
                AND NOT EXISTS (
                      SELECT 1 FROM beneficiary_documents bd
                       WHERE bd.beneficiary_id = :ben
                         AND bd.document_type_id = sd.document_type_id
                         AND bd.verification_status <> 'Rejected')
              ORDER BY sd.sort_order, dt.name",
            ['scheme' => $schemeId, 'ben' => $beneficiaryId]
        );
        $names = [];
        foreach ($rows as $row) {
            $code = strtoupper(trim((string)($row['code'] ?? '')));
            $name = in_array($code, ['BANK_PASSBOOK', 'BANK_PASS_BOOK', 'BANK_DETAILS'], true)
                ? 'Bank Account Details'
                : (string)($row['name'] ?? '');
            if ($name !== '') {
                $names[] = $name;
            }
        }
        return array_values(array_unique($names));
    }

    // =================================================================
    // EXPLANATION
    // =================================================================

    private function explain(string $status, array $outcome): string
    {
        $passed = array_map(fn($r) => $r['label'] . ' is ' . $r['actual'], $outcome['passed'] ?? []);
        $failed = array_map(fn($r) => $r['label'] . ' is ' . $r['actual'] . ' (needs ' . $r['expected'] . ')', $outcome['failed'] ?? []);
        $unknown = array_map(fn($r) => $r['label'], $outcome['unknown'] ?? []);
        $missingDocs = $outcome['missing_documents'] ?? [];

        $parts = [];

        if ($status === self::NOT) {
            $blockers = array_map(
                fn($r) => $r['label'] . ' is ' . $r['actual'] . ' but the scheme requires ' . $r['expected'],
                array_filter($outcome['failed'] ?? [], fn($r) => empty($r['is_document']))
            );
            if ($blockers === []) {
                $blockers = array_map(
                    fn($r) => $r['label'] . ' is ' . $r['actual'] . ' but the scheme requires ' . $r['expected'],
                    $outcome['failed'] ?? []
                );
            }
            $parts[] = 'Not eligible because ' . implode('; ', array_slice($blockers, 0, 3)) . '.';
            if ($passed) {
                $parts[] = 'Other conditions met: ' . implode(', ', array_slice($passed, 0, 4)) . '.';
            }
            return implode(' ', $parts);
        }

        if ($status === self::VERIFY) {
            $unkQualifications = array_map(
                fn($r) => $r['label'],
                array_filter($outcome['unknown'] ?? [], fn($r) => empty($r['is_document']))
            );
            if ($unkQualifications) {
                $parts[] = 'Still to confirm: ' . implode(', ', array_slice($unkQualifications, 0, 5)) . '.';
            } elseif ($unknown) {
                $parts[] = 'Still to confirm: ' . implode(', ', array_slice($unknown, 0, 5)) . '.';
            }
            if ($passed) {
                $parts[] = 'Conditions met so far: ' . implode(', ', array_slice($passed, 0, 4)) . '.';
            }
            if ($parts === []) {
                $parts[] = 'Eligibility could not be determined from the information recorded so far.';
            }
            return implode(' ', $parts);
        }

        if ($status === self::POTENTIAL) {
            if ($passed) {
                $parts[] = 'Matched because ' . implode(', ', array_slice($passed, 0, 5)) . '.';
            }
            if ($missingDocs) {
                $parts[] = 'Required document(s) still needed: ' . implode(', ', array_slice($missingDocs, 0, 5)) . '.';
            }
            if ($parts === []) {
                $parts[] = 'Potentially eligible pending document submission.';
            }
            return implode(' ', $parts);
        }

        // ELIGIBLE
        if ($passed) {
            $parts[] = 'Matched because ' . implode(', ', array_slice($passed, 0, 5)) . '.';
        }
        $parts[] = 'All qualification criteria and document requirements are met.';
        return implode(' ', $parts);
    }

    /** Human phrase for the right-hand side of a rule. */
    private function describeExpectation(array $rule): string
    {
        $key  = $rule['attribute_key'];
        $type = $this->attributes[$key]['data_type'] ?? 'string';
        $unit = $this->attributes[$key]['unit'] ?? null;

        $fmt = function ($v) use ($key, $type, $unit) {
            $shown = $this->displayValue($key, $v);
            if ($unit && in_array($type, ['int', 'decimal'], true) && $unit !== '%') {
                return $shown . ' ' . $unit;
            }
            if ($unit === '%') {
                return $shown . '%';
            }
            return $shown;
        };

        $list = array_values(array_filter(array_map('trim',
                explode(',', (string)($rule['value_list'] ?? '')))));

        return match ($rule['operator']) {
            'eq'       => $fmt($rule['value1']),
            'neq'      => 'anything other than ' . $fmt($rule['value1']),
            'gt'       => 'more than ' . $fmt($rule['value1']),
            'gte'      => $fmt($rule['value1']) . ' or above',
            'lt'       => 'less than ' . $fmt($rule['value1']),
            'lte'      => $fmt($rule['value1']) . ' or below',
            'between'  => $fmt($rule['value1']) . ' to ' . $fmt($rule['value2']),
            'contains' => 'text containing "' . $rule['value1'] . '"',
            'any_of'   => 'one of ' . implode(', ', array_map($fmt, $list)),
            'not_in'   => 'none of ' . implode(', ', array_map($fmt, $list)),
            'is_set'   => 'to be recorded',
            'not_set'  => 'to be blank',
            default    => (string)$rule['value1'],
        };
    }

    /** Render a stored code as the label a user would recognise. */
    public function displayValue(string $attributeKey, $value): string
    {
        if ($value === null || $value === '') {
            return 'not recorded';
        }
        $attr = $this->attributes[$attributeKey] ?? null;

        if ($attributeKey === 'state_id' || $attributeKey === 'current_state_id') {
            return $this->stateNames[(int)$value] ?? ('State #' . (int)$value);
        }
        if ($attributeKey === 'district_id' || $attributeKey === 'current_district_id') {
            return $this->districtNames[(int)$value] ?? ('District #' . (int)$value);
        }
        if ($attr && $attr['data_type'] === 'bool') {
            return $this->toBool($value) ? 'Yes' : 'No';
        }
        if ($attr && $attr['lookup_key']) {
            $labels = $this->lookupLabels($attr['lookup_key']);
            $key = mb_strtolower(trim((string)$value));
            if (isset($labels[$key])) {
                return $labels[$key];
            }
        }
        if ($attr && $attr['data_type'] === 'decimal' && $attr['unit'] === 'INR') {
            return function_exists('money') ? money($value) : '₹' . number_format((float)$value, 2);
        }
        if ($attr && in_array($attr['data_type'], ['int', 'decimal'], true)) {
            return rtrim(rtrim(number_format((float)$value, 2, '.', ','), '0'), '.');
        }
        return (string)$value;
    }

    public function attributeLabel(string $key): string
    {
        return $this->attributes[$key]['label'] ?? ucwords(str_replace('_', ' ', $key));
    }

    public function attributes(): array
    {
        return $this->attributes;
    }

    /** Attribute definitions grouped for the rule-builder UI. */
    public function attributesByGroup(): array
    {
        $out = [];
        foreach ($this->attributes as $key => $attr) {
            $out[$attr['group_label'] ?: 'General'][$key] = $attr;
        }
        return $out;
    }

    public function operators(): array
    {
        return [
            'eq'       => 'Equal To',
            'neq'      => 'Not Equal To',
            'gt'       => 'Greater Than',
            'gte'      => 'Greater Than or Equal',
            'lt'       => 'Less Than',
            'lte'      => 'Less Than or Equal',
            'between'  => 'Between',
            'contains' => 'Contains',
            'any_of'   => 'Any Of',
            'not_in'   => 'None Of',
            'is_set'   => 'Is Recorded',
            'not_set'  => 'Is Not Recorded',
        ];
    }

    // =================================================================
    // VOCABULARY CACHE
    // =================================================================

    private function loadVocabulary(): void
    {
        foreach ($this->db->select(
            'SELECT attribute_key, label, data_type, lookup_key, source, source_column,
                    unit, group_label, description, allowed_operators
               FROM eligibility_attributes WHERE is_active = 1
              ORDER BY sort_order, label') as $row) {
            $this->attributes[$row['attribute_key']] = $row;
        }

        foreach ($this->db->select('SELECT id, name FROM states') as $row) {
            $this->stateNames[(int)$row['id']] = $row['name'];
        }
        foreach ($this->db->select('SELECT id, name FROM districts') as $row) {
            $this->districtNames[(int)$row['id']] = $row['name'];
        }
    }

    private function lookupLabels(string $lookupKey): array
    {
        if (isset($this->lookupLabels[$lookupKey])) {
            return $this->lookupLabels[$lookupKey];
        }
        $map = [];
        foreach ($this->db->select(
            'SELECT code, label FROM lookup_options WHERE lookup_key = :k ORDER BY sort_order',
            ['k' => $lookupKey]) as $row) {
            $map[mb_strtolower($row['code'])] = $row['label'];
        }
        return $this->lookupLabels[$lookupKey] = $map;
    }

    private function lookupOrdinals(string $lookupKey): array
    {
        static $cache = [];
        if (isset($cache[$lookupKey])) {
            return $cache[$lookupKey];
        }
        $map = [];
        foreach ($this->db->select(
            'SELECT code, numeric_value, sort_order FROM lookup_options
              WHERE lookup_key = :k ORDER BY sort_order', ['k' => $lookupKey]) as $row) {
            $map[mb_strtolower($row['code'])] = $row['numeric_value'] !== null
                ? (float)$row['numeric_value']
                : (float)$row['sort_order'];
        }
        return $cache[$lookupKey] = $map;
    }

    private function jsonReasons(array $reasons): string
    {
        $slim = array_map(fn($r) => [
            'label'     => $r['label']    ?? null,
            'actual'    => $r['actual']   ?? null,
            'expected'  => $r['expected'] ?? null,
            'message'   => $r['message']  ?? null,
            'rule'      => $r['rule']     ?? null,
            'mandatory' => !empty($r['mandatory']),
        ], $reasons);

        return json_encode(array_slice($slim, 0, 40), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}