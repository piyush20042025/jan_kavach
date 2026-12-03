<?php

namespace JanKavach\Controllers\mobile_api;

use JanKavach\Core\Controller;
use JanKavach\Core\Response;
use JanKavach\Core\Validator;
use JanKavach\Middleware\mobile_api\AuthMiddleware;
use JanKavach\Libraries\EligibilityEngine;

class BeneficiaryMemberController extends Controller
{
    /**
     * Verify that the beneficiary exists and belongs to the coordinator.
     */
    private function assertBeneficiaryAccess(int $beneficiaryId, int $userId): array
    {
        $beneficiary = $this->db->selectOne(
            'SELECT id, name, beneficiary_code, field_user_id
               FROM beneficiaries
              WHERE id = :id AND deleted_at IS NULL',
            ['id' => $beneficiaryId]
        );

        if (!$beneficiary) {
            Response::error('Beneficiary not found.', null, 404);
        }

        if ((int)$beneficiary['field_user_id'] !== $userId) {
            Response::error('Unauthorised access to beneficiary.', null, 403);
        }

        return $beneficiary;
    }

    private function resolveAge(?string $dob, $explicitAge = null): ?int
    {
        if (!empty($dob)) {
            if (function_exists('age_from_dob')) {
                $calc = age_from_dob($dob);
                if ($calc !== null) {
                    return $calc;
                }
            }
            try {
                return (new \DateTime($dob))->diff(new \DateTime('today'))->y;
            } catch (\Throwable $e) {}
        }
        return ($explicitAge !== null && $explicitAge !== '') ? (int)$explicitAge : null;
    }

    /**
     * GET /api/mobile/user/beneficiaries/{id}/members
     */
    public function index(int $id): void
    {
        $user = AuthMiddleware::user();
        if (!$user) {
            Response::error('Unauthorised.', null, 401);
        }

        $this->assertBeneficiaryAccess($id, (int)$user['id']);

        $members = $this->db->select(
            'SELECT id, beneficiary_id, name, relation, gender, dob, age,
                    education_level, occupation, is_disabled, is_student, remarks, created_at
               FROM beneficiary_members
              WHERE beneficiary_id = :id
              ORDER BY id ASC',
            ['id' => $id]
        );

        $formatted = array_map(function ($m) {
            $calcAge = $this->resolveAge($m['dob'] ?? null, $m['age'] ?? null);

            return [
                'id'              => (int)$m['id'],
                'beneficiary_id'  => (int)$m['beneficiary_id'],
                'name'            => $m['name'],
                'relation'        => $m['relation'],
                'gender'          => $m['gender'],
                'dob'             => $m['dob'],
                'age'             => $calcAge,
                'education_level' => $m['education_level'],
                'occupation'      => $m['occupation'],
                'is_disabled'     => (bool)$m['is_disabled'],
                'is_student'      => (bool)$m['is_student'],
                'remarks'         => $m['remarks'],
                'created_at'      => $m['created_at'],
            ];
        }, $members);

        // Discrepancy checks against household counts
        $engine = new EligibilityEngine($this->db);
        $profile = $engine->buildProfile($id);

        Response::success([
            'members'              => $formatted,
            'total_count'          => count($formatted),
            'has_discrepancy'      => !empty($profile['_child_discrepancy']),
            'discrepancy_details'  => $profile['_child_discrepancy_details'] ?? [],
        ], 'Members fetched successfully.');
    }

    /**
     * POST /api/mobile/user/beneficiaries/{id}/members
     */
    public function store(int $id): void
    {
        $user = AuthMiddleware::user();
        if (!$user) {
            Response::error('Unauthorised.', null, 401);
        }

        $this->assertBeneficiaryAccess($id, (int)$user['id']);
        $data = $this->request->all();

        $validator = Validator::make($data, [
            'name'     => 'required|string|max:150|no_html',
            'relation' => 'nullable|string|max:60',
            'gender'   => 'nullable|in:Male,Female,Other',
            'dob'      => 'nullable|date',
            'age'      => 'nullable|integer|between:0,120',
        ]);

        if ($validator->fails()) {
            Response::error('Validation failed.', $validator->errors(), 422);
        }

        $dob = !empty($data['dob']) ? date('Y-m-d', strtotime((string)$data['dob'])) : null;
        $age = $this->resolveAge($dob, $data['age'] ?? null);

        $memberId = (int)$this->db->insert('beneficiary_members', [
            'beneficiary_id'  => $id,
            'name'            => mb_substr(trim((string)$data['name']), 0, 150),
            'relation'        => isset($data['relation']) ? mb_substr(trim((string)$data['relation']), 0, 60) : null,
            'gender'          => in_array($data['gender'] ?? '', ['Male', 'Female', 'Other'], true) ? $data['gender'] : null,
            'dob'             => $dob,
            'age'             => $age,
            'education_level' => isset($data['education_level']) ? mb_substr(trim((string)$data['education_level']), 0, 60) : null,
            'occupation'      => isset($data['occupation']) ? mb_substr(trim((string)$data['occupation']), 0, 80) : null,
            'is_disabled'     => !empty($data['is_disabled']) ? 1 : 0,
            'is_student'      => !empty($data['is_student']) ? 1 : 0,
            'remarks'         => isset($data['remarks']) ? mb_substr(trim((string)$data['remarks']), 0, 255) : null,
        ]);

        // Re-run matching immediately
        $engine = new EligibilityEngine($this->db);
        $engine->matchAndStore($id, true);

        Response::success([
            'id'             => $memberId,
            'beneficiary_id' => $id,
            'name'           => $data['name'],
            'age'            => $age,
            'dob'            => $dob,
        ], 'Household member added successfully.', 201);
    }

