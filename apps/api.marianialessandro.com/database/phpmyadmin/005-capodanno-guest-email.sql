ALTER TABLE capodanno_guests
    ADD COLUMN email VARCHAR(254) NULL,
    MODIFY COLUMN phone VARCHAR(21) NULL;

INSERT INTO migrations (migration, batch)
SELECT '2026_12_22_120000_add_capodanno_guest_email', COALESCE(MAX(batch), 0) + 1
FROM migrations;
