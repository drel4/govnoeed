-- Govnoeed: second verification tier.
--
-- Additive only. `verified` keeps its upstream meaning ("account is verified"),
-- `verified_second` just adds an extra checkmark next to the regular one.
-- A profile may only hold the second tier while the first one is held, so the
-- value is reset wherever the account is not verified at all.
ALTER TABLE `profiles`
    ADD COLUMN IF NOT EXISTS `verified_second` tinyint(1) NOT NULL DEFAULT 0 AFTER `verified`;

UPDATE `profiles` SET `verified_second` = 0 WHERE `verified` = 0 AND `verified_second` = 1;