-- Phase 5: plan features that switch parts of the app on and off.
-- has_reports: the reports pages and dashboard trends (Standard and up).
-- max_branches: how many branches a school can keep (Starter: one). NULL means no limit.
ALTER TABLE plans ADD COLUMN has_reports TINYINT(1) NOT NULL DEFAULT 1 AFTER has_compliance;
ALTER TABLE plans ADD COLUMN max_branches SMALLINT UNSIGNED NULL AFTER max_vehicles;

-- Databases seeded before this migration already have the plans; give Starter its limits.
UPDATE plans SET has_reports = 0, max_branches = 1 WHERE code = 'starter';
