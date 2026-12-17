-- 0022_public_page_sections.sql
-- Turns the single public page into a small site the school can tweak: a hero
-- tagline and about text, a choice of page templates, and on/off switches for
-- the optional sections (docs/16).

ALTER TABLE school_public_pages
    ADD COLUMN tagline VARCHAR(160) NULL AFTER primary_colour,
    ADD COLUMN about_text TEXT NULL AFTER requirements_text,
    ADD COLUMN template VARCHAR(20) NOT NULL DEFAULT 'classic' AFTER about_text,
    ADD COLUMN show_about TINYINT(1) NOT NULL DEFAULT 1 AFTER template,
    ADD COLUMN show_stats TINYINT(1) NOT NULL DEFAULT 1 AFTER show_about,
    ADD COLUMN show_branches TINYINT(1) NOT NULL DEFAULT 1 AFTER show_stats,
    ADD COLUMN show_requirements TINYINT(1) NOT NULL DEFAULT 1 AFTER show_branches;
