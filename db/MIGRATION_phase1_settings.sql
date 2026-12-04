-- Phase 1, step 1 of 2: make the settings table scope-aware.
-- Safe to run while the old code is live: the new columns have defaults, so old queries keep working.
-- Run once:  sudo mysql YOUR_DB < db/MIGRATION_phase1_settings.sql
ALTER TABLE settings
  ADD COLUMN scope_type VARCHAR(10) NOT NULL DEFAULT 'platform' FIRST,
  ADD COLUMN scope_id INT UNSIGNED NOT NULL DEFAULT 0 AFTER scope_type,
  DROP PRIMARY KEY,
  ADD PRIMARY KEY (scope_type, scope_id, name);
