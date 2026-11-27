<?php
namespace App\Controllers\Admin;

use App\Core\Controller;
use App\Core\HtmlSanitiser;
use App\Core\Session;
use App\Core\Uploader;
use App\Core\Validator;
use App\Models\BlogPost;
use RuntimeException;

class BlogController extends Controller
{
    public function index(): void
    {
        $status = $_GET['status'] ?? null;
        $model  = new BlogPost();

        $this->view('admin.blog.index', [
            'pageTitle' => 'Blog',
            'posts'     => $model->forAdmin($status),
            'status'    => $status,
            'counts'    => [
                'all'       => $model->count(),
                'published' => $model->count("`status` = 'published'"),
                'draft'     => $model->count("`status` = 'draft'"),
            ],
        ], 'layouts.admin');
    }

    public function create(): void
    {
        $this->view('admin.blog.form', [
            'pageTitle' => 'New post',
            'post'      => null,
            'topics'    => (new BlogPost())->allTopics(),
            'errors'    => Session::errors(),
        ], 'layouts.admin');

        Session::clearOld();
    }

    public function store(): void
    {
        $data = $this->validate(null);

        if ($data === null) {
            $this->redirect('/admin/blog/create');
        }

        $model = new BlogPost();
        $data['slug'] = $model->uniqueSlug(trim((string) ($_POST['slug'] ?? '')) ?: $data['title']);

        if (Uploader::present($_FILES['cover'] ?? null)) {
            try {
                $data['cover_image'] = (new Uploader(config('uploads')))->store($_FILES['cover'], 'blog');
            } catch (RuntimeException $e) {
                Session::flashInput($_POST);
                Session::flash('error', 'The cover image was not saved: ' . $e->getMessage());
                $this->redirect('/admin/blog/create');
            }
        }

        $id = $model->create($data);

        Session::clearOld();
        Session::flash('success', $data['status'] === 'published'
            ? 'Post published.'
            : 'Draft saved. It is not on the website until you publish it.');
        $this->redirect('/admin/blog/' . $id . '/edit');
    }

    public function edit(string $id): void
    {
        $model = new BlogPost();
        $post  = $model->find((int) $id);

        if ($post === null) {
            Session::flash('error', 'That post no longer exists.');
            $this->redirect('/admin/blog');
        }

        $this->view('admin.blog.form', [
            'pageTitle' => 'Edit: ' . $post['title'],
            'post'      => $post,
            'topics'    => $model->allTopics(),
            'errors'    => Session::errors(),
        ], 'layouts.admin');

        Session::clearOld();
    }

    public function update(string $id): void
    {
        $postId = (int) $id;
        $model  = new BlogPost();
        $post   = $model->find($postId);

        if ($post === null) {
            Session::flash('error', 'That post no longer exists.');
            $this->redirect('/admin/blog');
        }

        $data = $this->validate($post);

        if ($data === null) {
            $this->redirect('/admin/blog/' . $postId . '/edit');
        }

        // A changed address is allowed, but only to one nobody else has.
        $wantedSlug   = trim((string) ($_POST['slug'] ?? ''));
        $data['slug'] = $wantedSlug !== '' && $wantedSlug !== $post['slug']
            ? $model->uniqueSlug($wantedSlug, $postId)
            : $post['slug'];

        $uploader = new Uploader(config('uploads'));

        if (isset($_POST['remove_cover']) && !empty($post['cover_image'])) {
            $uploader->delete($post['cover_image']);
            $data['cover_image'] = null;
        }

        if (Uploader::present($_FILES['cover'] ?? null)) {
            try {
                $new = $uploader->store($_FILES['cover'], 'blog');

                if (!empty($post['cover_image'])) {
                    $uploader->delete($post['cover_image']);
                }

                $data['cover_image'] = $new;
            } catch (RuntimeException $e) {
                Session::flashInput($_POST);
                Session::flash('error', 'The cover image was not saved: ' . $e->getMessage());
                $this->redirect('/admin/blog/' . $postId . '/edit');
            }
        }

        $model->updateById($postId, $data);

        Session::clearOld();
        Session::flash('success', match (true) {
            $data['status'] === 'draft'                                   => 'Saved as a draft. It is not on the website.',
            strtotime((string) $data['published_at']) > time()           => 'Scheduled. It goes live on ' . pretty_date($data['published_at'], true) . '.',
            $post['status'] === 'draft'                                   => 'Published. It is now live on the website.',
            default                                                       => 'Changes saved and live.',
        });
        $this->redirect('/admin/blog/' . $postId . '/edit');
    }

    public function destroy(string $id): void
    {
        $model = new BlogPost();
        $post  = $model->find((int) $id);

        if ($post !== null) {
            // The cover belongs to this post alone. Pictures inside the body
            // are left where they are: one may have been reused in another
            // post, and a stray file costs nothing while a broken image would.
            (new Uploader(config('uploads')))->delete($post['cover_image']);
            $model->deleteById((int) $id);
            Session::flash('success', 'Post deleted.');
        }

        $this->redirect('/admin/blog');
    }

