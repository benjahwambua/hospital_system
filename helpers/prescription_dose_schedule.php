<?php
/**
 * Persist explicit prescriber-entered dose times for a saved prescription.
 * Empty schedules are allowed for legacy/non-scheduled prescriptions.
 * Times are never inferred from free-text frequency instructions.
 */
function hms_save_prescription_dose_schedule($conn, int $prescriptionId, int $patientId, $submittedTimes, int $userId = 0): void
{
    if (!is_array($submittedTimes)) {
        throw new InvalidArgumentException('Invalid medication dose schedule.');
    }

    $times = [];
    foreach ($submittedTimes as $rawTime) {
        $rawTime = trim((string)$rawTime);
        if ($rawTime === '') continue;

        $date = DateTime::createFromFormat('!Y-m-d\\TH:i', $rawTime);
        $errors = DateTime::getLastErrors();
        if (!$date || ($errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $date->format('Y-m-d\\TH:i') !== $rawTime) {
            throw new InvalidArgumentException('Enter valid scheduled dose date and time values.');
        }
        $normalized = $date->format('Y-m-d H:i:s');
        if (isset($times[$normalized])) {
            throw new InvalidArgumentException('A medication dose schedule cannot contain duplicate times.');
        }
        $times[$normalized] = true;
    }

    if (!$times) return;

    $table = $conn->query("SHOW TABLES LIKE 'prescription_dose_schedules'");
    if (!$table || $table->num_rows === 0) {
        throw new RuntimeException('The dose-schedule database migration must be applied before scheduled dose times can be saved.');
    }

    $stmt = $conn->prepare("INSERT INTO prescription_dose_schedules (prescription_id, patient_id, scheduled_at, status, created_by, created_at) VALUES (?, ?, ?, 'Scheduled', ?, NOW())");
    if (!$stmt) throw new RuntimeException('Unable to prepare the medication dose schedule.');

    foreach (array_keys($times) as $scheduledAt) {
        $stmt->bind_param('iisi', $prescriptionId, $patientId, $scheduledAt, $userId);
        if (!$stmt->execute()) {
            $error = $stmt->errno === 1062
                ? 'A scheduled dose already exists for this prescription at one of the selected times.'
                : 'Unable to save the medication dose schedule.';
            $stmt->close();
            throw new RuntimeException($error);
        }
    }
    $stmt->close();
}
