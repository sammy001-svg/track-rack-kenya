# Tack Rack Kenya

A modern quote-request e-commerce website and admin console for **Tack Rack Limited** —
Kenya's equestrian supplier since 1997, based off Ngong Road, near the Chequered Flag
opposite St Christophers School, Nairobi.

Built with **HTML/CSS/JS on the front end, PHP 8 on the back end, and MySQL/MariaDB**
for data. No frameworks, no Composer, no build step.

---

## What it is

A **hybrid catalog**: quote-request for anything that needs pricing by hand, direct
purchase for anything that doesn't.

- **Quote-only items** (the default) — saddles, made-to-order rugs, anything needing a
  fitting. The customer builds a quote list; staff price it and reply. This matches how
  Tack Rack actually sells: a saddle depends on the horse, a rug on the measurement, and
  imported stock moves with freight and duty.
- **Buyable items** — mark a product `buyable` with a visible price and customers can pay
  for it immediately by M-Pesa.

One list serves both. At checkout it splits automatically: the priced items go to payment,
everything else stays for a quote request. Neither path blocks the other.

On top of the shop sit the two services that actually distinguish the business —
**saddle fitting** (booked, scheduled and tracked) and **workshop repairs** (photographed,
assessed, quoted and tracked) — plus **customer accounts** that tie a person's quotes,
orders, fittings, repairs and saved horse measurements together.

### Catalog structure

The three pillars from the brief, each with its own sub-categories:

| Pillar | Sub-categories |
|---|---|
| **Rider** | Footwear (short boots, paddock boots, chaps), Riding Jackets & Vests, Breeches & Tights, Gloves & Accessories |
| **Horse** | Saddles & Accessories, Bridles/Bits/Reins, Saddle Pads & Blankets, Halters & Lead Ropes, Horse Health & Supplements |
| **Stable** | Grooming Kits & Supplies, Stable Equipment, Leather Care & Maintenance |

---

## Requirements

