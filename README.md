# Dimov Site Audit

A PHP/MySQL SaaS that scores any web page for design and technical quality in about two minutes, then
redesigns that same page with AI from its own content. Visitors get a free score; paid plans (Stripe
Checkout or prepaid credits) unlock the full design review, before/after previews on desktop and phone,
a downloadable HTML page and whole-site redesigns. Bilingual (English / Bulgarian).

![Home page](docs/screenshots/live-home-desktop.webp)

## Features

- **Audit of any page**: 18 in-house checks plus Google PageSpeed Insights (speed, SEO, accessibility,
  setup and security), and an AI design review scored against a fixed eight-area rubric from desktop and
  phone screenshots.
- **AI redesign**: a two-step pipeline (design brief, then the page build) using the Anthropic Messages
  API, with automatic continuation when a build hits the token limit, optional stock photos (Unsplash /
  Pexels), "match the look" of an earlier redesign and a `tokens.css` export for developers.
- **Previews that cannot be saved**: redesigns are served in a script-free sandbox; paid previews are
  rendered to watermarked full-page images through signed, expiring links.
- **Payments**: Stripe Checkout for single pages, upgrades for the price difference, credit top-ups of
  any amount priced per page from its size, promo codes, and a webhook that verifies plan and amount.
- **Whole-site redesigns**: crawl the homepage, links and sitemap, price each page, redesign in one
  shared style with a bounded number of parallel jobs, deliver as a ZIP.
- **Accounts and admin panel**: registration, password reset by email, saved reports, a dashboard with
  scans, sales, revenue, AI cost and margin per page, audit logs and re-runs, a gallery moderation queue
  and build-request inbox.
- **Growth features**: gift links, share pages with generated OG images (GD), a score badge, a public
  gallery of consented examples, campaign/UTM attribution without cookies, sitemap with hreflang,
  JSON-LD, `llms.txt` and IndexNow.
- **i18n**: every string lives in `lang/en.php` and `lang/bg.php`; each audit keeps its language through
  the review, checkout and emails.

![Pricing](docs/screenshots/pricing.jpg)

## Stack

- PHP 8.0+ (curl, dom, mbstring, pdo_mysql, gd), no framework and no Composer
- MySQL / MariaDB (schema migrates itself on first request)
- Stripe Checkout + webhooks, Anthropic Messages API, Google PageSpeed Insights API
- Plain CSS and a small vanilla JS before/after slider (`compare.js`); Manrope and Playfair Display
  fonts self-hosted (SIL OFL)
- Designed for shared cPanel hosting: one cron job, `.htaccess` hardening, `.user.ini`

## Architecture

```
index.php / redesign.php      landing pages (scan form)
scan.php -> result.php        create the audit, poll run.php until scores are ready
run.php, lib/audit.php        fetch page, own checks + PageSpeed, lib/review.php for the AI design review
checkout.php, lib/stripe.php  Stripe Checkout session;  webhook.php marks paid / adds credits
worker.php, lib/redesign.php  cron worker: AI brief + build, screenshots, email (lib/delivery.php)
preview.php, render.php       sandboxed preview and signed render links;  download.php for HTML/ZIP
site.php, run_site.php        whole-site crawl and pricing (lib/site.php, lib/sitepack.php)
credits.php, gift.php         credit top-ups and gift links
s.php, og.php, badge.php      share page, OG image, footer badge
examples.php, example.php     consented public gallery (lib/gallery_cards.php)
admin.php                     admin panel;  lib/auth.php + lib/authpage.php for accounts
lib/bootstrap.php             config, DB, migrations, helpers;  lib/i18n.php + lang/*.php for strings
lib/seo.php, sitemap.php,     canonical/hreflang, robots headers, JSON-LD, sitemap, llms.txt, IndexNow
llms.php, indexnow.php
```

## Setup

1. Clone into a folder served by PHP (Apache with `mod_rewrite` and `mod_headers` recommended; the
   `.htaccess` keeps `config.php`, `lib/`, `lang/` and notes private).
2. Create a MySQL database and user, then import `schema.sql`. Later columns and tables are created
   automatically on the first request.
3. Copy `config.example.php` to `config.php` and fill it in: `base_url`, `db`, `stripe_secret`,
   `stripe_webhook_secret`, `ai_key`, `render_secret`, `mail_from`, `admin_emails` and the `business`
   block. Every setting is documented in the example file.
4. Optional keys: `psi_key` (Google PageSpeed, free, avoids rate limits), `unsplash_key` / `pexels_key`
   for stock photos, `microlink_key` / `screenshotone_key` for HD screenshots.
