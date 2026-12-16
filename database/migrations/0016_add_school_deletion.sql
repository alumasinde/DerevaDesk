-- Phase 5 (Self-serve): platform staff delete a school from the platform portal.
-- Deleting is soft: the school, its people and its records stay, it stops working and drops out of
-- every list and job, and it can be brought back. See docs/14-self-serve-and-billing.md.
ALTER TABLE schools ADD COLUMN deleted_by_user_id INT UNSIGNED NULL AFTER deleted_at;
ALTER TABLE schools ADD COLUMN delete_reason VARCHAR(255) NULL AFTER deleted_by_user_id;
ALTER TABLE schools ADD CONSTRAINT schools_deleted_by_fk FOREIGN KEY (deleted_by_user_id) REFERENCES users (id);