- PHP **8.1+** with `pdo_mysql`, `mbstring`, `fileinfo` and `openssl`
- MySQL **5.7+** or MariaDB **10.3+**
- Apache with `mod_rewrite` (or nginx, or PHP's built-in server for development)

XAMPP, WAMP and Laragon all satisfy this out of the box.

---

## Installation

### 1. Configure

Open `config/config.php` and check the `db` block. The defaults suit a stock XAMPP
install (`root`, no password, database `tackrack`).

For anything other than local development, copy the file rather than editing it:

```bash
cp config/config.php config/config.local.php
```

`config.local.php` is merged over `config.php` and is git-ignored, so credentials never
reach the repository. In production set:

```php
'app'     => ['env' => 'production', 'debug' => false, 'url' => 'https://tackrack.co.ke'],
'session' => ['secure' => true],
'mail'    => ['enabled' => true],
```

### 2. Install the database

```bash
php bin/install.php
```

This creates the database, applies `database/schema.sql`, loads `database/seed.sql`
(30 products, the full category tree, 5 brands, 5 written pages and the site settings),
and reports what it created.

| Flag | Effect |
|---|---|
| *(none)* | Create if missing, then apply schema, seed and migrations |
| `--fresh` | **Drop** and recreate everything — destroys all data |
| `--schema` | Schema and migrations only, no demo catalog |

You can also load the SQL by hand through phpMyAdmin: run `schema.sql`, then `seed.sql`,
then each file in `database/migrations/` in filename order.

### Upgrading an existing install

`schema.sql` is the Phase 1 baseline; everything added since lives in
`database/migrations/` and is applied on top. To bring an existing database up to date
**without touching your data**:

```bash
php bin/migrate.php --status   # show what is pending
php bin/migrate.php            # apply it
```

Each migration is recorded in a `migrations` table, so re-running is safe.

### 3. Serve it

**PHP's built-in server** (quickest for development):

```bash
php -S localhost:8000 -t public bin/router.php
```

**XAMPP / Apache** — point a virtual host's `DocumentRoot` at the `public/` directory:

```apache
<VirtualHost *:80>
    ServerName tackrack.local
    DocumentRoot "C:/Track Rack Kenya/public"
    <Directory "C:/Track Rack Kenya/public">
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

Then add `127.0.0.1  tackrack.local` to your hosts file.

> **Only `public/` should be web-accessible.** If you must drop the project inside
> `htdocs`, the application still works from `/Track Rack Kenya/public/`, but `app/`,
> `config/` and `database/` would then also be reachable over HTTP. Use a virtual host
> on any real deployment.

### 4. Sign in

    /admin/login
    admin@tackrack.co.ke

`bin/install.php` generates the password, prints it once and does not store it
anywhere else. Write it down when it appears.

If you built the database by importing `database/seed.sql` by hand, that row
carries the placeholder hash published with this repository. **Sign in and set
a real password under *Admin → My account* before the site is reachable from
outside.**

---

## Layout

```
app/
  bootstrap.php          Paths, autoloader, error handling, session, DB
  Core/                  Database, Router, Controller, Model, Csrf, Session,
                         Validator, Uploader, ImageProcessor, QuoteList,
                         Auth (staff), CustomerAuth (storefront),
                         Mailer, Smtp, Mpesa, helpers
  Controllers/           Public: Home, Shop, Product, Quote, Checkout,
                         Service, Account, Contact, Page, Seo
  Controllers/Admin/     Dashboard, Product, Category, Brand, Quote, Order,
                         Booking, Repair, Customer, Service, Message, Page,
                         Setting, User, Import
  Models/                Product, Category, Brand, Quote, Order, Payment,
                         Booking, RepairRequest, Customer, Service,
                         Message, Page, Setting, User
  Views/
    layouts/             site.php, admin.php, blank.php
    partials/            header, footer, product-card, account-nav,
                         admin-pagination
    site/                Public pages
    admin/               Admin screens
config/
  config.php             App configuration (config.local.php overrides it)
database/
  schema.sql             Phase 1 baseline — tables, keys, constraints
  seed.sql               Catalog, pages, settings, admin user
  migrations/            Additive changes applied on top of the baseline
public/                  >>> the web root <<<
  index.php              Front controller — every route is declared here
  .htaccess              Rewrites, caching, security headers
  uploads/.htaccess      Refuses to execute anything in the upload directory
  assets/css|js|img      main.css + account.css, admin.css, JS, SVG artwork
  uploads/               Uploaded images (products, brands, categories,
                         services, repairs, site)
storage/logs/            PHP, mail and M-Pesa logs
bin/
  install.php            Installer (schema + seed + migrations)
  migrate.php            Migration runner for existing installs
  router.php             Router for PHP's built-in server
```

Routes live in one place: **`public/index.php`**.

---

## The admin console

| Screen | What it does |
|---|---|
| **Dashboard** | Open quote requests, 14-day request chart, pipeline by status, most-requested and most-viewed products, plus a "needs attention" panel for products missing photographs and empty categories |
| **Quote requests** | Filter by status, open a request, set status and quoted total, keep internal notes, print a quote sheet, reply by email or WhatsApp |
| **Messages** | Contact-form inbox with read/unread state |
| **Products** | Full CRUD, multi-image galleries with a selectable primary image, size/colour options, stock status, optional visible pricing, featured and new flags, per-product SEO |
| **Categories** | Manage the pillar → sub-category tree, taglines, images, ordering, visibility |
| **Brands** | Logos and descriptions for the homepage brand wall and the shop filter |
| **Pages** | Edit Heritage, How to Order, Quote Process, Privacy and Terms |
| **Orders** | Filter by status and payment state, see cleared vs outstanding revenue, record bank or cash payments taken off-platform, print a receipt, email the customer on dispatch |
| **Saddle fittings** | Booking pipeline with an "coming up" view, confirm and schedule a date, set a fee, keep private notes, email the customer on confirmation |
| **Workshop repairs** | Assess damage from customer photographs, add your own, quote, track through the workshop, email at each stage |
| **Customers** | Registered accounts with their full history and saved horse measurements; disable or delete an account without losing its business records |
| **Services** | Edit the copy behind the saddle fitting and repairs pages |
| **Import & export** | Bulk CSV product import with a dry-run mode, plus CSV export of products, quotes and orders |
| **Settings** | Contact details, opening hours, social links, WhatsApp number, quote notifications, delivery pricing, M-Pesa credentials and SMTP |
| **Staff accounts** | Add users, set Administrator or Manager role, reset passwords, disable accounts |

Two roles: **Administrator** (everything, including settings and accounts) and
**Manager** (catalog, quotes, orders, services, messages, pages).

---

## Services

**Saddle fitting** (`/services/saddle-fitting`) — a booking form that captures the horse,
the discipline, the current saddle, whether we travel to the yard, and preferred dates.
Signed-in customers get one-click fill from their saved horses. Staff confirm a date in the
admin, which emails the customer; the booking then appears on their account.

**Workshop repairs** (`/services/repairs`) — a request form taking up to six photographs of
the damage, the item type and urgency. Staff assess, add their own photographs, quote a
figure and move it through *assessing → quoted → approved → in the workshop → ready*. Each
stage can email the customer with copy written for that stage.

---

## Payments

M-Pesa via Safaricom's **Daraja STK push**. The customer enters their number, gets a PIN
prompt, and the page polls until it clears — no manual refresh.

Configure it under **Settings → mpesa**: environment (sandbox or production), short code,
consumer key and secret, and passkey. Leave `mpesa_enabled` at `0` and the payment page
falls back to bank transfer and pay-on-collection.

The callback endpoint is `POST /checkout/mpesa/callback`. It is the one route exempt from
CSRF, because Safaricom posts to it server to server; it is protected instead by requiring
a `CheckoutRequestID` we generated and are still waiting on. Settlement is **idempotent** —
Safaricom retries, and a repeated callback for an already-settled payment changes nothing.

Every request and callback is logged to `storage/logs/mpesa.log`.

> Safaricom must be able to reach the callback URL, so it will not fire against
> `localhost`. For local testing use a tunnel (ngrok or similar) and set `app.url` to the
> tunnel address, or record payments manually from the admin order screen.

---

## Email

Transactional email prefers **SMTP** (Settings → mail) and falls back to PHP `mail()`.
There is a small SMTP client in `app/Core/Smtp.php` supporting STARTTLS, implicit SSL and
AUTH LOGIN — no dependency required.

Messages are wrapped in a branded, table-based HTML shell that survives Outlook, with a
plain-text alternative generated automatically.

**Nothing is ever lost to a mail failure.** Every quote, order, booking and repair is
written to the database *before* mail is attempted, and failures are logged to
`storage/logs/mail.log` rather than thrown.

---

## Text messages

SMS notifications go out through **Shanfix SMS**, over its `/api/v1` endpoints. They sit
alongside email rather than replacing it: the office is alerted the moment an enquiry
arrives, and the customer is kept informed as it moves.

### Setting it up

Everything lives on one screen, **Admin → Text messages**. There are three required
fields, all of them from the API section of your Shanfix account:

| Field | What it is |
| --- | --- |
| Shanfix address | The installation, e.g. `sms.shanfix.co.ke`. A scheme and a trailing `/api/v1` are both tolerated. |
| API client ID | Sent as the `X-Client-Id` header |
| API key | Sent as `X-Api-Key`. Stored, never shown again — leave the field blank to keep the saved one, or **Clear the key** to remove it. |

Optional: a **Sender ID** (left blank, Shanfix uses the first approved ID on the account),
and **extra numbers to alert**, one per line. The shop telephone number from Site settings
is always alerted, so that box is for additions only.

Two checkboxes decide who hears anything: one for alerting the shop when an enquiry
arrives, one for keeping customers informed about their own. A third, **Send text messages
at all**, is the pause switch — it lets you stop sending without throwing the credentials
away.

Nothing can send until the address, client ID and API key are all present, so an
installation without credentials behaves exactly as it did before.

### Proving it works

Credentials that look right and messages that never arrive is the failure this screen is
built to rule out, so the test runs in the same order the system does:

1. **Check connection** asks Shanfix whether it accepts the credentials and reports the
   credit on the account. It sends nothing and costs nothing.
2. **Send test message** sends one real message to a handset you can look at, bypassing
   the queue. It costs one unit and is logged like any other.
3. **Check everything** walks the whole chain in the order it actually works and names
   what is stopping messages. Start here when texts are not arriving and you do not know
   why. It sends nothing.

Ten separate things have to line up before a text arrives, and from the outside every one
of them fails identically: nothing happens. *Check everything* tells them apart —

| Checked | What a failure looks like |
| --- | --- |
| The three credentials | Each reported separately, so a missing one is not mistaken for a wrong one |
| Sending switched on | Off means nothing is even queued |
| Connection to Shanfix | Distinguishes *could not reach that address* from *Shanfix refused these credentials*, quoting its exact words |
| Credit on the account | Accepted credentials with zero units refuses every message |
| Sender ID | Blank is fine **only** if the account has an approved one, otherwise every send is refused |
| Who is alerted | The shop number not being a mobile, with no extras added, means nobody is told |
| The two switches | Off is reported as a setting, not a fault |
| The cron job | Messages waiting several minutes means nothing is draining the queue |
| Failures so far | With the most recent reason Shanfix gave |
| Enquiries unannounced | Notifications never attempted, because SMS was off |

The verdict line at the top is the first blocking failure, since that is the one to fix
first — but everything after it is reported too, so fixing one problem does not simply
reveal the next.

### Nothing is sent during a visitor's request

Messages are written to `sms_messages` inside the request that caused them and sent later
by cron. A gateway that is slow, unreachable or out of credit therefore cannot delay a
form submission or lose an enquiry — the same guarantee email has.

Add one cron job on the server:

```
* * * * * /usr/local/bin/php /home/USER/public_html/bin/sms-worker.php --quiet
```

`--quiet` keeps it silent unless something happened, so cron only emails you about real
events. The worker is safe to run as often as you like: a named database lock means only
one copy sends at a time, and a batch is held well inside Shanfix's 60-a-minute limit so a
backlog drains over several runs rather than being refused.

```
php bin/sms-worker.php --status        # queue depth, credit remaining, spend today
php bin/sms-worker.php --test=07XX…    # send one message now and report what happened
php bin/check-sms.php                  # the whole layer, without sending anything
```

### Send now, without waiting for cron

When anything is waiting, a **Send now** button appears beside the *Waiting* figure on
**Admin → Text messages**. It drains the queue there and then — for a site where the cron
job has not been added yet, or for the minute after fixing something, when nobody wants
to sit and watch a number.

It is the same code cron runs. `App\Core\SmsRunner` holds the drain, and both the button
and `bin/sms-worker.php` call it, so there is one implementation of "claim it, send it,
record what happened, decide whether to retry" rather than two that drift.

Both take the same named database lock, with a timeout of zero. Press the button during a
cron run and it stands down with *"The cron job is sending them right now"* rather than
sending everything twice — waiting would only mean sending twice a moment later. The
button's batch is smaller than cron's and time-boxed to 20 seconds, because somebody is
watching a page load; whatever is left goes on the next pass.

### Retries

A failure that could succeed later — a rate limit, a timeout, a gateway having a bad
moment — is retried after 2, 10, 30 and 120 minutes, then given up on. A failure that never
could succeed, such as a number Shanfix refuses or a rejected credential, stops at the first
attempt rather than retrying for hours.

**Admin → Text messages** shows every message sent or waiting, what each cost, the credit
left on the account, and a one-click resend for anything that failed. The sidebar badge
counts failures and near misses, not queued messages, which clear on their own within
the minute.

### Not set up is itself reported

The worst failure here is the quiet one. With no credentials entered, an enquiry arrives,
the notification layer finds SMS disabled, sends nothing and returns — leaving no row, no
log and no error. Everything looks fine until a customer asks why they never heard back.

So a notification that could not even be attempted is counted. The Text messages screen
says how many were missed, when the last one was, and which of the two reasons applies:

> **4** notifications were not sent because text messages have never been set up. The most
> recent was 22 min ago. Fill in the three fields below, then press Check connection. The
> enquiries themselves are all safe — only the alerts were missed.

The count appears on the sidebar badge too, so it is visible without opening the screen,
and it clears the moment a message actually reaches Shanfix — not when the credentials are
filled in, because a wrong key looks identical until something is sent.

Deliberately switching alerts off is a choice, not a fault, and is never counted.

Copy is written as plain ASCII and kept inside one 160-character segment. Customers' own
words reach these templates, so accented letters and the curly quotes a word processor
inserts are transliterated on the way in — one such character would otherwise drop the
whole message to 70 characters a segment and double its cost.

---

## Design

A high-end editorial system rather than a generic shop theme.

- **Palette** — bone paper `#F7F4EF`, ink `#14110E`, saddle-tan accent `#8A5A2B`, brass `#B99149`
- **Type** — Fraunces (display serif) over Inter (UI sans), both from Google Fonts
- **Homepage** — split-screen hero, discipline marquee, three-pillar curation grid with
  hover-revealed sub-category links, dark high-contrast product spotlight, craft strip,
  brand wall, and the tan "Effortless Action" CTA banner
- **Motion** — IntersectionObserver scroll reveals with sibling stagger, header that
  turns transparent over the hero and hides on downward scroll, wipe-underline links,
  fill-from-below buttons. Everything respects `prefers-reduced-motion`
- **Responsive** — fluid `clamp()` type and spacing, no horizontal overflow, a full
  mobile drawer, and card quick-add always visible on touch devices

### Photography

The site ships with real photography under the [Unsplash License](https://unsplash.com/license),
which permits commercial use without permission or attribution. Provenance for every file
is recorded in [`public/assets/img/CREDITS.md`](public/assets/img/CREDITS.md).

Each image is generated as a **JPEG + WebP pair** and served through `<picture>`, so
supporting browsers get WebP and everything else falls back cleanly. Uploaded product
photographs get the same treatment automatically via `ImageProcessor`.

Actual download per page (one format per image, below-the-fold images lazy-loaded):

| Page | Images | WebP | JPEG fallback |
|---|---|---|---|
| Home | 9 | 662 KB | 974 KB |
| Heritage | 5 | 374 KB | 606 KB |
| Catalog | 4 | 208 KB | 309 KB |
| Services | 3 | 193 KB | 300 KB |

**Products with no photograph fall back to their own section's image** — a bridle shows
saddlery, a grooming kit shows grooming — so the catalog reads as a real shop rather than
a grid of identical placeholders. The moment a product gets its own photograph in the
admin, that takes over.

These are stand-ins for Tack Rack's own photography. `CREDITS.md` lists which file appears
where, with the aspect ratio each needs, so they can be swapped one at a time.

---

## SEO

Every `<head>` is assembled by `app/Core/Seo.php` rather than hand-written per view, so
titles, descriptions, canonicals, robots directives and social cards stay consistent.
`app/Core/Schema.php` builds the JSON-LD.

### Titles and descriptions

Titles render as `Page title | Tack Rack Kenya`, clamped to the ~60 characters Google
displays. When a page's own title needs the room the suffix is dropped rather than the
title being cut. Descriptions clamp to 158 characters on a word boundary.

Every level can be overridden in the admin, and falls back sensibly when left blank:

| Level | Set in | Falls back to |
|---|---|---|
| Homepage | Settings → seo | Site tagline |
| Category | Categories → edit | Category name and description |
| Product | Products → edit | Product name, category, brand, and location |
| Service | Services → edit | Service name and tagline |
| CMS page | Pages → edit | Page title and subtitle |

The product form shows a **live Google-result preview** with character meters that turn
amber when a description is too short and red when either will be truncated.

### Structured data

One `@graph` per page, so entities cross-reference instead of sitting as unrelated blobs:

| Page | Schema types |
|---|---|
| All | `SportingGoodsStore`, `WebSite` (with sitelinks search box) |
| Product | `Product` + `Offer`, `BreadcrumbList` |
| Category | `CollectionPage` + `ItemList`, `BreadcrumbList` |
| Services | `Service`, `FAQPage`, `BreadcrumbList` |
| Heritage | `AboutPage` |
| Contact | `ContactPage` |
| Quote process / How to order | `FAQPage` |

`SportingGoodsStore` carries address, phone, opening hours as machine-readable
`openingHoursSpecification`, and social profiles as `sameAs`. Add coordinates under
Settings → contact and `geo` is published too — it is omitted while blank rather than
guessed.

**Prices are only published in structured data when they are publicly visible on the
page.** Quote-only products get an `Offer` carrying availability and a "Price on request"
`priceSpecification` but no price. Search Console may flag those as *"Missing field
price"* — that is a benign warning, not an error, and asserting a price Google cannot
verify on the page is the thing that actually risks a penalty.

### Crawl hygiene

- **Filtered catalog URLs** (`?q=`, `?brand=`, `?sort=`, `?stock=`) are `noindex, follow`
  and canonical back to the clean category page — filters otherwise generate unlimited
  near-duplicate URLs
- **Paginated pages** stay indexable with a self-referencing canonical and their own
  `— Page N` title
- **Transactional and account pages** are `noindex` and blocked in `robots.txt`
- **Legal pages** are `noindex` — they carry no search value and only consume crawl budget
- **The sitemap contains only indexable URLs.** Every URL in it returns 200 and is
  `index, follow`; nothing that is `noindex` appears there, so Search Console will not
  report "Submitted URL marked noindex"

### After going live

1. Verify the domain in **Google Search Console** and submit `/sitemap.xml`
2. Run a few pages through the [Rich Results Test](https://search.google.com/test/rich-results)
3. Set the **map coordinates** under Settings → contact (copy them from Google Maps)
4. Create a **Google Business Profile** for the Ngong Road shop — for a local retailer
   this drives more traffic than anything on the site itself
5. Set the share image under Settings → seo if you want something other than the default
6. Fill in the meta title and description for each category — the defaults are good
   starting points, but you know the terms your customers actually use

---

## Security

- **Prepared statements everywhere** — no string-interpolated SQL. Table and column
  names are never taken from user input
- **CSRF tokens** on every POST, verified centrally in the front controller before
  routing; failures return 419
- **Output escaping** via `e()` on every dynamic value. The one exception is CMS page
  bodies, which are sanitised on save — scripts, iframes, forms, inline event handlers
  and `javascript:` URLs are stripped, and only a formatting tag whitelist survives
- **Passwords** hashed with `password_hash()` (bcrypt), rehashed on login when the
  algorithm moves on
- **Login throttling** — six failed attempts triggers a ten-minute lockout
- **Uploads** validated by real MIME type via `finfo`, not the client-supplied name;
  stored with generated filenames; PHP execution disabled in `uploads/` by `.htaccess`
- **Sessions** — HttpOnly, SameSite=Lax, regenerated on login, `secure` flag ready for HTTPS
- **Honeypot fields** on every public form
- **Last-administrator guard** — the final active admin cannot be deleted, demoted or disabled
- **Separate customer and staff sessions** — different session keys, models and guards, so a
  storefront login can never be mistaken for a staff login
- **Password reset tokens** stored as SHA-256 hashes with a one-hour expiry; the reset
  endpoint never reveals whether an address is registered
- **Order ownership** — an order is viewable only by the account that owns it or the guest
  session that placed it
- **Login throttling** on both the staff (6 attempts / 10 min) and customer (8 / 15 min) sides

---

## Notes on behaviour

- **Quote requests are always written to the database first**, then a notification email
  is attempted. Mail is disabled by default (`mail.enabled`) because PHP's `mail()` fails
  silently on most XAMPP installs — no enquiry is ever lost to a mail failure. Failures
  are logged to `storage/logs/mail.log`
- **Deleting a product does not damage past quotes.** Quote lines store a snapshot of the
  product name and SKU, so historical records stay readable
- **Quote references** are `TR-YYMMDD-XXXX`, checked for collisions before use. The prefix
  is editable in Settings
- **The quote list** lives in the session, caps at 60 lines, and silently drops items whose
  product has since been deleted or unpublished
- **Buyable requires a real price.** Ticking "allow direct purchase" without a visible price
  above zero is refused and reported, so nothing can ever be sold at KSh 0
- **Stock is optional.** Leave `stock_qty` blank for made-to-order items. When it is set,
  paid orders decrement it and the product flips to "currently unavailable" at zero
- **Registering claims your history.** Past quotes, bookings and repairs sent from the same
  email address are attached to the new account automatically
- **Images are optimised where possible.** GD downscales anything over 1600px and writes a
  WebP alongside. Where GD is missing, files are stored as uploaded rather than failing
- **Publishing is immediate.** A blog post reaches the homepage, the blog index and
  `sitemap.xml` in the same second it is published. It is held back only when *Schedule
  this post* is ticked, and then only until the date on it
- **One clock decides.** Dates the application writes are compared against PHP's clock,
  never MySQL's `NOW()` — see `App\Core\Model::now()`. Two clocks either side of
  "has this moment arrived?" is how a post published now stays invisible for three hours
  on a host whose MySQL runs on UTC. The same rule governs the SMS queue's `due_at` and
  password-reset expiry. `php bin/check-clock.php` reports what the two clocks say and
  whether anything is being held back; `php bin/check-publishing.php` is the regression
  test, and it deliberately shoves the database's clock three hours either way to prove
  the answer does not move
- **Pages are not cached by proxies without asking.** Every response from the front
  controller carries `Cache-Control: no-cache, must-revalidate`, so a CDN or company
  proxy revalidates rather than serving a copy taken before an article existed. Static
  assets are untouched — Apache serves those from disk with the long expiry in
  `public/.htaccess`
- **The spam trap must never catch a customer.** All six public forms hide one input that
  a human never fills; anything that arrives in it is refused. Its name comes from
  `Validator::HONEYPOT` and must be something a browser cannot classify — it was once
  `website`, which Chrome's autofill and every password manager fill from the saved
  profile, so customers were refused on a field they could not see and never told why.
  It is hidden with `display:none`, not parked off-screen: a field at `left:-9999px` is
  still laid out and still gets filled. Rejections are written to `storage/logs/spam.log`
  with the contact details, so somebody caught wrongly can still be called back.
  `php bin/check-forms.php` is the regression test
- **No validation error can be invisible.** An error key beginning with an underscore
  belongs to no input on the form, so there is nothing to highlight. Controllers show it
  through `Validator::formError()` instead of the generic "correct the highlighted
  fields" line — that line with nothing highlighted is a dead end, and the customer
  resubmits the same form until they give up

---

## Before going live

1. Change the admin password, and delete or rename the seeded account
2. Create `config/config.local.php` with production credentials; set `debug` to `false`
   and `env` to `production`
3. Point the document root at `public/`, and serve over HTTPS with `session.secure = true`
4. Set `app.url` to the canonical domain — M-Pesa callbacks and reset links depend on it
5. Replace the seeded demo catalog with the real inventory and photographs
   (Admin → Import & export takes a CSV; run it as a dry run first). Swap the stock
   photography for Tack Rack's own — see `public/assets/img/CREDITS.md`
6. Add the Google Maps embed URL and Instagram link in Settings
7. Configure SMTP and send yourself a test — quote and order confirmations depend on it
8. Set delivery pricing and the free-delivery threshold under Settings → commerce
9. Enter live Daraja credentials and switch `mpesa_env` to `production`. Test with one real
   low-value transaction before announcing it
10. Decide which products are `buyable`. Everything stays quote-only until you say otherwise
11. Submit `/sitemap.xml` to Google Search Console
