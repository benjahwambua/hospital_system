-- Explicit prescriber-entered dose schedule for the Nursing due-dose queue.
-- Apply after the base prescriptions and nursing MAR migrations.
-- The schedule is deliberately stored as individual timestamps: no dose times are
-- inferred from free-text prescriptions.frequency.
CREATE TABLE IF NOT EXISTS prescription_dose_schedules (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  prescription_id INT(11) NOT NULL,
  patient_id INT(11) NOT NULL,
  scheduled_at DATETIME NOT NULL,
  status ENUM('Scheduled','Cancelled') NOT NULL DEFAULT 'Scheduled',
  created_by INT(11) DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_prescription_dose_time (prescription_id, scheduled_at),
  KEY idx_dose_schedule_patient_time (patient_id, scheduled_at, status),
  KEY idx_dose_schedule_prescription (prescription_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SELECT 'Explicit prescription dose schedule table is available.' AS result;
