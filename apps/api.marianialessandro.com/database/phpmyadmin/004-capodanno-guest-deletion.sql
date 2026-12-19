ALTER TABLE capodanno_guests
    MODIFY COLUMN identity_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ADD COLUMN deleted_at TIMESTAMP NULL,
    ADD COLUMN deleted_by BIGINT UNSIGNED NULL,
    ADD CONSTRAINT capodanno_guests_deleted_by_foreign FOREIGN KEY (deleted_by) REFERENCES users(id) ON DELETE RESTRICT;

INSERT INTO migrations (migration, batch)
SELECT '2026_12_19_140000_add_capodanno_guest_deletion', COALESCE(MAX(batch), 0) + 1
FROM migrations;
