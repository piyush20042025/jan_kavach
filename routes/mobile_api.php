<?php

/**
 * JAN KAVACH - Mobile User API Routes
 *
 * Base:
 * /api/mobile/user
 */

use JanKavach\Controllers\mobile_api\AuthController;
use JanKavach\Controllers\mobile_api\DashboardController;
use JanKavach\Controllers\mobile_api\BeneficiaryController;
use JanKavach\Controllers\mobile_api\BeneficiaryDetailController;
use JanKavach\Controllers\mobile_api\BeneficiaryRegistrationController;
use JanKavach\Controllers\mobile_api\EligibleSchemesController;
use JanKavach\Controllers\mobile_api\MobileSchemeController;
use JanKavach\Controllers\mobile_api\GeographyController;
use JanKavach\Controllers\mobile_api\MobileFollowupController;
use JanKavach\Controllers\mobile_api\BeneficiaryDocumentController;
use JanKavach\Controllers\mobile_api\BeneficiaryMemberController;
use JanKavach\Controllers\mobile_api\SupportCenterController;


/** @var JanKavach\Core\Router $router */

/*
|--------------------------------------------------------------------------
| Mobile Support Center & Root Aliases
|--------------------------------------------------------------------------
*/
$router->get(
    '/api/mobile/support-center',
    [SupportCenterController::class, 'index']
)->middleware('mobile_auth');

$router->get(
    '/api/mobile/geography/master-data',
    [GeographyController::class, 'masterData']
)->middleware('mobile_auth');

$router->get(
    '/api/mobile/geography/master-data/summary',
    [GeographyController::class, 'masterDataSummary']
)->middleware('mobile_auth');

/*
|--------------------------------------------------------------------------
| Mobile User API
|--------------------------------------------------------------------------
*/

