-- PYY Meeting Management Database Schema
CREATE DATABASE IF NOT EXISTS governance_board CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE governance_board;

-- Table for meeting types
CREATE TABLE IF NOT EXISTS meeting_types (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    description TEXT,
    shortcode VARCHAR(3),
    display_order INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table for board members (no longer tied to single committee)
CREATE TABLE IF NOT EXISTS board_members (
    id INT AUTO_INCREMENT PRIMARY KEY,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NOT NULL,
    email VARCHAR(255),
    phone VARCHAR(50),
    title VARCHAR(100),
    bio TEXT,
    photo VARCHAR(255),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table for user authentication
CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(100) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    password_reset_token VARCHAR(64) NULL COMMENT 'SHA-256 of the emailed token',
    password_reset_expires TIMESTAMP NULL,
    email VARCHAR(255) NOT NULL,
    role ENUM('Admin', 'Clerk', 'Member', 'Viewer', 'Assistant') DEFAULT 'Viewer',
    board_member_id INT NULL,
    is_active BOOLEAN DEFAULT TRUE,
    session_version INT NOT NULL DEFAULT 0,
    must_change_password BOOLEAN NOT NULL DEFAULT FALSE,
    restrict_meeting_types BOOLEAN NOT NULL DEFAULT FALSE COMMENT 'Limited to the meeting types in user_meeting_types',
    two_factor_secret VARCHAR(255) NULL DEFAULT NULL,
    two_factor_enabled BOOLEAN DEFAULT FALSE,
    two_factor_backup_codes TEXT NULL DEFAULT NULL COMMENT 'JSON array of hashed backup codes',
    two_factor_verified_at TIMESTAMP NULL DEFAULT NULL,
    two_factor_last_step BIGINT NULL DEFAULT NULL,
    last_login TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (board_member_id) REFERENCES board_members(id) ON DELETE SET NULL,
    INDEX idx_username (username),
    INDEX idx_email (email),
    INDEX idx_role (role),
    INDEX idx_board_member (board_member_id),
    INDEX idx_password_reset_token (password_reset_token),
    INDEX idx_two_factor_enabled (two_factor_enabled)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Throttling log for failed logins / 2FA codes and password reset requests
CREATE TABLE IF NOT EXISTS auth_attempts (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    action VARCHAR(30) NOT NULL COMMENT 'login, 2fa, reset_request',
    identifier VARCHAR(255) NOT NULL COMMENT 'lower-cased username / email / user:<id>',
    ip_address VARCHAR(45) NOT NULL DEFAULT '',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_action_identifier (action, identifier, created_at),
    INDEX idx_action_ip (action, ip_address, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Junction table for many-to-many relationship between meeting types and members
CREATE TABLE IF NOT EXISTS meeting_type_members (
    id INT AUTO_INCREMENT PRIMARY KEY,
    meeting_type_id INT NOT NULL,
    member_id INT NOT NULL,
    role ENUM('Chair', 'Deputy Chair', 'Secretary', 'Treasurer', 'Member', 'Ex-officio') DEFAULT 'Member',
    start_date DATE,
    end_date DATE,
    status ENUM('Active', 'Inactive', 'Resigned', 'Terminated') DEFAULT 'Active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (meeting_type_id) REFERENCES meeting_types(id) ON DELETE CASCADE,
    FOREIGN KEY (member_id) REFERENCES board_members(id) ON DELETE CASCADE,
    UNIQUE KEY unique_meeting_type_member (meeting_type_id, member_id),
    INDEX idx_meeting_type (meeting_type_id),
    INDEX idx_member (member_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table for board meetings
CREATE TABLE IF NOT EXISTS meetings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    meeting_type_id INT NOT NULL,
    title VARCHAR(255) NOT NULL,
    scheduled_date DATETIME NOT NULL,
    end_time TIME NULL,
    location VARCHAR(255),
    virtual_link VARCHAR(255),
    quorum_required INT DEFAULT 0,
    quorum_met BOOLEAN DEFAULT FALSE,
    status ENUM('Scheduled', 'In Progress', 'Completed', 'Cancelled', 'Postponed') DEFAULT 'Scheduled',
    notes TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (meeting_type_id) REFERENCES meeting_types(id) ON DELETE CASCADE,
    INDEX idx_meeting_type_date (meeting_type_id, scheduled_date),
    INDEX idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table for meeting attendees
CREATE TABLE IF NOT EXISTS meeting_attendees (
    id INT AUTO_INCREMENT PRIMARY KEY,
    meeting_id INT NOT NULL,
    member_id INT NOT NULL,
    attendance_status ENUM('Present', 'Absent', 'Apology', 'Excused', 'Late') DEFAULT 'Absent',
    arrival_time DATETIME,
    notes TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (meeting_id) REFERENCES meetings(id) ON DELETE CASCADE,
    FOREIGN KEY (member_id) REFERENCES board_members(id) ON DELETE CASCADE,
    UNIQUE KEY unique_meeting_member (meeting_id, member_id),
    INDEX idx_meeting (meeting_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table for meeting agendas
CREATE TABLE IF NOT EXISTS agenda_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    meeting_id INT NOT NULL,
    title VARCHAR(255) NOT NULL,
    description TEXT,
    item_type ENUM('Discussion', 'Action Item', 'Vote', 'Information', 'Presentation') DEFAULT 'Discussion',
    session_type ENUM('Worship', 'General', 'Information', 'Deliberative', 'Decision') DEFAULT NULL,
    decision_method ENUM('Consensus', 'Formal Majority', 'Referral', 'None') DEFAULT 'None',
    speech_limit_minutes INT DEFAULT NULL,
    report_type ENUM('Written', 'Verbal') DEFAULT NULL,
    duration_minutes INT,
    position INT NOT NULL DEFAULT 0,
    sub_position INT NOT NULL DEFAULT 0,
    item_number VARCHAR(20),
    is_starred BOOLEAN DEFAULT FALSE,
    parent_id INT NULL,
    outcome TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (meeting_id) REFERENCES meetings(id) ON DELETE CASCADE,
    FOREIGN KEY (parent_id) REFERENCES agenda_items(id) ON DELETE CASCADE,
    INDEX idx_meeting_position (meeting_id, position),
    INDEX idx_item_number (item_number),
    INDEX idx_parent (parent_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table linking agenda items to one or more presenters (a joint
-- presentation shares one report_type on the agenda_items row above).
CREATE TABLE IF NOT EXISTS agenda_item_presenters (
    id INT AUTO_INCREMENT PRIMARY KEY,
    agenda_item_id INT NOT NULL,
    member_id INT NOT NULL,
    position INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (agenda_item_id) REFERENCES agenda_items(id) ON DELETE CASCADE,
    FOREIGN KEY (member_id) REFERENCES board_members(id) ON DELETE CASCADE,
    UNIQUE KEY unique_item_member (agenda_item_id, member_id),
    INDEX idx_agenda_item_position (agenda_item_id, position)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table recording members who left the room during an agenda item (e.g. a
-- declared conflict of interest), entered while taking minutes.
CREATE TABLE IF NOT EXISTS agenda_item_departures (
    id INT AUTO_INCREMENT PRIMARY KEY,
    agenda_item_id INT NOT NULL,
    member_id INT NOT NULL,
    reason VARCHAR(255) DEFAULT NULL,
    returned BOOLEAN DEFAULT FALSE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (agenda_item_id) REFERENCES agenda_items(id) ON DELETE CASCADE,
    FOREIGN KEY (member_id) REFERENCES board_members(id) ON DELETE CASCADE,
    INDEX idx_agenda_item (agenda_item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table for agenda templates (default items for meeting types)
CREATE TABLE IF NOT EXISTS agenda_templates (
    id INT AUTO_INCREMENT PRIMARY KEY,
    meeting_type_id INT NOT NULL,
    title VARCHAR(255) NOT NULL,
    description TEXT,
    item_type ENUM('Discussion', 'Action Item', 'Vote', 'Information', 'Presentation') DEFAULT 'Discussion',
    session_type ENUM('Worship', 'General', 'Information', 'Deliberative', 'Decision') DEFAULT NULL,
    decision_method ENUM('Consensus', 'Formal Majority', 'Referral', 'None') DEFAULT 'None',
    speech_limit_minutes INT DEFAULT NULL,
    duration_minutes INT,
    position INT NOT NULL DEFAULT 0,
    sub_position INT NOT NULL DEFAULT 0,
    parent_id INT NULL,
    is_starred BOOLEAN DEFAULT FALSE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (meeting_type_id) REFERENCES meeting_types(id) ON DELETE CASCADE,
    FOREIGN KEY (parent_id) REFERENCES agenda_templates(id) ON DELETE CASCADE,
    INDEX idx_meeting_type_position (meeting_type_id, position),
    INDEX idx_parent (parent_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table for meeting minutes
CREATE TABLE IF NOT EXISTS minutes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    meeting_id INT NOT NULL,
    prepared_by INT,
    approved_by INT,
    content TEXT NOT NULL,
    action_items TEXT,
    next_meeting_date DATETIME,
    status ENUM('Draft', 'Review', 'Approved', 'Published') DEFAULT 'Draft',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    approved_at TIMESTAMP NULL,
    FOREIGN KEY (meeting_id) REFERENCES meetings(id) ON DELETE CASCADE,
    FOREIGN KEY (prepared_by) REFERENCES board_members(id) ON DELETE SET NULL,
    FOREIGN KEY (approved_by) REFERENCES board_members(id) ON DELETE SET NULL,
    UNIQUE KEY unique_meeting_minutes (meeting_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table for agenda item comments in minutes
CREATE TABLE IF NOT EXISTS minutes_agenda_comments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    minutes_id INT NOT NULL,
    agenda_item_id INT NOT NULL,
    comment TEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (minutes_id) REFERENCES minutes(id) ON DELETE CASCADE,
    FOREIGN KEY (agenda_item_id) REFERENCES agenda_items(id) ON DELETE CASCADE,
    UNIQUE KEY unique_minutes_agenda_item (minutes_id, agenda_item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table for resolutions
CREATE TABLE IF NOT EXISTS resolutions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    meeting_id INT NOT NULL,
    agenda_item_id INT,
    resolution_number VARCHAR(50),
    title VARCHAR(255) NULL,
    category VARCHAR(100) NULL,
    description TEXT NOT NULL,
    decision_method ENUM('Consensus', 'Formal Majority', 'Referral') DEFAULT 'Consensus',
    motion_moved_by INT NULL,
    motion_seconded_by INT NULL,
    votes_for INT DEFAULT NULL,
    votes_against INT DEFAULT NULL,
    votes_abstain INT DEFAULT NULL,
    casting_vote_used BOOLEAN DEFAULT FALSE,
    referral_body VARCHAR(255) DEFAULT NULL,
    referral_scope TEXT DEFAULT NULL,
    clerk_notes TEXT DEFAULT NULL,
    vote_type ENUM('Voices', 'Show of Hands', 'Cards', 'Written Ballot', 'Formal Procedures') DEFAULT NULL,
    status ENUM('Proposed', 'Consensus', 'Agreement', 'Failed', 'Withdrawn', 'Lapsed') DEFAULT 'Proposed',
    effective_date DATE,
    position INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (meeting_id) REFERENCES meetings(id) ON DELETE CASCADE,
    FOREIGN KEY (agenda_item_id) REFERENCES agenda_items(id) ON DELETE SET NULL,
    FOREIGN KEY (motion_moved_by) REFERENCES board_members(id) ON DELETE SET NULL,
    FOREIGN KEY (motion_seconded_by) REFERENCES board_members(id) ON DELETE SET NULL,
    INDEX idx_meeting (meeting_id),
    INDEX idx_status (status),
    INDEX idx_category (category),
    INDEX idx_agenda_item_position (agenda_item_id, position)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table for API keys (non-browser clients, e.g. the Word minutes macros).
-- A key authenticates as the user_id it belongs to - no separate permission
-- model, normal role/permission checks in config/auth.php apply.
CREATE TABLE IF NOT EXISTS api_keys (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    label VARCHAR(100) NOT NULL,
    key_hash CHAR(64) NOT NULL,
    last_used_at TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    revoked_at TIMESTAMP NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    UNIQUE KEY unique_key_hash (key_hash),
    INDEX idx_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Meeting types a user is limited to, when users.restrict_meeting_types is
-- set (see allowedMeetingTypeIds() in config/auth.php). Admins are never
-- limited.
CREATE TABLE IF NOT EXISTS user_meeting_types (
    user_id INT NOT NULL,
    meeting_type_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, meeting_type_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (meeting_type_id) REFERENCES meeting_types(id) ON DELETE CASCADE,
    INDEX idx_meeting_type (meeting_type_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table for action items arising from a meeting (tracked after the meeting:
-- who, by when, done or not). Replaces the free-text minutes.action_items
-- for new meetings; that column is kept for older minutes.
CREATE TABLE IF NOT EXISTS action_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    meeting_id INT NOT NULL,
    agenda_item_id INT NULL,
    resolution_id INT NULL,
    description TEXT NOT NULL,
    assigned_member_id INT NULL,
    assigned_to_name VARCHAR(150) NULL,
    due_date DATE NULL,
    status ENUM('Open', 'In Progress', 'Done', 'Cancelled') NOT NULL DEFAULT 'Open',
    notes TEXT NULL,
    completed_at TIMESTAMP NULL,
    created_by_user_id INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (meeting_id) REFERENCES meetings(id) ON DELETE CASCADE,
    FOREIGN KEY (agenda_item_id) REFERENCES agenda_items(id) ON DELETE SET NULL,
    FOREIGN KEY (resolution_id) REFERENCES resolutions(id) ON DELETE SET NULL,
    FOREIGN KEY (assigned_member_id) REFERENCES board_members(id) ON DELETE SET NULL,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_meeting (meeting_id),
    INDEX idx_status_due (status, due_date),
    INDEX idx_assigned_member (assigned_member_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table for resolution amendments (formal majority)
CREATE TABLE IF NOT EXISTS resolution_amendments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    resolution_id INT NOT NULL,
    amendment_text TEXT NOT NULL,
    moved_by INT NULL,
    seconded_by INT NULL,
    status ENUM('Proposed', 'Carried', 'Lost', 'Lapsed', 'Withdrawn') DEFAULT 'Proposed',
    votes_for INT DEFAULT NULL,
    votes_against INT DEFAULT NULL,
    position INT NOT NULL DEFAULT 0,
    parent_amendment_id INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (resolution_id) REFERENCES resolutions(id) ON DELETE CASCADE,
    FOREIGN KEY (moved_by) REFERENCES board_members(id) ON DELETE SET NULL,
    FOREIGN KEY (seconded_by) REFERENCES board_members(id) ON DELETE SET NULL,
    FOREIGN KEY (parent_amendment_id) REFERENCES resolution_amendments(id) ON DELETE SET NULL,
    INDEX idx_resolution (resolution_id),
    INDEX idx_position (resolution_id, position)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table for procedural proposals log
CREATE TABLE IF NOT EXISTS procedural_proposals (
    id INT AUTO_INCREMENT PRIMARY KEY,
    meeting_id INT NOT NULL,
    agenda_item_id INT NULL,
    agenda_position ENUM('Before', 'During', 'After') NOT NULL DEFAULT 'During',
    resolution_id INT NULL,
    proposal_type ENUM(
        'UseOfProcedures', 'OrderOfDay', 'Adjournment', 'PrivateSitting',
        'Referral', 'DecisionNow', 'WithdrawMotion', 'PreviousQuestion',
        'Closure', 'Reconsideration', 'PointOfOrder'
    ) NOT NULL,
    proposed_by INT NULL,
    seconded_by INT NULL,
    outcome ENUM('Carried', 'Lost', 'Lapsed', 'RuledOn', 'Pending') DEFAULT 'Pending',
    requires_leave BOOLEAN DEFAULT FALSE,
    notes TEXT,
    recorded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (meeting_id) REFERENCES meetings(id) ON DELETE CASCADE,
    FOREIGN KEY (agenda_item_id) REFERENCES agenda_items(id) ON DELETE SET NULL,
    FOREIGN KEY (resolution_id) REFERENCES resolutions(id) ON DELETE SET NULL,
    FOREIGN KEY (proposed_by) REFERENCES board_members(id) ON DELETE SET NULL,
    FOREIGN KEY (seconded_by) REFERENCES board_members(id) ON DELETE SET NULL,
    INDEX idx_meeting (meeting_id),
    INDEX idx_agenda_item (agenda_item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table for documents
CREATE TABLE IF NOT EXISTS documents (
    id INT AUTO_INCREMENT PRIMARY KEY,
    meeting_type_id INT,
    meeting_id INT,
    agenda_item_id INT,
    document_type ENUM('Agenda', 'Minutes', 'Resolution', 'Report', 'Policy', 'Other') DEFAULT 'Other',
    title VARCHAR(255) NOT NULL,
    description TEXT,
    -- Documents live in SharePoint; this is the only place the file is referenced
    sharepoint_url VARCHAR(2048) NOT NULL,
    -- Display name derived from the SharePoint URL
    file_name VARCHAR(255),
    uploaded_by INT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (meeting_type_id) REFERENCES meeting_types(id) ON DELETE CASCADE,
    FOREIGN KEY (meeting_id) REFERENCES meetings(id) ON DELETE CASCADE,
    FOREIGN KEY (agenda_item_id) REFERENCES agenda_items(id) ON DELETE SET NULL,
    FOREIGN KEY (uploaded_by) REFERENCES board_members(id) ON DELETE SET NULL,
    INDEX idx_meeting_type (meeting_type_id),
    INDEX idx_meeting (meeting_id),
    INDEX idx_agenda_item (agenda_item_id),
    INDEX idx_type (document_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table for agenda items proposed by members for an upcoming meeting, with
-- a SharePoint link to the report; accepted ones become agenda_items rows.
CREATE TABLE IF NOT EXISTS agenda_submissions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    meeting_id INT NOT NULL,
    submitted_by INT NULL,
    submitter_member_id INT NULL,
    title VARCHAR(255) NOT NULL,
    summary TEXT,
    proposal TEXT,
    item_type ENUM('Discussion', 'Action Item', 'Vote', 'Information', 'Presentation') DEFAULT 'Discussion',
    decision_method ENUM('Consensus', 'Formal Majority', 'Referral', 'None') DEFAULT 'None',
    report_type ENUM('Written', 'Verbal') DEFAULT 'Written',
    duration_minutes INT DEFAULT NULL,
    sharepoint_url VARCHAR(2048),
    status ENUM('Pending', 'Accepted', 'Declined', 'Withdrawn') DEFAULT 'Pending',
    review_notes TEXT,
    reviewed_by INT NULL,
    reviewed_at TIMESTAMP NULL,
    agenda_item_id INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (meeting_id) REFERENCES meetings(id) ON DELETE CASCADE,
    FOREIGN KEY (submitted_by) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (submitter_member_id) REFERENCES board_members(id) ON DELETE SET NULL,
    FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (agenda_item_id) REFERENCES agenda_items(id) ON DELETE SET NULL,
    INDEX idx_meeting_status (meeting_id, status),
    INDEX idx_submitted_by (submitted_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Insert default meeting types (from original ENUM values)
INSERT INTO meeting_types (name, description) VALUES 
('Standing Committee', 'Regular standing committee meetings'),
('Presbytery in Council', 'Presbytery in Council meeting type'),
('Parstral Relations Committee', 'PRC meeting type'),
('Resourse and Property Committee', 'RPC meeting type'),
('Workshop', 'Workshop meetings');

-- Insert sample board members
INSERT INTO board_members (first_name, last_name, email, title) VALUES
('John', 'Smith', 'john.smith@example.com', 'Chief Executive Officer'),
('Jane', 'Doe', 'jane.doe@example.com', 'Chief Financial Officer'),
('Robert', 'Johnson', 'robert.johnson@example.com', 'Legal Counsel'),
('Mary', 'Williams', 'mary.williams@example.com', 'Director');

-- Insert sample meeting type memberships
INSERT INTO meeting_type_members (meeting_type_id, member_id, role, status) VALUES
(1, 1, 'Chair', 'Active'),
(1, 2, 'Treasurer', 'Active'),
(1, 3, 'Secretary', 'Active'),
(1, 4, 'Member', 'Active');

-- Insert default admin user (password: changeme123)
-- IMPORTANT: Change this password immediately after first login!
-- (must_change_password: a new password is required at first sign-in)
INSERT INTO users (username, password_hash, email, role, is_active, must_change_password) VALUES
('admin', '$2y$10$HzhW7DsplQeYwgYmKjwzd.IFBCm.lu32Qwl4/fxL6zKO9Ok0W/BEe', 'admin@example.com', 'Admin', TRUE, TRUE);
