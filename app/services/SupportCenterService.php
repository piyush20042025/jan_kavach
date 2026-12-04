<?php

namespace JanKavach\Services;

use JanKavach\Core\Audit;
use JanKavach\Core\Config;
use JanKavach\Core\Database;

/**
 * Centrally managed Support Center contact configuration backed by the
 * existing `system_settings` table (`support_phone` and `support_email`).
 *
 * Keeps Web Admin `Config::setting()` and Flutter mobile APIs unified on a
 * single source of truth without creating duplicate tables.
 */
class SupportCenterService
{
    public const KEY_PHONE = 'support_phone';
    public const KEY_EMAIL = 'support_email';

    public const DEFAULT_MOBILE = '1800-000-0000';
    public const DEFAULT_EMAIL  = 'support@jankavach.local';

    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    /**
     * Fetch the active Support Center values for Web Admin display.
     */
    public function forAdmin(): array
    {
        return $this->fetchState();
    }

    /**
     * Fetch the payload exposed to authenticated Flutter mobile clients.
     */
    public function forMobileApi(): array
    {
        $state = $this->fetchState();

        return [
            'mobile_number' => $state['mobile_number'],
            'email'         => $state['email'],
            'updated_at'    => $state['updated_at'],
        ];
    }

    /**
     * Validate and normalize Support Center fields before persistence.
     *
     * @return array{valid: bool, errors: array<string, string>, data: array{mobile_number: string, email: string}}
     */
    public function validateAndNormalize(array $input): array
    {
        $errors = [];

        $rawMobile = $input['mobile_number'] ?? '';
        $mobile = is_string($rawMobile) || is_numeric($rawMobile)
            ? (string)preg_replace('/\s+/', ' ', trim((string)$rawMobile))
            : '';

        if ($mobile === '') {
            $errors['mobile_number'] = 'Support mobile number is required.';
        } elseif (mb_strlen($mobile) > 20) {
            $errors['mobile_number'] = 'Support mobile number cannot exceed 20 characters.';
        } elseif (!preg_match('/^\+?[0-9][0-9\s\-]*[0-9]$/', $mobile)) {
            $errors['mobile_number'] = 'Support mobile number may contain only digits, spaces, hyphens, and an optional leading +.';
        } else {
            $digits = preg_replace('/\D+/', '', $mobile);
            $digitCount = strlen((string)$digits);
            if ($digitCount < 10 || $digitCount > 15) {
                $errors['mobile_number'] = 'Support mobile number must contain between 10 and 15 digits.';
            }
        }

        $rawEmail = $input['email'] ?? '';
        $email = is_string($rawEmail)
            ? strtolower(trim($rawEmail))
            : '';

        if ($email === '') {
            $errors['email'] = 'Support email ID is required.';
        } elseif (mb_strlen($email) > 190) {
            $errors['email'] = 'Support email ID cannot exceed 190 characters.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $email)) {
            $errors['email'] = 'Please enter a valid support email address.';
        }

        return [
            'valid'  => $errors === [],
            'errors' => $errors,
            'data'   => [
                'mobile_number' => $mobile,
                'email'         => $email,
            ],
        ];
    }

