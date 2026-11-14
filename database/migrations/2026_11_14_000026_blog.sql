-- =====================================================================
--  The blog
--
--  Articles written in the admin panel and published under /blog. The
--  body is HTML from the editor, cleaned on save by App\Core\HtmlSanitiser
--  before it is ever stored, so what is here is safe to render as-is.
--
--  A post is a draft until it is published; a published post with a
--  publication date in the future stays off the site until that date,
--  which is how a post is scheduled.
--
--  Idempotent: the table is created only if it is not already there.
-- =====================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `blog_posts` (
  `id`              INT UNSIGNED      NOT NULL AUTO_INCREMENT,
  `title`           VARCHAR(200)      NOT NULL,
  `slug`            VARCHAR(220)      NOT NULL,
  `excerpt`         VARCHAR(500)      NULL,
  `body`            LONGTEXT          NOT NULL,
  `cover_image`     VARCHAR(255)      NULL,
  `cover_alt`       VARCHAR(200)      NULL,
  `topic`           VARCHAR(80)       NULL,
  `author_name`     VARCHAR(120)      NULL,
  `meta_title`      VARCHAR(190)      NULL,
  `meta_desc`       VARCHAR(300)      NULL,
  `status`          ENUM('draft','published') NOT NULL DEFAULT 'draft',
  `published_at`    DATETIME          NULL,
  `reading_minutes` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  `views`           INT UNSIGNED      NOT NULL DEFAULT 0,
  `created_at`      DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_blog_posts_slug` (`slug`),
  KEY `ix_blog_posts_live` (`status`, `published_at`),
  KEY `ix_blog_posts_topic` (`topic`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
