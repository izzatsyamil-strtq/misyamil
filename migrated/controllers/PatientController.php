<?php

declare(strict_types=1);

/**
 * /api/patients - wraps classes/PatientManager.php (same logic as public/patients.php).
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/api.php';
require_once __DIR__ . '/../classes/PatientManager.php';

final class PatientController
{
    /** '' and the legacy '0' mean "all statuses" (handled strictly in PatientManager). */
    private const STATUS_FILTERS = ['', '0', 'active', 'pending', 'inactive', 'archived'];

    /** Fields accepted by POST /api/patients; anything else (e.g. tenant_id) is dropped. */
    private const CREATE_FIELDS = [
        'mrn', 'first_name', 'last_name', 'dob', 'gender', 'national_id', 'phone', 'email',
        'address', 'insurance_provider', 'insurance_policy_no',
    ];

    private const REQUIRED_FIELDS = ['mrn', 'first_name', 'last_name'];

    /**
     * GET /api/patients?q=&status=
     */
    public static function index(array $params): never
    {
        $keyword = request_string($_GET, 'q');
        $status  = request_string($_GET, 'status');

        if (!in_array($status, self::STATUS_FILTERS, true)) {
            throw ApiException::validation(['status must be one of: active, pending, inactive, archived.']);
        }

        $patients = self::manager()->searchPatients($keyword, $status);

        $counts = ['active' => 0, 'pending' => 0];
        foreach ($patients as $p) {
            if (isset($counts[$p['status']])) {
                $counts[$p['status']]++;
            }
        }

        api_json($patients, 200, ['count' => count($patients), 'status_counts' => $counts]);
    }

    /**
     * GET /api/patients/{id}
     *
     * national_id is masked to its last 4 characters (data minimisation, CLAUDE.md rule 2).
     */
    public static function show(array $params): never
    {
        $patient = self::manager()->getPatientById($params['id']);

        if ($patient === null) {
            throw ApiException::notFound('Patient not found.');
        }

        $patient['national_id'] = self::mask((string) ($patient['national_id'] ?? ''));
        $patient['full_name']   = $patient['first_name'] . ' ' . $patient['last_name'];

        api_json($patient);
    }

    /**
     * POST /api/patients  {"mrn", "first_name", "last_name", "dob", "gender", ...}
     *
     * 201 {"data": {"id": 123}}
     */
    public static function store(array $params): never
    {
        $body = api_json_body();

        $data = [];
        foreach (self::CREATE_FIELDS as $field) {
            $data[$field] = api_body_string($body, $field);
        }
        unset($body);

        $missing = array_filter(self::REQUIRED_FIELDS, static fn (string $f): bool => $data[$f] === '');
        if ($missing !== []) {
            throw ApiException::validation(array_map(static fn (string $f): string => $f . ' is required.', array_values($missing)));
        }

        $result = self::manager()->createPatient($data);

        if (isset($result['error'])) {
            // 'Failed to create patient' is a DB rejection, most often a duplicate MRN in this clinic.
            if ($result['error'] === 'Failed to create patient') {
                throw new ApiException(409, 'create_failed', 'The patient could not be created. The MRN may already exist.');
            }
            throw ApiException::validation([$result['error']]);
        }

        api_json(['id' => $result['id']], 201);
    }

    private static function manager(): PatientManager
    {
        return new PatientManager(current_tenant_id());
    }

    private static function mask(string $value): string
    {
        $len = strlen($value);

        return $len <= 4 ? str_repeat('*', $len) : str_repeat('*', $len - 4) . substr($value, -4);
    }
}