    /**
     * POST /admin/blog/upload-image — a picture dropped into the editor.
     * Answers in JSON so the editor can place it without leaving the page.
     */
    public function uploadImage(): void
    {
        if (!Uploader::present($_FILES['image'] ?? null)) {
            $this->json(['ok' => false, 'error' => 'No image was received.'], 422);
        }

        try {
            $path = (new Uploader(config('uploads')))->store($_FILES['image'], 'blog');
        } catch (RuntimeException $e) {
            $this->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }

        // The editor stores the path as-is, so it stays valid whatever
        // address the site is reached at; image() adds the host for display.
        $this->json(['ok' => true, 'path' => $path, 'url' => image($path)]);
    }

    /**
     * Settle a freely typed topic against the ones already in use.
     *
     * The field is deliberately open — anyone writing a post can invent a
     * topic simply by typing it. The cost of that freedom is that "Saddle
     * fitting", "saddle fitting" and "Saddle  Fitting" would otherwise be
     * three separate headings on the blog, each holding a fraction of the
     * articles that belong together. So: collapse the spacing, and if the
     * topic already exists in any casing, adopt the spelling the site is
     * already using. Only a genuinely new topic is created, and it is
     * capitalised so it reads as a heading.
     */
    private function settleTopic(string $typed): ?string
    {
        $typed = trim((string) preg_replace('/\s+/u', ' ', $typed));

        if ($typed === '') {
            return null;
        }

        foreach ((new BlogPost())->allTopics() as $existing) {
            if (mb_strtolower($existing) === mb_strtolower($typed)) {
                return $existing;
            }
        }

        // Lift the first letter only. Upper-casing each word would turn
        // "HKM rugs" into "Hkm Rugs".
        return mb_strtoupper(mb_substr($typed, 0, 1)) . mb_substr($typed, 1);
    }

    /**
     * Validate the submitted form and turn it into a row, or flash the
     * errors and return null. $existing is the post being edited, if any.
     */
    private function validate(?array $existing): ?array
    {
        $body = HtmlSanitiser::clean((string) ($_POST['body'] ?? ''));

        $validator = new Validator($_POST);
        $validator->require('title', 'Title')->max('title', 200, 'Title')
            ->max('excerpt', 500, 'Summary')
            ->max('topic', 80, 'Topic')
            ->max('author_name', 120, 'Author')
            ->max('cover_alt', 200, 'Cover description')
            ->max('meta_title', 190, 'Meta title')
            ->max('meta_desc', 300, 'Meta description');

        // Judge the body on what survives cleaning, so a post that is only
        // empty paragraphs or a stripped script is rightly refused.
        if (trim(strip_tags($body, '<img>')) === '') {
            $validator->addManualError('body', 'Write the article before saving it.');
        }

        // A date is only honoured when scheduling is asked for. Otherwise
        // publishing means now — the date left in the field from a previous
        // visit must not quietly hold the article back.
        $scheduling = ($_POST['schedule'] ?? '') !== '';
        $publishAt  = $scheduling ? trim((string) ($_POST['published_at'] ?? '')) : '';

        if ($scheduling && $publishAt === '') {
            $validator->addManualError('published_at', 'Choose when it should go live, or untick scheduling to publish now.');
        } elseif ($publishAt !== '' && strtotime($publishAt) === false) {
            $validator->addManualError('published_at', 'That is not a date and time we understand.');
        }

        if ($validator->fails()) {
            Session::flashErrors($validator->errors());
            Session::flashInput($_POST);
            Session::flash('error', 'Please correct the highlighted fields.');
            return null;
        }

        $publish = ($_POST['action'] ?? 'draft') === 'publish';

        // An article that is already out keeps its original date, so editing
        // it does not shunt it back to the top of the blog. One that is only
        // *scheduled* has no such claim: unticking the box and pressing
        // Publish must put it out now, not leave it sitting on a future date.
        $alreadyLive = !empty($existing['published_at'])
            && strtotime((string) $existing['published_at']) <= time();

        $publishedAt = match (true) {
            $scheduling              => date('Y-m-d H:i:s', (int) strtotime($publishAt)),
            $publish && $alreadyLive => $existing['published_at'],
            $publish                 => date('Y-m-d H:i:s'),
            default                  => $existing['published_at'] ?? null,
        };

        return [
            'title'           => $validator->value('title'),
            'excerpt'         => $validator->value('excerpt') ?: null,
            'body'            => $body,
            'cover_alt'       => $validator->value('cover_alt') ?: null,
            'topic'           => $this->settleTopic((string) $validator->value('topic')),
            'author_name'     => $validator->value('author_name') ?: null,
            'meta_title'      => $validator->value('meta_title') ?: null,
            'meta_desc'       => $validator->value('meta_desc') ?: null,
            'status'          => $publish ? 'published' : 'draft',
            'published_at'    => $publishedAt,
            'reading_minutes' => BlogPost::readingMinutes($body),
        ];
    }
}
