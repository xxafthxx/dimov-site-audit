// Before/after sliders. The range input sits on top of the pictures; its value moves the divider.
// In a scrolling slider (data-scroll) both whole pages scroll together inside the frame. They have different
// lengths, so each moves in proportion: the tops line up at the start and the ends at the end.
(() => {
  document.querySelectorAll('[data-compare]').forEach((box) => {
    const range = box.querySelector('input[type=range]');
    const set = () => box.style.setProperty('--pos', range.value + '%');
    range.addEventListener('input', set); set();
  });
  document.querySelectorAll('[data-scroll]').forEach((box) => {
    const sc = box.querySelector('.bascroll'), spacer = box.querySelector('.baspacer');
    const imgs = [...box.querySelectorAll('.bastage img')], bar = box.querySelector('.baprogress i');
    const tall = (img) => img.naturalWidth ? img.naturalHeight * box.clientWidth / img.naturalWidth : 0;
    const move = () => {
      const max = sc.scrollHeight - sc.clientHeight, f = max > 0 ? sc.scrollTop / max : 0;
      imgs.forEach((img) => { img.style.transform = 'translateY(' + (-f * Math.max(0, tall(img) - box.clientHeight)) + 'px)'; });
      if (bar) bar.style.height = (f * 100) + '%';
      if (sc.scrollTop > 10) box.classList.add('scrolled');
    };
    const layout = () => {
      const longest = Math.max(...imgs.map(tall), box.clientHeight);
      spacer.style.height = Math.max(0, longest - box.clientHeight) + 'px';
      box.classList.toggle('noscroll', longest - box.clientHeight < 40);
      move();
    };
    sc.addEventListener('scroll', () => requestAnimationFrame(move), {passive: true});
    imgs.forEach((img) => img.addEventListener('load', layout));
    new ResizeObserver(layout).observe(box);
    layout();
  });
})();
