-- Govnoeed: per-user avatar shape scope.
--
-- `style_avatar` is a viewer preference: the chosen shape is applied to every avatar the
-- viewer sees. `style_avatar_own_only` lets a user opt out so that other people's avatars
-- keep their default shape while their own avatar still uses the shape they picked.
--
-- Additive only; the default (0) preserves the existing behaviour for every account.
ALTER TABLE `profiles`
    ADD COLUMN IF NOT EXISTS `style_avatar_own_only` tinyint(1) NOT NULL DEFAULT 0 AFTER `style_avatar`;