    /**
     * PUT/POST /api/mobile/user/beneficiaries/{id}/members/{memberId}
     */
    public function update(int $id, int $memberId): void
    {
        $user = AuthMiddleware::user();
        if (!$user) {
            Response::error('Unauthorised.', null, 401);
        }

        $this->assertBeneficiaryAccess($id, (int)$user['id']);

        $existing = $this->db->selectOne(
            'SELECT * FROM beneficiary_members WHERE id = :mid AND beneficiary_id = :bid',
            ['mid' => $memberId, 'bid' => $id]
        );

        if (!$existing) {
            Response::error('Member profile not found.', null, 404);
        }

        $data = $this->request->all();
        $validator = Validator::make($data, [
            'name'     => 'nullable|string|max:150|no_html',
            'relation' => 'nullable|string|max:60',
            'gender'   => 'nullable|in:Male,Female,Other',
            'dob'      => 'nullable|date',
            'age'      => 'nullable|integer|between:0,120',
        ]);

        if ($validator->fails()) {
            Response::error('Validation failed.', $validator->errors(), 422);
        }

        $update = [];
        if (isset($data['name'])) {
            $update['name'] = mb_substr(trim((string)$data['name']), 0, 150);
        }
        if (array_key_exists('relation', $data)) {
            $update['relation'] = $data['relation'] ? mb_substr(trim((string)$data['relation']), 0, 60) : null;
        }
        if (array_key_exists('gender', $data)) {
            $update['gender'] = in_array($data['gender'], ['Male', 'Female', 'Other'], true) ? $data['gender'] : null;
        }

        $dob = array_key_exists('dob', $data) ? (!empty($data['dob']) ? date('Y-m-d', strtotime((string)$data['dob'])) : null) : $existing['dob'];
        $explicitAge = array_key_exists('age', $data) ? $data['age'] : $existing['age'];
        $age = $this->resolveAge($dob, $explicitAge);

        $update['dob'] = $dob;
        $update['age'] = $age;

        if (array_key_exists('education_level', $data)) {
            $update['education_level'] = $data['education_level'] ?: null;
        }
        if (array_key_exists('occupation', $data)) {
            $update['occupation'] = $data['occupation'] ?: null;
        }
        if (array_key_exists('is_disabled', $data)) {
            $update['is_disabled'] = !empty($data['is_disabled']) ? 1 : 0;
        }
        if (array_key_exists('is_student', $data)) {
            $update['is_student'] = !empty($data['is_student']) ? 1 : 0;
        }
        if (array_key_exists('remarks', $data)) {
            $update['remarks'] = $data['remarks'] ?: null;
        }

        if ($update !== []) {
            $this->db->update('beneficiary_members', $update, ['id' => $memberId]);
        }

        // Re-run matching immediately
        $engine = new EligibilityEngine($this->db);
        $engine->matchAndStore($id, true);

        Response::success([
            'id'             => $memberId,
            'beneficiary_id' => $id,
            'updated'        => true,
        ], 'Member profile updated successfully.');
    }

    /**
     * DELETE /api/mobile/user/beneficiaries/{id}/members/{memberId}
     */
    public function destroy(int $id, int $memberId): void
    {
        $user = AuthMiddleware::user();
        if (!$user) {
            Response::error('Unauthorised.', null, 401);
        }

        $this->assertBeneficiaryAccess($id, (int)$user['id']);

        $existing = $this->db->selectOne(
            'SELECT id FROM beneficiary_members WHERE id = :mid AND beneficiary_id = :bid',
            ['mid' => $memberId, 'bid' => $id]
        );

        if (!$existing) {
            Response::error('Member profile not found.', null, 404);
        }

        $this->db->execute(
            'DELETE FROM beneficiary_members WHERE id = :mid AND beneficiary_id = :bid',
            ['mid' => $memberId, 'bid' => $id]
        );

        // Re-run matching
        $engine = new EligibilityEngine($this->db);
        $engine->matchAndStore($id, true);

        Response::success(['id' => $memberId], 'Member profile removed successfully.');
    }
}
