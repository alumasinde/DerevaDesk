-- 0027_public_page_platform_switch.sql
-- Lets platform staff switch a school's public page on or off from the portal
-- (docs/16). The school's own is_published still applies: the page shows only
-- when is_published AND platform_enabled AND the school is trial or active.

ALTER TABLE school_public_pages
    ADD COLUMN platform_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER accepts_applications;
