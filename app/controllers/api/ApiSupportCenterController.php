<?php

namespace JanKavach\Controllers\Api;

use JanKavach\Core\Auth;
use JanKavach\Core\Controller;
use JanKavach\Services\SupportCenterService;

/**
 * Super Admin API for reading and updating dynamic Support Center settings.
 */
class ApiSupportCenterController extends Controller
{
    private SupportCenterService $service;

    public function __construct($request = null)
    {
        parent::__construct($request);
        $this->service = new SupportCenterService($this->db);
    }

    /**
     * GET /api/admin/settings/support-center
     */
    public function show(): void
    {
        if (!$this->authorizeSuperAdmin()) {
            return;
        }

        $this->jsonSuccess(
            $this->service->forAdmin(),
            'Support Center settings fetched successfully.'
        );
    }

    /**
     * PUT /api/admin/settings/support-center
     */
    public function update(): void
    {
        if (!$this->authorizeSuperAdmin()) {
            return;
        }

        $payload = $this->request->json();
        $isJsonBody = is_array($payload) && $payload !== [];

        if ($isJsonBody) {
            $input = [
                'mobile_number' => $payload['mobile_number'] ?? '',
                'email'         => $payload['email'] ?? '',
            ];
        } else {
            $mobile = $this->request->input('mobile_number', '');
            $email  = $this->request->input('email', '');
            if ($mobile === '' && $email === '' && $this->request->method() === 'PUT') {
                $rawBody = file_get_contents('php://input');
                if (is_string($rawBody) && $rawBody !== '') {
                    parse_str($rawBody, $parsedPut);
                    if (is_array($parsedPut)) {
                        $mobile = $parsedPut['mobile_number'] ?? $mobile;
                        $email  = $parsedPut['email'] ?? $email;
                    }
                }
            }
            $input = [
                'mobile_number' => $mobile,
                'email'         => $email,
            ];
        }

        $validation = $this->service->validateAndNormalize($input);
        if (!$validation['valid']) {
            $firstMessage = reset($validation['errors']) ?: 'Validation failed. Please check your input.';
            $this->jsonError((string)$firstMessage, $validation['errors'], 422);
            return;
        }

        $saved = $this->service->save(
            $validation['data']['mobile_number'],
            $validation['data']['email'],
            Auth::id() ?? 0
        );

        $this->jsonSuccess($saved, 'Support Center settings saved successfully.');
    }

    private function authorizeSuperAdmin(): bool
    {
        if (!Auth::check()) {
            $this->jsonError('Authentication required.', null, 401);
            return false;
        }

        if (!Auth::isSuperAdmin()) {
            $this->jsonError('Only Super Admin is authorized to access Support Center settings.', null, 403);
            return false;
        }

        return true;
    }
}
