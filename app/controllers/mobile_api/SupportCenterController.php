<?php

namespace JanKavach\Controllers\mobile_api;

use JanKavach\Core\Controller;
use JanKavach\Core\Response;
use JanKavach\Middleware\mobile_api\AuthMiddleware;
use JanKavach\Services\SupportCenterService;

/**
 * Mobile API endpoint for Support Center contact details.
 */
class SupportCenterController extends Controller
{
    private SupportCenterService $service;

    public function __construct($request = null)
    {
        parent::__construct($request);
        $this->service = new SupportCenterService($this->db);
    }

    /**
     * GET /api/mobile/support-center
     *
     * Authenticated via `mobile_auth` middleware; returns the active
     * Support Center contact record.
     */
    public function index(): void
    {
        if (!AuthMiddleware::user()) {
            Response::error('Unauthorized.', null, 401);
            return;
        }

        $data = $this->service->forMobileApi();

        Response::success(
            $data,
            'Support center details fetched successfully.'
        );
    }
}
