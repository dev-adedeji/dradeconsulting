(() => {
  const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
  if (motion.matches || !('IntersectionObserver' in window)) return;

  const targets = document.querySelectorAll(
    '.expertise-card, .page-head, .sec-head, .space-card, .firm-intro, .compound-tour, .contact-split, .resource-links, .info-card'
  );
  const observer = new IntersectionObserver(entries => {
    entries.forEach(entry => {
      entry.target.classList.toggle('motion-visible', entry.isIntersecting);
    });
  }, { threshold: 0.08, rootMargin: '0px 0px -24px 0px' });

  targets.forEach(element => {
    element.classList.add('motion-ready');
    observer.observe(element);
  });
  motion.addEventListener('change', event => {
    if (!event.matches) return;
    observer.disconnect();
    targets.forEach(element => element.classList.remove('motion-ready'));
  });
})();