5. Stripe: add a webhook endpoint `https://your-domain/path/webhook.php` for
   `checkout.session.completed` and copy its signing secret into `stripe_webhook_secret`. Use test keys
   and card `4242 4242 4242 4242` until everything works.
6. Cron, every minute: `php /path/to/worker.php >/dev/null 2>&1`. Redesigns take several minutes, so
   the cron job is required in practice.
7. Register on the site with an address from `admin_emails` and sign in: an "Admin" link appears.

Local development works with XAMPP: put the folder under `htdocs`, set `base_url` to
`http://localhost/<folder>` and run `worker.php` from the command line.

## Redesign quality settings (optional keys in config.php)

- `design_review` – set to `false` to turn off the design review in the free scan. It is
  on by default and costs a few cents of AI usage per scan, including unpaid ones.
- `ai_model_review` – model used for the design review; defaults to `ai_model`.
- `ai_model_build` – model used for the final page build; defaults to `ai_model`.
  Set it to the strongest model for the best designs (costs more per redesign).
- `unsplash_key` – free "Access Key" from unsplash.com/developers. With it, the redesign
  can use stock photos that match the business; without it, only the site's own images
  are used. New Unsplash apps are limited to 50 requests an hour (about 5 redesigns an
  hour); apply for production access in the Unsplash dashboard to raise it.
  (`pexels_key` also works if you have a Pexels key.)
- `ai_build_tokens` – output limit for one build request; defaults to 32000. If a page is
  cut off at the limit, the worker asks the model to continue from where it stopped.

The redesign runs in two AI steps (a design brief, then the page) and sends the model
desktop screenshots of the original site taken through PageSpeed. A redesign takes
roughly five to ten minutes, so the cron job is required in practice.

## Owner page: logs and re-running a redesign

The owner tools now live in the admin panel (`admin.php`), described above. Each one shows the log of its last
redesign (the design brief, photo searches, how many photos were used, AI token usage)
and a button to generate the redesign again without paying. The button also works on
unpaid scans, which is how you produce previews for outreach.

The same page can cancel one redesign or everything queued and running, delete a
redesign, delete a whole audit, or delete all unpaid scans. Cancelling stops the result
from being saved; an AI request already in flight still finishes and is still billed.

## Prices and what each buys

- Free: the design score with all eight area scores, the top design priority, and every technical problem.
- Redesign (`price_preview_cents`, default 300 = €3): the design review (every finding and the top
  3 priorities) and full-page pictures of the redesign on
  desktop and phone, with a "Preview" mark baked in, so the page itself cannot be saved.
  The worker takes them through Google PageSpeed, which opens the redesign via a signed link
  (`render.php`) that expires after 20 minutes. If the pictures fail, the buyer sees the live
  page with the mark instead, and the log in the admin panel says so.
- Complete package (`price_full_cents`, default 700 = €7): everything in Redesign, plus design
  priorities 4 and 5, the real page without the mark, a download as one HTML file, and one free new version made with the customer's own
  instructions (written in the upgrade panel or on the report; the AI also gets the previous
  version so it keeps what the customer liked). Admins can add instructions to any rerun.
- Redesign buyers can upgrade for the difference from their report. The webhook checks
  the plan and amount of every payment. Remove the old `price_cents` line from config.php.

## Accounts and the admin panel

- Customers can register (optional) with email and password. Signed-in customers' scans are
  saved to their account automatically; any report can be saved from its page. Password reset
  works by email (`forgot.php`), so the `mail_from` mailbox must work.
- The admin panel is `admin.php`. Put your email in `admin_emails` in config.php, register on
  the site with that email, and sign in: an "Admin" link appears in the header. It has a
  dashboard (scans, sales, revenue, conversion, cost estimates, cron status), searchable
  audits with all actions and logs, and a customers list. `admin_key` is no longer used.
- Payments are recorded by the webhook from now on; earlier sales do not appear in revenue.

## Languages

The site is in Bulgarian and English (`lang/bg.php`, `lang/en.php`). Visitors get Bulgarian
if their browser asks for it, otherwise `default_lang`; the EN/BG switch in the header
remembers their choice. Each audit keeps the language it was made in: the design review,
Google's findings, the Stripe checkout and the emails all use it.

## Terms, privacy and reliability

- `terms.php` and `privacy.php` are built from the `business` details in config.php and
  show a warning until they are filled in. They are templates: have them checked.
