-- Nursing operational in-app notifications.
-- Apply after database/inpatient_nursing_expansion_migration.sql and
-- database/nursing_shift_handover_migration.sql.
-- Notifications are private to a recipient and intentionally omit patient identifiers/details.

CREATE TABLE IF NOT EXISTS nursing_notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    recipient_user_id INT NOT NULL,
    event_key VARCHAR(190) NOT NULL,
    event_type ENUM('TaskAssigned','TaskOverdue','HandoverAcknowledged') NOT NULL,
    title VARCHAR(160) NOT NULL,
    message VARCHAR(500) NOT NULL,
    admission_id INT NULL,
    related_record_id BIGINT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    read_at DATETIME NULL,
    UNIQUE KEY uq_nursing_notification_recipient_event (recipient_user_id, event_key),
    KEY idx_nursing_notifications_inbox (recipient_user_id, read_at, created_at),
    KEY idx_nursing_notifications_admission (admission_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SELECT 'Nursing operational notification table created or already present.' AS result;
