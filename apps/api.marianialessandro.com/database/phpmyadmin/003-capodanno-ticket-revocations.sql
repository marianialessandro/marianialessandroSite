ALTER TABLE capodanno_guests
    ADD COLUMN surname VARCHAR(160) NULL,
    ADD COLUMN revoked_at DATETIME NULL,
    ADD COLUMN revoked_by BIGINT UNSIGNED NULL,
    ADD CONSTRAINT capodanno_guests_revoked_by_foreign FOREIGN KEY (revoked_by) REFERENCES users(id) ON DELETE RESTRICT;

CREATE TABLE capodanno_ticket_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    guest_id BIGINT UNSIGNED NOT NULL,
    issued_at DATETIME NOT NULL,
    issued_by BIGINT UNSIGNED NOT NULL,
    revoked_at DATETIME NULL,
    revoked_by BIGINT UNSIGNED NULL,
    checked_in_at DATETIME NULL,
    checked_in_by BIGINT UNSIGNED NULL,
    deleted_at DATETIME NOT NULL,
    deleted_by BIGINT UNSIGNED NOT NULL,
    CONSTRAINT capodanno_ticket_history_guest_id_foreign FOREIGN KEY (guest_id) REFERENCES capodanno_guests(id) ON DELETE RESTRICT,
    CONSTRAINT capodanno_ticket_history_issued_by_foreign FOREIGN KEY (issued_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT capodanno_ticket_history_revoked_by_foreign FOREIGN KEY (revoked_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT capodanno_ticket_history_checked_in_by_foreign FOREIGN KEY (checked_in_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT capodanno_ticket_history_deleted_by_foreign FOREIGN KEY (deleted_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4;

INSERT INTO migrations (migration, batch)
SELECT '2026_12_19_130000_add_capodanno_ticket_revocations', COALESCE(MAX(batch), 0) + 1
FROM migrations;
