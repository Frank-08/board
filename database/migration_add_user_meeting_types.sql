-- Migration: limit users to some meeting types.
-- A user with restrict_meeting_types set only sees (and, within their role,
-- changes) meetings of the meeting types listed for them in
-- user_meeting_types, and everything belonging to those meetings. With it
-- unset (the default) a user sees every meeting type, as before. Admins are
-- never limited. Enforced in config/auth.php (allowedMeetingTypeIds()).

USE governance_board;

SELECT COUNT(*)
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'users'
    AND COLUMN_NAME = 'restrict_meeting_types' INTO @column_exists;

SET @sql = IF(@column_exists = 0,
    'ALTER TABLE users ADD COLUMN restrict_meeting_types BOOLEAN NOT NULL DEFAULT FALSE AFTER must_change_password;',
    'SELECT ''Column restrict_meeting_types already exists in users table.'';');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS user_meeting_types (
    user_id INT NOT NULL,
    meeting_type_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, meeting_type_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (meeting_type_id) REFERENCES meeting_types(id) ON DELETE CASCADE,
    INDEX idx_meeting_type (meeting_type_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
