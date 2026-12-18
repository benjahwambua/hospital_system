<?php
/**
 * Minimal, recipient-scoped in-app notifications for Nursing operations.
 * Messages must not contain patient names, numbers, diagnoses or clinical details.
 */
function hms_nursing_notify(mysqli $conn, int $recipientId, string $eventKey, string $eventType, string $title, string $message, ?int $admissionId = null, ?int $recordId = null): bool
{
    if ($recipientId <= 0 || $eventKey === '' || !in_array($eventType, ['TaskAssigned','TaskOverdue','HandoverAcknowledged'], true)) return false;
    $stmt = $conn->prepare("INSERT INTO nursing_notifications (recipient_user_id,event_key,event_type,title,message,admission_id,related_record_id) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)");
    if (!$stmt) return false;
    $stmt->bind_param('issssii', $recipientId, $eventKey, $eventType, $title, $message, $admissionId, $recordId);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

/**
 * Request-driven overdue alert generation. This runs when a user opens Nursing,
 * not as a background scheduler; unique event keys prevent duplicate alerts.
 */
function hms_nursing_generate_overdue_notifications(mysqli $conn): void
{
    $result = $conn->query("SELECT t.id,t.admission_id,COALESCE(t.assigned_to,t.created_by) AS recipient_id
                            FROM nursing_tasks t JOIN admissions a ON a.id=t.admission_id AND a.status='Admitted'
                            WHERE t.status IN ('Open','In Progress') AND t.due_at IS NOT NULL AND t.due_at < NOW()
                            AND COALESCE(assigned_to,created_by) IS NOT NULL
                            ORDER BY due_at ASC LIMIT 200");
    if (!$result) return;
    while ($task = $result->fetch_assoc()) {
        hms_nursing_notify(
            $conn,
            (int)$task['recipient_id'],
            'nursing_task_overdue:' . (int)$task['id'],
            'TaskOverdue',
            'Nursing task overdue',
            'An assigned nursing task is past its recorded due time. Open Nursing Station to review it.',
            (int)$task['admission_id'],
            (int)$task['id']
        );
    }
    $result->free();
}
