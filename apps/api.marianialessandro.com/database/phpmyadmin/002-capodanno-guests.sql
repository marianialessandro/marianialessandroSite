CREATE TABLE capodanno_guests (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(160) NOT NULL,
    phone VARCHAR(21) NOT NULL,
    identity_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    added_by BIGINT UNSIGNED NOT NULL,
    added_at DATETIME NOT NULL,
    ticket_code CHAR(40) CHARACTER SET ascii COLLATE ascii_bin NULL,
    issued_by BIGINT UNSIGNED NULL,
    issued_at DATETIME NULL,
    checked_in_by BIGINT UNSIGNED NULL,
    checked_in_at DATETIME NULL,
    UNIQUE KEY capodanno_guests_identity_key_unique (identity_key),
    UNIQUE KEY capodanno_guests_ticket_code_unique (ticket_code),
    CONSTRAINT capodanno_guests_added_by_foreign FOREIGN KEY (added_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT capodanno_guests_issued_by_foreign FOREIGN KEY (issued_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT capodanno_guests_checked_in_by_foreign FOREIGN KEY (checked_in_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4;

ALTER TABLE users ADD COLUMN can_access_capodanno TINYINT(1) NOT NULL DEFAULT 0;

INSERT INTO migrations (migration, batch)
SELECT '2026_12_19_120000_create_capodanno_guests_table', COALESCE(MAX(batch), 0) + 1
FROM migrations;
