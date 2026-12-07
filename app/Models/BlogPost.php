<?php
namespace App\Models;

use App\Core\Model;

class BlogPost extends Model
{
    protected string $table = 'blog_posts';

    /**
     * What makes a post visible on the site: published, and its publication
     * date has arrived. A published post dated in the future is scheduled,
     * and stays out of sight until then.
     *
     * The moment is bound as `:live_now` from PHP rather than read from
     * MySQL's NOW(), because `published_at` is stamped by PHP. See
     * Model::now() for why that matters — in short, a post published this
     * second must be on the site this second, and it cannot be if one clock
     * writes the date and a different clock decides whether it has arrived.
     */
    private const LIVE = '`status` = \'published\' AND `published_at` IS NOT NULL AND `published_at` <= :live_now';

    /** The bound parameters self::LIVE needs, merged with any others. */
    private static function liveParams(array $params = []): array
    {
        return $params + ['live_now' => self::now()];
    }

    /** Newest first, optionally narrowed to one topic. */
    public function published(int $limit = 12, int $offset = 0, ?string $topic = null): array
    {
        $sql    = 'SELECT * FROM `blog_posts` WHERE ' . self::LIVE;
        $params = [];

        if ($topic !== null && $topic !== '') {
            $sql .= ' AND `topic` = :topic';
            $params['topic'] = $topic;
        }

        // LIMIT and OFFSET cannot be bound under native prepares, so they
        // are cast here rather than passed through.
        $sql .= ' ORDER BY `published_at` DESC, `id` DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset);

        return $this->db()->all($sql, self::liveParams($params));
    }

    public function countPublished(?string $topic = null): int
    {
        if ($topic !== null && $topic !== '') {
            return $this->count(self::LIVE . ' AND `topic` = :topic', self::liveParams(['topic' => $topic]));
        }

        return $this->count(self::LIVE, self::liveParams());
    }

    /** A live post by its address, or null — drafts and scheduled posts 404. */
    public function liveBySlug(string $slug): ?array
    {
        return $this->db()->one(
            'SELECT * FROM `blog_posts` WHERE `slug` = :slug AND ' . self::LIVE . ' LIMIT 1',
            self::liveParams(['slug' => $slug])
        );
    }

    /** The topics that have at least one live post, busiest first. */
    public function topics(): array
    {
        return $this->db()->all(
            'SELECT `topic`, COUNT(*) AS `posts` FROM `blog_posts`
              WHERE ' . self::LIVE . " AND `topic` IS NOT NULL AND `topic` <> ''
              GROUP BY `topic` ORDER BY `posts` DESC, `topic` ASC",
            self::liveParams()
        );
    }

    /** Every topic ever used, for the suggestions in the admin form. */
    public function allTopics(): array
    {
        return array_column($this->db()->all(
            "SELECT DISTINCT `topic` FROM `blog_posts` WHERE `topic` IS NOT NULL AND `topic` <> '' ORDER BY `topic`"
        ), 'topic');
    }

    /**
     * Posts to read next: the same topic first, then the most recent, never
     * the post itself.
     */
    public function related(array $post, int $limit = 3): array
    {
        $sameTopic = [];

        if (!empty($post['topic'])) {
            $sameTopic = $this->db()->all(
                'SELECT * FROM `blog_posts` WHERE ' . self::LIVE . '
                    AND `topic` = :topic AND `id` <> :id
                  ORDER BY `published_at` DESC LIMIT ' . $limit,
                self::liveParams(['topic' => $post['topic'], 'id' => (int) $post['id']])
            );
        }

        if (count($sameTopic) >= $limit) {
            return $sameTopic;
        }

        // Named rather than positional placeholders, because self::LIVE now
        // binds one of its own and PDO will not take both styles at once.
        $exclude = array_merge([(int) $post['id']], array_map('intval', array_column($sameTopic, 'id')));
        $names   = [];
        $params  = [];

        foreach (array_values($exclude) as $i => $excludedId) {
            $names[]           = ':ex' . $i;
            $params['ex' . $i] = $excludedId;
        }

        $fill = $this->db()->all(
            'SELECT * FROM `blog_posts` WHERE ' . self::LIVE . ' AND `id` NOT IN (' . implode(', ', $names) . ')
              ORDER BY `published_at` DESC LIMIT ' . ($limit - count($sameTopic)),
            self::liveParams($params)
        );

        return array_merge($sameTopic, $fill);
    }

    /**
     * Every live post, with just the columns a sitemap entry needs.
     *
     * Here so that the sitemap does not carry its own copy of the LIVE
     * predicate. It used to, which meant two places had to agree about what
     * "published" means — and when one of them was wrong about the clock, a
     * new article was missing from the website and from the sitemap we hand
     * to Google, for different reasons that looked like the same symptom.
     */
    public function liveForSitemap(): array
    {
        return $this->db()->all(
            'SELECT `slug`, `updated_at`, `published_at` FROM `blog_posts`
              WHERE ' . self::LIVE . ' ORDER BY `published_at` DESC',
            self::liveParams()
        );
    }

    /** True when there is anything to show — the nav link depends on it. */
    public function hasLive(): bool
    {
        return $this->countPublished() > 0;
    }

    public function recordView(int $id): void
    {
        $this->db()->run('UPDATE `blog_posts` SET `views` = `views` + 1 WHERE `id` = :id', ['id' => $id]);
    }

    /** Every post for the admin list, with its live state worked out. */
    public function forAdmin(?string $status = null): array
    {
        $sql    = 'SELECT *, (' . self::LIVE . ') AS `is_live` FROM `blog_posts`';
        $params = [];

        if ($status === 'draft' || $status === 'published') {
            $sql .= ' WHERE `status` = :status';
            $params['status'] = $status;
        }

        return $this->db()->all(
            $sql . ' ORDER BY COALESCE(`published_at`, `created_at`) DESC, `id` DESC',
            self::liveParams($params)
        );
    }

    /** Roughly how long a reader will take, at 200 words a minute. */
    public static function readingMinutes(string $html): int
    {
        $words = str_word_count(strip_tags($html));

        return max(1, (int) round($words / 200));
    }
}