$router->group(
    [
        'prefix' => 'api/mobile/user'
    ],
    function ($router) {

        /*
        |--------------------------------------------------------------------------
        | Authentication
        |--------------------------------------------------------------------------
        */

        $router->post(
            '/auth/login',
            [AuthController::class, 'login']
        );

        $router->post(
            '/auth/refresh',
            [AuthController::class, 'refresh']
        );

        /*
        |--------------------------------------------------------------------------
        | Protected APIs
        |--------------------------------------------------------------------------
        */
        $router->group(
            [
                'middleware' => ['mobile_auth']
            ],
            function ($router) {

                $router->get(
                    '/dashboard',
                    [DashboardController::class, 'index']
                );

                $router->get(
                    '/beneficiaries',
                    [BeneficiaryController::class, 'index']
                );
                $router->get(
                    '/beneficiaries/{id}',
                    [BeneficiaryDetailController::class, 'show']
                );
                $router->get(
                    '/beneficiaries/{beneficiary_id}/documents',
                    [BeneficiaryDocumentController::class, 'index']
                );
                $router->get(
                    '/beneficiaries/{beneficiary_id}/documents/{document_id}/file',
                    [BeneficiaryDocumentController::class, 'file']
                );
                $router->get(
                    '/documents/{document_id}/file',
                    [BeneficiaryDocumentController::class, 'file']
                );
                $router->post(
                    '/beneficiaries',
                    [BeneficiaryRegistrationController::class, 'store']
                );
                $router->put(
                    '/beneficiaries/{id}',
                    [BeneficiaryRegistrationController::class, 'update']
                );
                $router->post(
                    '/beneficiaries/{id}',
                    [BeneficiaryRegistrationController::class, 'update']
                );
                $router->get(
                    '/beneficiaries/{id}/eligible-schemes',
                    [EligibleSchemesController::class, 'show']
                );
                $router->get(
                    '/beneficiaries/{id}/eligible-schemes/next',
                    [EligibleSchemesController::class, 'show']
                );
                $router->post(
                    '/beneficiaries/{id}/eligible-schemes',
                    [EligibleSchemesController::class, 'match']
                );
                $router->post(
                    '/beneficiaries/{id}/eligible-schemes/next',
                    [EligibleSchemesController::class, 'match']
                );
                $router->get(
                    '/schemes',
                    [MobileSchemeController::class, 'index']
                );
                $router->get('/schemes/sync', [MobileSchemeController::class, 'catalogSync']);
                $router->get('/schemes/catalog-sync', [MobileSchemeController::class, 'catalogSync']);

                $router->get(
                    '/schemes/{id}',
                    [MobileSchemeController::class, 'show']
                );

                $router->get('/beneficiaries/{id}/members', [BeneficiaryMemberController::class, 'index']);
                $router->post('/beneficiaries/{id}/members', [BeneficiaryMemberController::class, 'store']);
                $router->put('/beneficiaries/{id}/members/{memberId}', [BeneficiaryMemberController::class, 'update']);
                $router->post('/beneficiaries/{id}/members/{memberId}', [BeneficiaryMemberController::class, 'update']);
                $router->delete('/beneficiaries/{id}/members/{memberId}', [BeneficiaryMemberController::class, 'destroy']);
                $router->post('/beneficiaries/{id}/members/{memberId}/delete', [BeneficiaryMemberController::class, 'destroy']);

                $router->get('/beneficiaries/{id}/children', [BeneficiaryMemberController::class, 'index']);
                $router->post('/beneficiaries/{id}/children', [BeneficiaryMemberController::class, 'store']);
                $router->put('/beneficiaries/{id}/children/{memberId}', [BeneficiaryMemberController::class, 'update']);
                $router->post('/beneficiaries/{id}/children/{memberId}', [BeneficiaryMemberController::class, 'update']);
                $router->delete('/beneficiaries/{id}/children/{memberId}', [BeneficiaryMemberController::class, 'destroy']);
                $router->post('/beneficiaries/{id}/children/{memberId}/delete', [BeneficiaryMemberController::class, 'destroy']);



                $router->get('/geography/states', [GeographyController::class, 'states']);
                $router->get('/geography/districts/{stateId}', [GeographyController::class, 'districts']);
                $router->get('/geography/blocks/{districtId}', [GeographyController::class, 'blocks']);
                $router->get('/geography/gram-panchayats/{blockId}', [GeographyController::class, 'gramPanchayats']);
                $router->get('/geography/villages/{gpId}', [GeographyController::class, 'villages']);
                $router->get('/geography/master-data', [GeographyController::class, 'masterData']);
                $router->get('/geography/master-data/summary', [GeographyController::class, 'masterDataSummary']);
                $router->get('/geography/villages-by-block/{blockId}', [GeographyController::class, 'villagesByBlock']);

                /*
                |--------------------------------------------------------------------------
                | Mobile Scheme Follow-up Module
                |--------------------------------------------------------------------------
                */
                $router->get('/followup/dashboard', [MobileFollowupController::class, 'dashboard']);
                $router->get('/followups/dashboard', [MobileFollowupController::class, 'dashboard']);

                $router->get('/followup/register', [MobileFollowupController::class, 'register']);
                $router->get('/followups/register', [MobileFollowupController::class, 'register']);
                $router->get('/followup', [MobileFollowupController::class, 'register']);
                $router->get('/followups', [MobileFollowupController::class, 'register']);

                $router->get('/followup/beneficiaries', [MobileFollowupController::class, 'register']);
                $router->get('/followups/beneficiaries', [MobileFollowupController::class, 'register']);
                $router->get('/followup/beneficiaries/{id}', [MobileFollowupController::class, 'beneficiary']);
                $router->get('/followups/beneficiaries/{id}', [MobileFollowupController::class, 'beneficiary']);

                $router->post('/followup/record', [MobileFollowupController::class, 'record']);
                $router->post('/followups/record', [MobileFollowupController::class, 'record']);
                $router->post('/followup', [MobileFollowupController::class, 'record']);
                $router->post('/followups', [MobileFollowupController::class, 'record']);
                $router->post('/followup/save', [MobileFollowupController::class, 'record']);
                $router->post('/followups/save', [MobileFollowupController::class, 'record']);
                $router->post('/beneficiaries/{id}/followup', [MobileFollowupController::class, 'record']);
                $router->post('/beneficiaries/{id}/followups', [MobileFollowupController::class, 'record']);

                $router->get('/followup/document-types', [MobileFollowupController::class, 'documentTypes']);
                $router->get('/followups/document-types', [MobileFollowupController::class, 'documentTypes']);

                $router->get('/followup/schemes/{id}/documents', [MobileFollowupController::class, 'schemeDocuments']);
                $router->get('/followups/schemes/{id}/documents', [MobileFollowupController::class, 'schemeDocuments']);

                $router->get('/support-center', [SupportCenterController::class, 'index']);

                $router->post(
                    '/auth/logout',
                    [AuthController::class, 'logout']
                );
            }
        );
    }
);