    /**
     * Persist both `support_phone` and `support_email` in `system_settings`
     * within a single transaction and flush the cached settings registry.
     */
    public function save(string $mobileNumber, string $email, int $actorUserId): array
    {
        $oldValues = [];

        $this->db->transaction(function () use ($mobileNumber, $email, $actorUserId, &$oldValues): void {
            $existingRows = $this->db->select(
                'SELECT id, setting_key, setting_value
                   FROM system_settings
                  WHERE setting_key IN (:k_phone, :k_email)
                  FOR UPDATE',
                [
                    'k_phone' => self::KEY_PHONE,
                    'k_email' => self::KEY_EMAIL,
                ]
            );

            $byKey = [];
            foreach ($existingRows as $row) {
                $byKey[$row['setting_key']] = $row;
            }

            $oldValues = [
                self::KEY_PHONE => $byKey[self::KEY_PHONE]['setting_value'] ?? null,
                self::KEY_EMAIL => $byKey[self::KEY_EMAIL]['setting_value'] ?? null,
            ];

            $updatedBy = $actorUserId > 0 ? $actorUserId : null;

            $targets = [
                self::KEY_PHONE => [
                    'value'       => $mobileNumber,
                    'label'       => 'Support Helpline',
                    'description' => 'Displayed to users and coordinators needing support',
                    'sort_order'  => 5,
                ],
                self::KEY_EMAIL => [
                    'value'       => $email,
                    'label'       => 'Support Email',
                    'description' => 'Displayed to users and coordinators needing support',
                    'sort_order'  => 4,
                ],
            ];

            foreach ($targets as $settingKey => $meta) {
                if (isset($byKey[$settingKey])) {
                    $this->db->run(
                        'UPDATE system_settings
                            SET setting_value = :value,
                                updated_by = :updated_by,
                                updated_at = CURRENT_TIMESTAMP
                          WHERE setting_key = :setting_key',
                        [
                            'value'       => $meta['value'],
                            'updated_by'  => $updatedBy,
                            'setting_key' => $settingKey,
                        ]
                    );
                } else {
                    $this->db->run(
                        'INSERT INTO system_settings (
                            setting_group, setting_key, setting_value, value_type,
                            label, description, is_editable, sort_order, updated_by
                         ) VALUES (
                            :setting_group, :setting_key, :value, :value_type,
                            :label, :description, 1, :sort_order, :updated_by
                         )',
                        [
                            'setting_group' => 'general',
                            'setting_key'   => $settingKey,
                            'value'         => $meta['value'],
                            'value_type'    => 'string',
                            'label'         => $meta['label'],
                            'description'   => $meta['description'],
                            'sort_order'    => $meta['sort_order'],
                            'updated_by'    => $updatedBy,
                        ]
                    );
                }
            }
        });

        Config::flushSettings();

        try {
            Audit::log('Settings', 'Modified', [
                'entity_type'  => 'SystemSettings',
                'entity_label' => 'Support Center Configuration',
                'description'  => 'Support Center contact settings updated in system_settings.',
                'old_values'   => $oldValues,
                'new_values'   => [
                    self::KEY_PHONE => $mobileNumber,
                    self::KEY_EMAIL => $email,
                ],
            ]);
        } catch (\Throwable $e) {
            // Audit log failures should not roll back saved settings.
        }

        return $this->forAdmin();
    }

    private function fetchState(): array
    {
        $rows = [];
        try {
            $rows = $this->db->select(
                'SELECT s.id, s.setting_key, s.setting_value, s.updated_by, s.updated_at,
                        u.full_name AS updated_by_name
                   FROM system_settings s
                   LEFT JOIN users u ON u.id = s.updated_by
                  WHERE s.setting_key IN (:k_phone, :k_email)',
                [
                    'k_phone' => self::KEY_PHONE,
                    'k_email' => self::KEY_EMAIL,
                ]
            );
        } catch (\Throwable $e) {
            $rows = [];
        }

        $byKey = [];
        foreach ($rows as $row) {
            $byKey[$row['setting_key']] = $row;
        }

        $phoneRow = $byKey[self::KEY_PHONE] ?? null;
        $emailRow = $byKey[self::KEY_EMAIL] ?? null;

        $latestRow = null;
        foreach ([$phoneRow, $emailRow] as $candidate) {
            if (!$candidate || empty($candidate['updated_at'])) {
                continue;
            }
            if ($latestRow === null || strcmp((string)$candidate['updated_at'], (string)$latestRow['updated_at']) >= 0) {
                $latestRow = $candidate;
            }
        }
        if ($latestRow === null) {
            $latestRow = $phoneRow ?? $emailRow;
        }

        return [
            'id'              => $phoneRow !== null ? (int)$phoneRow['id'] : null,
            'mobile_number'   => ($phoneRow !== null && $phoneRow['setting_value'] !== null && trim((string)$phoneRow['setting_value']) !== '')
                ? (string)$phoneRow['setting_value']
                : self::DEFAULT_MOBILE,
            'email'           => ($emailRow !== null && $emailRow['setting_value'] !== null && trim((string)$emailRow['setting_value']) !== '')
                ? (string)$emailRow['setting_value']
                : self::DEFAULT_EMAIL,
            'updated_by'      => ($latestRow && $latestRow['updated_by'] !== null) ? (int)$latestRow['updated_by'] : null,
            'updated_by_name' => $latestRow['updated_by_name'] ?? null,
            'updated_at'      => $latestRow['updated_at'] ?? null,
        ];
    }
}
