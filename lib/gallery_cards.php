<?php
declare(strict_types=1);
// The gallery card: the first screen before and after in one frame, split down the middle.
// Moving the pointer over it slides the split; the whole card links to the example.

/**
 * $c: href (example page), pic (example.php?s=SLUG, the pictures), host, label, score (design score before, or null),
 *     pages (whole site: number of pages, else 0).
 */
function gallery_card(array $c): string
{
    $host = (string)$c['host'];
    $pic = (string)$c['pic'];
    $score = $c['score'] ?? null;
    $grade = $score === null ? '' : ($score >= 75 ? 'good' : ($score >= 50 ? 'mid' : 'bad'));
    $chips = '';
    if (!empty($c['pages'])) {
        $chips .= '<span class="gchip site">' . h(t('exs.site_tag', (int)$c['pages'])) . '</span>';
    }
    if ($score !== null) {
        $chips .= '<span class="gchip ' . $grade . '">' . h(t('exs.before_score', (int)$score)) . '</span>';
    }
    $label = trim((string)($c['label'] ?? ''));
    return '<a class="gcard" draggable="false" href="' . h((string)$c['href']) . '">'
        . '<span class="gshot" data-split style="--x:50%">'
        . '<img draggable="false" class="gafter" src="' . h($pic) . '&amp;img=after-thumb" alt="' . h(t('ex.after_alt', $host)) . '" loading="lazy" width="1200" height="750"amp;img=after-thumb" alt="' . h(t('ex.after_alt', $host)) . '" loading="lazy" width="1200" height="750">'
        . '<img draggable="false" class="gbefore" src="' . h($pic) . '&amp;img=before-thumb" alt="' . h(t('ex.before_alt', $host)) . '" loading="lazy" width="1200" height="750">'
        . '<span class="gline" aria-hidden="true"></span>'
        . '<span class="gtag l">' . h(t('home.re.before')) . '</span><span class="gtag r">' . h(t('home.re.after')) . '</span>'
        . '</span>'
        . '<span class="gbody"><b class="ghost">' . h($host) . '</b>'
        . ($label !== '' ? '<span class="glabel">' . h($label) . '</span>' : '')
        . '<span class="gfoot"><span class="gchips">' . $chips . '</span><span class="ggo">' . h(t('exs.view')) . ' &rarr;</span></span>'
        . '</span></a>';
}

/**
 * The split moves only while it is dragged (mouse button held, or a finger sliding sideways). It glides to the
 * pointer instead of jumping, and stays where it is let go. A plain click or tap still opens the example; a drag
 * does not. Vertical finger movement scrolls the page as usual. Once per page.
 */
function gallery_cards_script(): string
{
    return <<<'JS'
<script>(function(){
  var reduce = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  document.querySelectorAll('[data-split]').forEach(function (el) {
    var cur = 50, target = 50, raf = 0, last = 0, down = null, dragged = false;
    function frame(t) {
      var dt = last ? Math.min(64, t - last) : 16; last = t;
      cur += (target - cur) * (1 - Math.pow(1 - 0.22, dt / 16.67));
      if (Math.abs(target - cur) < 0.05) { cur = target; }
      el.style.setProperty('--x', cur.toFixed(2) + '%');
      raf = cur === target ? 0 : requestAnimationFrame(frame);
      if (!raf) { last = 0; }
    }
    function go(e) {
      var r = el.getBoundingClientRect();
      target = Math.max(3, Math.min(97, (e.clientX - r.left) / r.width * 100));
      if (reduce) { cur = target; el.style.setProperty('--x', cur + '%'); return; }
      if (!raf) { raf = requestAnimationFrame(frame); }
    }
    el.addEventListener('pointerdown', function (e) {
      if (e.button !== 0) { return; }
      down = { x: e.clientX, y: e.clientY, id: e.pointerId }; dragged = false;
    });
    el.addEventListener('pointermove', function (e) {
      if (!down || e.pointerId !== down.id) { return; }
      if (!dragged) {
        var dx = Math.abs(e.clientX - down.x), dy = Math.abs(e.clientY - down.y);
        if (dx < 6 || dx < dy) { if (dy > 10) { down = null; } return; } // a tap, or a vertical scroll
        dragged = true; el.classList.add('dragging');
        try { el.setPointerCapture(e.pointerId); } catch (x) {}
      }
      e.preventDefault();
      go(e);
    });
    function end() { down = null; el.classList.remove('dragging'); }
    el.addEventListener('pointerup', end);
    el.addEventListener('pointercancel', end);
    // A drag must not open the example; a plain click still does.
    el.closest('a').addEventListener('click', function (e) { if (dragged) { e.preventDefault(); dragged = false; } });
    el.closest('a').addEventListener('dragstart', function (e) { e.preventDefault(); });
  });
})();</script>
JS;
}
