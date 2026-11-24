CREATE TABLE IF NOT EXISTS ovk_stories (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 owner_id BIGINT UNSIGNED NOT NULL,
 type ENUM('photo','video') NOT NULL,
 status ENUM('uploaded','active','deleted') NOT NULL DEFAULT 'uploaded',
 media_file VARCHAR(80) NOT NULL,
 poster_file VARCHAR(80) NOT NULL,
 width INT NOT NULL, height INT NOT NULL, duration DOUBLE NOT NULL DEFAULT 7,
 caption VARCHAR(1000) NOT NULL DEFAULT '', audio_id BIGINT UNSIGNED NULL,
 audio_start INT NOT NULL DEFAULT 0,
 allow_comments TINYINT NOT NULL DEFAULT 1, allow_share TINYINT NOT NULL DEFAULT 1,
 privacy ENUM('all','followers','friends','only_me') NOT NULL DEFAULT 'all',
 created_at BIGINT NOT NULL, expires_at BIGINT NOT NULL,
 deleted_by BIGINT UNSIGNED NULL, deletion_reason VARCHAR(500) NULL,
 INDEX feed (status,expires_at,created_at), INDEX owner_feed (owner_id,status,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;
CREATE TABLE IF NOT EXISTS ovk_story_uploads (
 token_hash CHAR(64) PRIMARY KEY, owner_id BIGINT UNSIGNED NOT NULL,
 type ENUM('photo','video') NOT NULL, expires_at BIGINT NOT NULL,
 story_id BIGINT UNSIGNED NULL, claimed TINYINT NOT NULL DEFAULT 0,
 INDEX owner_expiry (owner_id,expires_at)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ovk_story_likes (
 story_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL,
 created_at BIGINT NOT NULL, PRIMARY KEY(story_id,user_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ovk_story_views (
 story_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL,
 created_at BIGINT NOT NULL, PRIMARY KEY(story_id,user_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ovk_story_comments (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 story_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL,
 text TEXT NOT NULL, created_at BIGINT NOT NULL, deleted TINYINT NOT NULL DEFAULT 0,
 deleted_by BIGINT UNSIGNED NULL, INDEX story_comments(story_id,deleted,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;
CREATE TABLE IF NOT EXISTS ovk_story_reposts (
 story_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL,
 post_id BIGINT UNSIGNED NULL, created_at BIGINT NOT NULL,
 PRIMARY KEY(story_id,user_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ovk_story_reports (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 story_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL,
 reason VARCHAR(500) NOT NULL, created_at BIGINT NOT NULL,
 resolved TINYINT NOT NULL DEFAULT 0, UNIQUE KEY reporter(story_id,user_id),
 INDEX moderation(resolved,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;
