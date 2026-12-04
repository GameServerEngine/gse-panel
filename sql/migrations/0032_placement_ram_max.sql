-- Optional hard RAM ceiling for a game's per-slot placement estimate.
ALTER TABLE `DB_PREFIXplacement_requirements`
    ADD COLUMN `ram_max_mb` INT NULL AFTER `ram_slot_mb`;
