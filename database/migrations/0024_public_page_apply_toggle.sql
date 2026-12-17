-- 0024_public_page_apply_toggle.sql
-- Lets a school switch online applications off from page settings even when
-- the plan allows them (has_apply_pay still caps the feature; docs/16).

ALTER TABLE school_public_pages
    ADD COLUMN accepts_applications TINYINT(1) NOT NULL DEFAULT 1 AFTER template;
