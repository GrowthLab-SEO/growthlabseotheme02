if (!window.loadSplide) {
  window.loadSplide = (callback) => {
    if (typeof Splide !== "undefined") return callback();
    // Queue the callback; it runs once Splide is available (also after a retry)
    window.__splideCallbacks = window.__splideCallbacks || [];
    window.__splideCallbacks.push(callback);
    if (window.__splideLoading) return;
    window.__splideLoading = true;
    // On failure reset the loading flag (keeping the queued callbacks) so a later call can retry
    const fail = (message) => {
      console.error(message);
      window.__splideLoading = false;
    };
    if (!window.splideData || !window.splideData.url) {
      fail("Splide data not available");
      return;
    }
    const script = document.createElement("script");
    script.src = splideData.url;
    script.onload = () => {
      const checkSplide = (attempts = 0) => {
        if (typeof Splide !== "undefined") {
          window.__splideCallbacks.forEach((fn) => fn());
          window.__splideCallbacks = [];
          return;
        }
        if (attempts < 10) {
          // Retry up to 10 times
          setTimeout(() => checkSplide(attempts + 1), 100); // Check every 100ms
        } else {
          fail("Splide failed to load after retries");
        }
      };
      checkSplide();
    };
    script.onerror = () => {
      script.remove();
      fail("Failed to load Splide script");
    };
    document.head.appendChild(script);
  };
}

(() => {
  const logosCarousels = document.querySelectorAll(
    ".logos-carousel__carousel .splide",
  );
  if (!logosCarousels.length) return;

  const initCarousel = (splideElement) => {
    const inSidebar = !!splideElement.closest(".sidebar");

    // "Items Per Slide" (data-per-page, 1-8): items from the ldpi breakpoint up, and the most shown on smaller
    // screens. Without it, the carousel keeps its default counts. Sidebars keep their own counts, capped by it.
    const perPageField = parseInt(splideElement.dataset.perPage, 10) || 0;
    const cap = (n) => (perPageField ? Math.min(n, perPageField) : n);
    const desktop = (n) => (inSidebar ? cap(n) : perPageField || n);

    loadSplide(() => {
      new Splide(splideElement, {
        type: "loop",
        perPage: cap(1),
        perMove: 1,
        arrows: false,
        pagination: true,
        mediaQuery: "min",
        breakpoints: {
          [window.themeBreakpoints?.tablet ?? 768]: {
            perPage: cap(inSidebar ? 2 : 3),
          },
          [window.themeBreakpoints?.ldpi ?? 1024]: {
            perPage: desktop(inSidebar ? 3 : 6),
            pagination: false,
          },
        },
      }).mount();
    });
  };

  const observer = new IntersectionObserver(
    (entries, obs) => {
      entries.forEach((entry) => {
        if (!entry.isIntersecting) return;
        initCarousel(entry.target);
        obs.unobserve(entry.target);
      });
    },
    { rootMargin: "200px 0px" },
  );

  logosCarousels.forEach((carousel) => observer.observe(carousel));
})();