- Buyers must tick a consent box before checkout (terms + immediate delivery).
- Paying customers get `free_retries` (default 1) free redesign retries from their report.
- A scan stuck for 10 minutes is stopped with a message; a redesign stalled for 25 minutes
  restarts; a redesign that dies three times is marked failed.
- The cron worker deletes unpaid scans after `retention_days`, and IP addresses and stored
  screenshots after 30 days.

## Safety limits

- `scans_per_ip_per_hour` (default 10) and `scans_per_day` (default 300, all visitors
  together) bound how much AI usage free scans can cause.
- The webhook only unlocks a report for a Checkout session created by this app, paid in
  full in the configured currency.
- Admin access is limited to the accounts in `admin_emails`; sign-in is rate-limited per IP and per email.
- PHP errors are logged (cPanel > Errors, or the `error_log` file), never shown to visitors.

## Test before going live

- Scan a site you own and check the free result.
- Pay with Stripe test card `4242 4242 4242 4242`, any future date, any CVC.
- Confirm the report unlocks, the redesign appears within a few minutes and the email arrives.
- Then swap in live Stripe keys and a live webhook secret.

## Before taking real payments

- Replace the draft text in `terms.php` with your own terms, privacy and refund wording.
- Decide who the seller is (you personally or a company) and how you handle VAT.
- If the host limits PHP run time below about 3 minutes, redesigns must run from cron
  (CLI has no time limit on most hosts).

## Selling with it

Run scans yourself on local businesses with dated sites, mark the row as paid in the
database (`UPDATE audits SET paid = 1, redesign_status = 'queued' WHERE token = '...'`),
and email them the preview link.

## Packs, gallery, sharing and build requests (version 6)

The database updates itself on the first visit after uploading (new columns and tables; nothing to import).

- **Any page**: the AI works out what kind of page it is (service, product, article, contact, pricing or
  homepage) and redesigns it as that kind of page, keeping its content.
- **Packs**: replaced in version 7 by credits of any amount (below). `packs.php` now forwards to `credits.php`.
- **Match the look**: when a signed-in customer redesigns another page of a site they already redesigned, they can
  pick "Match the look of…" so the new page reuses the earlier one's colours, fonts, header and footer.
- **Developer download**: complete-package buyers also get `tokens.css` (colours, fonts and spacing as CSS
  variables). New redesigns mark each section with an HTML comment.
- **Quality fixes**: redesigns use the current year in the copyright line, and Bulgarian pages switch off the
  fonts' Bulgarian-specific handwritten letter shapes.
- **Gallery** (`examples.php`, `example.php`): buyers can agree to be shown as an example, at checkout or on their
  report, and can withdraw it there. In Admin → Gallery you add a label (trade and city) and press Publish; the
  next cron run photographs the original and the redesign through PageSpeed and publishes the example. Nothing
  is public without the owner's consent (or your note that they agreed by email).
