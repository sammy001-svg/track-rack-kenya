<?php
namespace App\Controllers;

use App\Core\Controller;
use App\Core\Schema;
use App\Core\Seo;
use App\Models\BlogPost;

class BlogController extends Controller
{
    /** Posts per page, after the lead story on the first. */
    private const PER_PAGE = 9;

    /** GET /blog — newest first, with the latest leading on page one. */
    public function index(): void
    {
        $model = new BlogPost();
        $topic = trim((string) ($_GET['topic'] ?? '')) ?: null;
        $page  = max(1, (int) ($_GET['page'] ?? 1));

        $total = $model->countPublished($topic);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page  = min($page, $pages);

        $posts = $model->published(self::PER_PAGE, ($page - 1) * self::PER_PAGE, $topic);

        // The newest post leads, full width, on the first unfiltered page.
        $lead = ($page === 1 && $topic === null && $posts !== []) ? array_shift($posts) : null;

        $title       = $topic !== null ? $topic . ' — The Tack Rack Blog' : 'The Tack Rack Blog';
        $description = $topic !== null
            ? "Articles on {$topic} from Tack Rack, Kenya's equestrian supplier since 1997."
            : 'Saddle fitting, horse care and tack advice from Tack Rack — Kenya\'s equestrian supplier since 1997, off Ngong Road, Nairobi.';

        $canonical = url('/blog') . ($topic !== null ? '?topic=' . rawurlencode($topic) : '')
                   . ($page > 1 ? ($topic !== null ? '&' : '?') . 'page=' . $page : '');

        $seo = Seo::make()
            ->title($title)
            ->description($description)
            ->canonical($canonical)
            ->schema(Schema::breadcrumbs(['Home' => url('/'), 'Blog' => null]))
            ->schema(Schema::blog(array_merge($lead ? [$lead] : [], $posts)));

        // A filtered or deep page adds nothing a search engine needs that the
        // first page and the posts themselves do not already give it.
        if ($page > 1 || $topic !== null) {
            $seo->noindex();
        }

        $this->view('site.blog-index', [
            'seo'       => $seo,
            'bodyClass' => 'page-blog',
            'lead'      => $lead,
            'posts'     => $posts,
            'topics'    => $model->topics(),
            'topic'     => $topic,
            'page'      => $page,
            'pages'     => $pages,
            'total'     => $total,
        ]);
    }

    /** GET /blog/{slug} */
    public function show(string $slug): void
    {
        $model = new BlogPost();
        $post  = $model->liveBySlug($slug);

        if ($post === null) {
            $this->notFound('That article is not available. It may have been moved or unpublished.');
        }

        $model->recordView((int) $post['id']);

        $url      = url('/blog/' . $post['slug']);
        $cover    = !empty($post['cover_image']) ? image($post['cover_image']) : null;
        $summary  = $post['meta_desc'] ?: ($post['excerpt'] ?: excerpt($post['body'], 160));

        $seo = Seo::make()
            ->title($post['meta_title'] ?: $post['title'])
            ->description($summary)
            ->type('article')
            ->canonical($url)
            ->image($cover, $post['cover_alt'] ?: $post['title'])
            ->property('article:published_time', date(DATE_ATOM, strtotime((string) $post['published_at'])))
            ->property('article:modified_time', date(DATE_ATOM, strtotime((string) $post['updated_at'])))
            ->property('article:section', (string) ($post['topic'] ?? ''))
            ->property('article:author', (string) ($post['author_name'] ?? ''))
            ->schema(Schema::breadcrumbs([
                'Home' => url('/'),
                'Blog' => url('/blog'),
                $post['title'] => null,
            ]))
            ->schema(Schema::article($post, $url, $cover));

        $this->view('site.blog-post', [
            'seo'       => $seo,
            'bodyClass' => 'page-blog-post',
            'post'      => $post,
            'url'       => $url,
            'cover'     => $cover,
            'related'   => $model->related($post, 3),
        ]);
    }
}
