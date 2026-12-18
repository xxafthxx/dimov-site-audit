<?php
// /llms.txt: a short Markdown summary of the product for AI tools that read it (an informal convention;
// it does not affect search rankings). Prices and examples come from the live configuration and gallery.
require __DIR__ . '/lib/bootstrap.php';
ensure_schema();
lang('en');

header('Content-Type: text/markdown; charset=utf-8');
header('Cache-Control: public, max-age=3600');
header('X-Robots-Tag: noindex');

$p = fn(string $plan) => money(plan_price($plan));
$name = (string)cfg('site_name');
$ex = db()->query("SELECT url, gallery_slug FROM audits WHERE gallery = 1 AND gallery_state = 'public' AND gallery_slug IS NOT NULL
                   ORDER BY gallery_at DESC LIMIT 15")->fetchAll();

$o = "# {$name}\n\n"
    . "> {$name} is a web app that audits any public web page for free and then redesigns that same page with AI, "
    . "using the page's own text, logo and colours. It works in English and Bulgarian.\n\n"
    . "## What it does\n\n"
    . "- Free audit of one page, no sign-up: a design score out of 100 across eight areas (from an AI review of desktop and phone screenshots) "
    . "and a technical score (speed, SEO basics, accessibility and setup, from Google PageSpeed Insights and its own checks), with every technical issue explained in plain language.\n"
    . "- AI redesign of the scanned page for " . $p('preview') . " (one payment): a new design concept, viewable live on desktop and phone with a preview mark, plus the written design review and its top three priorities.\n"
    . "- Complete package for " . $p('full') . ": the redesigned page without the mark, downloadable as one HTML file with plain CSS, all five design priorities and one free new version made from the customer's own instructions. "
    . "The redesign can be upgraded to the complete package later for " . $p('upgrade') . ".\n"
    . "- Whole websites: scan a site and redesign several pages in one shared style, paid with prepaid credits priced per page by its size.\n"
    . "- Any public page works (homepage, service, product or landing page, article). The redesign is ready in about ten minutes.\n\n"
    . "## What it does not do\n\n"
    . "- It never logs in to or changes the customer's website and never publishes anything; putting a redesign live is up to the owner or their developer.\n"
    . "- A redesign is a design concept for one page, not a finished multi-page website or a CMS theme. Stock photos may be used as placeholders where a picture is missing.\n"
    . "- Users must own the site or have permission to assess it.\n\n"
    . "## How it differs from an SEO scanner\n\n"
    . "SEO scanners list technical problems. {$name} also reviews how the page looks and reads, explains what a designer would fix first, and shows the result as a working redesigned page.\n\n"
    . "## Pages\n\n"
    . "- [Free website audit (home)](" . seo_url('/', [], 'en') . "): start a scan, how it works, prices, FAQ\n"
    . "- [AI website redesign](" . seo_landing_url('en') . "): the redesign workflow, what to expect, prices, FAQ\n"
    . "- [Bulgarian home page](" . seo_url('/', [], 'bg') . ") and [AI редизайн на сайт](" . seo_landing_url('bg') . ")\n"
    . "- [Before and after examples](" . seo_url('/examples.php', [], 'en') . "): real redesigns published with the owners' consent\n"
    . "- [Terms, prices and refunds](" . seo_url('/terms.php', [], 'en') . ")\n"
    . "- [Privacy](" . seo_url('/privacy.php', [], 'en') . ")\n";
if ($ex) {
    $o .= "\n## Recent examples\n\n";
    foreach ($ex as $r) {
        $page = preg_replace('~^https?://(www\.)?~i', '', rtrim((string)$r['url'], '/'));
        $o .= '- [' . $page . '](' . seo_url('/example.php', ['s' => (string)$r['gallery_slug']], 'en') . ")\n";
    }
}
$o .= "\n## Contact\n\n- " . (string)cfg('upsell_email') . "\n";
echo $o;
