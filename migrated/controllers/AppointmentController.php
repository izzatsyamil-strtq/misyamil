<?php

declare(strict_types=1);

/**
 * /api/appointments - wraps classes/AppointmentManager.php (same rules as public/appointments.php).
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/api.php';
require_once __DIR__ . '/../classes/AppointmentManager.php';

final class AppointmentController
{
    /**
     * GET /api/appointments?status=&visit_type=
     *
     * Doctors get only their own appointments. meta.summary is the scheduled-appointment
     * summary bar from the page (independent of the filters).
     */
    public static function index(array $params): never
    {
        $status    = request_string($_GET, 'status');
        $visitType = request_string($_GET, 'visit_type');

        $errors = [];
        if ($status !== '' && !in_array($status, AppointmentManager::STATUSES, true)) {
            $errors[] = 'status must be one of: ' . implode(', ', AppointmentManager::STATUSES) . '.';
        }
        if ($visitType !== '' && !in_array($visitType, AppointmentManager::VISIT_TYPES, true)) {
            $errors[] = 'visit_type must be one of: ' . implode(', ', AppointmentManager::VISIT_TYPES) . '.';
        }
        if ($errors !== []) {
            throw ApiException::validation($errors);
        }

        $manager      = self::manager();
        $appointments = $manager->listAppointments($status, $visitType);

        api_json($appointments, 200, [
            'count'   => count($appointments),
            'summary' => $manager->summary(),
            'scope'   => current_user_role() === 'doctor' ? 'doctor' : 'clinic',
        ]);
    }

    /**
     * GET /api/appointments/summary
     */
    public static function summary(array $params): never
    {
        api_json(self::manager()->summary());
    }

    /**
     * POST /api/appointments
     * {"patient_id", "doctor_id", "appointment_date", "visit_type", "chief_complaint", "consultation_fee"}
     *
     * 201 {"data": {"id": 123}}
     */
    public static function store(array $params): never
    {
        $body  = api_json_body();
        $input = [];
        foreach (['patient_id', 'doctor_id', 'appointment_date', 'visit_type', 'chief_complaint', 'consultation_fee'] as $field) {
            $input[$field] = api_body_string($body, $field);
        }
        unset($body);

        $result = self::manager()->schedule($input);

        if (isset($result['errors'])) {
            throw ApiException::validation($result['errors']);
        }
        if (isset($result['error'])) {
            throw ApiException::validation([$result['error']]);
        }

        api_json(['id' => $result['id']], 201);
    }

    private static function manager(): AppointmentManager
    {
        return new AppointmentManager(current_tenant_id(), current_user_id(), current_user_role());
    }
}
