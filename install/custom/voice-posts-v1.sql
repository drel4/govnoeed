-- Govnoeed: voice posts.
--
-- A voice post is an ordinary Audio row, flagged as an instance context attachment so it
-- stays out of the music library and can only be attached to a post (or comment) through
-- its pretty id. `context_id`/`context_unlisted`/`context_vid` already exist for exactly
-- this purpose, but the id has to be represented as a *negative* pretty id so that it does
-- not collide with legacy positive ids stored in the same column.
--
-- Records created before this migration have context_id = 0, i.e. "not a context
-- attachment", so nothing existing changes behaviour.

ALTER TABLE `audios`
    ADD COLUMN IF NOT EXISTS `context_voice` tinyint(1) NOT NULL DEFAULT 0 AFTER `context_unlisted`;

UPDATE `audios` SET `context_voice` = 0 WHERE `context_voice` <> 0 AND `context_unlisted` = 0;