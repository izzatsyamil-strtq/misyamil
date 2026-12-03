<?php

declare(strict_types=1);

/**
 * MedCare CRM - API gateway route table (the single place where routes are defined).
 *
 * Loaded by public/api.php. Every route is under /api and protected by a valid JWT
 * (require_api_login() in includes/auth.php) unless it passes `auth: false`.
 * Only login and the health check are public.
 *
 * Routes map 1:1 to the entry points in docs/architecture.md:
 *   public/index.php        -> /api/auth/*
 *   public/patients.php     -> /api/patients
 *   public/appointments.php -> /api/appointments
 *   public/billing.php      -> /api/invoices
 *   public/reports.php      -> /api/reports/revenue
 *
 * Tenant scope always comes from the verified token/session (current_tenant_id()),
 * never from the URL, query string or body.
 *
 * @var ApiRouter $router  (provided by public/api.php)
 */

require_once __DIR__ . '/../controllers/AuthController.php';
require_once __DIR__ . '/../controllers/PatientController.php';
require_once __DIR__ . '/../controllers/AppointmentController.php';
require_once __DIR__ . '/../controllers/BillingController.php';
require_once __DIR__ . '/../controllers/ReportController.php';

/* ---------------------------------------------------------------- Public */

$router->get('/', static function () use ($router): never {
    api_json(['name' => APP_NAME . ' API', 'version' => 'v1', 'routes' => $router->describe()]);
}, auth: false);

$router->get('/health', static function (): never {
    // Liveness only: no DB call, so an outage cannot make this public route slow or leaky.
    api_json(['status' => 'ok']);
}, auth: false);

$router->post('/auth/login', [AuthController::class, 'login'], auth: false);

/* ------------------------------------------------- Authenticated (JWT) */

// Session / identity (public/index.php)
$router->post('/auth/logout', [AuthController::class, 'logout']);
$router->get('/auth/me', [AuthController::class, 'me']);

// Patients (public/patients.php)
$router->get('/patients', [PatientController::class, 'index']);
$router->post('/patients', [PatientController::class, 'store']);
$router->get('/patients/{id}', [PatientController::class, 'show']);

// Appointments (public/appointments.php)
$router->get('/appointments', [AppointmentController::class, 'index']);
$router->post('/appointments', [AppointmentController::class, 'store']);
$router->get('/appointments/summary', [AppointmentController::class, 'summary']);

// Billing (public/billing.php)
$router->get('/invoices', [BillingController::class, 'index']);
$router->post('/invoices/preview-total', [BillingController::class, 'previewTotal']);
$router->post('/invoices/{id}/payments', [BillingController::class, 'recordPayment']);

// Reports (public/reports.php)
$router->get('/reports/revenue', [ReportController::class, 'revenue']);
$router->get('/reports/revenue/export', [ReportController::class, 'revenueCsv']);