- **Sharing**: every finished report has a share link (`s.php`) that shows only the scores, with a share picture
  (`og.php`, needs PHP's GD extension) and, for design scores of 75 or more, a footer badge (`badge.php`). The
  fonts for the picture are in `fonts/` (Manrope, SIL Open Font License).
- **Build requests**: "Ask for a quote" on a finished redesign stores the request (Admin → Build requests) and
  emails it to `upsell_email`.
- **Where scans come from**: add `?src=name` to links (for example `?src=linkedin`); otherwise the referring site
  is used. Admin → Dashboard shows scans, sales and revenue per source for the last 30 days. No cookie is used.
- **Campaigns and posts** (version 19, 24 Nov 2026): a link tagged like
  `?utm_source=facebook&utm_campaign=siteaudit-2026-W48&utm_content=tip-request` is read as source, campaign and
  post (`visit_tags()` in `lib/bootstrap.php`; `utm_medium` is not kept). The three are stored on the scan
  (`audits.source`, `campaign`, `content`) and arrivals are counted per day in `campaign_views`. The visitor keeps
  the tags while moving around the site: every link to another of our own pages gets `?via=source~campaign~post`
  (`carry_source_links()`, switched on in `page_top()`), the scan forms carry them in hidden fields, and the
  switch to Bulgarian keeps them. Still no cookie and nothing stored on the visitor's device. Crawlers never get
  tagged links. A click on a `?via=` link is counted as internal, not as a new arrival.
  Admin → Search & AI discovery → "Campaigns and posts" shows visits, scans, purchases and revenue per post.
  The database upgrades itself on the first request (two columns on `audits`, one new table).

## Credits by page size and whole-site redesigns (version 7)

Again nothing to import: the database updates itself. Credits from version 6 packs are converted once, at
`credit_legacy_rate` new credits per old page credit (default 30, about what a pack page cost).

- **Top up any amount** (`credits.php`): signed-in customers choose a preset or type an amount between
  `topup_min_cents` and `topup_max_cents` (default €5 to €500). One credit is worth `credit_price_cents`
  (default 10 cents). The webhook works out the credits from the amount Stripe actually charged.
- **Price per page**: every page is priced in credits from its size (text length, number of images, Cyrillic
  text, and whether it matches another page's look). `estimate_credits()` in lib/bootstrap.php takes the highest of:
  1. the most expensive run the code allows (the longest build, both continuations and the photo retry), plus a
     typical free new version, card fees and 10%;
  2. the typical cost of both runs times `credit_markup` (default 5);
  3. the real average AI cost of the last 30 credit pages times 2.5;
  4. `credit_min_page` (default 25 credits).
  So a page never costs you more in AI than the customer paid for it, as long as `ai_prices` in config.php
  matches what Anthropic charges. **Check `ai_prices` against the Claude Console**: rule 3 corrects a wrong
  setting over time, but only after a few pages.
- **What each page really cost**: every AI call during a redesign adds its cost to the audit (`ai_usd`). Admin →
  an audit shows the real cost, the price charged and the margin; the dashboard shows the margin on all credit
  pages for the last 30 days and the credits customers hold but have not spent.
- **Whole sites** (`site.php`): a customer enters a site; `run_site.php` (called by the page in short steps, so it
  fits any hosting time limit) reads the homepage, its links and the sitemap, lists up to `site_max_pages` pages
  (default 50), and prices each one. The customer ticks pages, sees the total, and pays from their balance (or tops
  up the difference and comes back). With "one shared look" the first page (the homepage when chosen) sets the
  style and the others match it, one after another. Each page becomes its own report (without scores), and the
  customer gets one email when all are done, plus a ZIP of all pages on the site page.
- **Parallel work**: at most `max_parallel` redesigns run at once (default 3), so a 50-page order does not start
  dozens of processes. Cron every minute is recommended for whole-site orders.
- **Refunds**: a credit redesign that fails without ever producing a page gives its credits back automatically and
  returns the page to "not bought", so the customer can try again.

## Search engines and AI discovery

- **robots.txt** lives at the domain root (`public_html/robots.txt`), not in this folder: crawlers only read the root file.
  It lets search and AI-search crawlers read the public pages, keeps them out of actions and private pages, and points to the sitemap.
- **/sitemap.xml** (sitemap.php): home, the AI-redesign page, the gallery and every public example, in both languages with hreflang,
  dated from the files and the gallery. New examples appear automatically.
- **Languages**: the default language (config `default_lang`) is at the plain address, the other one adds `?lang=xx`. Every public page has
  a canonical address per language and hreflang links. The AI-redesign page has its own address per language:
  `/ai-website-redesign` and `/ai-redizain-na-sait` (see .htaccess).
- **Indexing**: only index, examples, example, the AI-redesign page, terms and privacy can be indexed; every other script sends
  `X-Robots-Tag: noindex, nofollow` (lib/seo.php, `seo_robots_header()`).
- **Structured data** (JSON-LD): Organization, WebApplication with the real prices, WebSite and FAQPage on the home page;
  BreadcrumbList and FAQPage on the AI-redesign page; BreadcrumbList on examples. No ratings or reviews.
- **Link previews**: `img/og-home-en.jpg` / `-bg.jpg` for the home and AI-redesign pages; examples get a before/after picture made on the fly
  (`example.php?s=SLUG&img=og`). Example pages have share buttons (copy, LinkedIn, Facebook, the phone's share sheet).
- **/llms.txt** (llms.php): a short Markdown summary for AI tools. Informal convention; it does not affect rankings.
- **IndexNow**: when an example goes public, its addresses are queued and sent by the next cron run (Bing, Yandex and others).
  The key is made automatically and served at `/{key}.txt`. Turn off with `'indexnow' => false`.
- **Admin → Search & AI discovery**: checks the crawler files, visits (people only, no cookies), scans, sales and revenue per channel
  (Search, AI assistants, Social, Campaigns, Other sites, Direct), the most viewed pages and the IndexNow log.
- **Verification**: `google_site_verification` and `bing_site_verification` in config.php add the ownership tags; DNS verification needs nothing.

---

© xxafthxx. All rights reserved.
