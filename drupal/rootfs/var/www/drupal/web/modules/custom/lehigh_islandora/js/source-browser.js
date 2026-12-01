(function (Drupal, once) {
  let pending;
  const pageNavigation = new WeakMap();
  function setLoading(browser, loading) {
    browser.setAttribute('aria-busy', String(loading));
    [...browser.children].forEach((element) => {
      if (!element.matches('[data-source-browser-status], .source-browser__loading')) element.inert = loading;
    });
  }
  // Responses stay in this document and are discarded on source/issue/page
  // changes. These are normal same-origin GETs, warming Drupal's HTML cache.
  const tabResponses = new Map();
  let background;
  async function fetchHtml(url, signal) {
    const response = await fetch(url, { signal });
    if (!response.ok) throw new Error('Unable to load browser');
    return response.text();
  }
  function prefetchTabs(browser) {
    const source = browser.dataset.sourceId;
    const issue = browser.querySelector('[data-source-browser-issue]')?.value || '';
    const page = browser.querySelector('.source-browser__toolbar input[name="page"]')?.value || '';
    const query = browser.querySelector('.source-browser__toolbar input[name="q"]')?.value || '';
    const searchScope = browser.querySelector('.source-browser__toolbar select[name="scope"]')?.value || 'source';
    const scope = JSON.stringify([source, issue, page, query, searchScope]);
    if (!background || background.scope !== scope) {
      if (background) background.controller.abort();
      background = { scope, controller: new AbortController() };
      tabResponses.clear();
    }
    const controller = background.controller;
    const urls = [...browser.querySelectorAll('.source-browser__tabs a:not([aria-current="page"])')]
      .filter((link) => ['index', 'transcription', 'about'].includes(new URL(link.href).searchParams.get('tab')))
      .map((link) => link.href);
    const load = async () => {
      for (const url of urls) {
        if (controller.signal.aborted || !browser.isConnected) return;
        let cached = tabResponses.get(url);
        if (!cached || cached.expires <= Date.now()) {
          cached = {
            expires: Date.now() + 30000,
            promise: fetchHtml(url, controller.signal).catch(() => null),
          };
          tabResponses.set(url, cached);
        }
        // One background request at a time; errors leave normal links working.
        await cached.promise;
      }
    };
    if (window.requestIdleCallback) window.requestIdleCallback(load, { timeout: 1500 });
    else setTimeout(load, 150);
  }
  async function navigate(browser, url, push = true) {
    const target = new URL(url, window.location.href);
    const scope = JSON.stringify(['source', 'issue', 'page', 'q', 'scope'].map((key) => target.searchParams.get(key) || (key === 'scope' ? 'source' : '')));
    if (background && background.scope !== scope) {
      background.controller.abort();
      background = null;
      tabResponses.clear();
    }
    if (pending) pending.abort();
    const controller = new AbortController();
    pending = controller;
    setLoading(browser, true);
    browser.querySelector('[data-source-browser-status]').textContent = Drupal.t('Loading…');
    try {
      const cached = tabResponses.get(new URL(url, window.location.href).href);
      let html = cached && cached.expires > Date.now() ? await cached.promise : null;
      if (controller.signal.aborted) return;
      if (!html) html = await fetchHtml(url, controller.signal);
      if (controller.signal.aborted) return;
      const documentNext = new DOMParser().parseFromString(html, 'text/html');
      const next = documentNext.querySelector('[data-source-browser]');
      if (!next) throw new Error('Missing browser');
      // Use the complete server-rendered state so metadata and viewer stay aligned.
      const settingsScript = documentNext.querySelector('script[data-drupal-selector="drupal-settings-json"]');
      const settings = settingsScript ? JSON.parse(settingsScript.textContent) : window.drupalSettings;
      if (next.querySelector('[id^="mirador-"]') && typeof Mirador === 'undefined') {
        window.location.assign(url);
        return;
      }
      settings.mirador = settings.mirador || { viewers: {} };
      if (window.drupalSettings.mirador) {
        const instances = Drupal.IslandoraMirador && Drupal.IslandoraMirador.instances;
        Object.entries(instances || {}).forEach(([selector, viewer]) => {
          if (browser.querySelector(selector) && typeof viewer.unmount === 'function') viewer.unmount();
        });
        Drupal.detachBehaviors(browser, window.drupalSettings, 'unload');
      }
      Object.assign(window.drupalSettings, settings);
      next.classList.add('source-browser--updated');
      browser.replaceWith(next);
      // Mirador can autofocus after mounting. Protect the restored heading until
      // the reader interacts, then allow normal focus behavior immediately.
      const heading = next.querySelector('[data-source-browser-focus]') || next.querySelector('h2');
      if (heading) heading.tabIndex = -1;
      let restoreFocus = Boolean(heading);
      const stopRestoring = () => { restoreFocus = false; };
      next.addEventListener('pointerdown', stopRestoring, { once: true });
      next.addEventListener('keydown', stopRestoring, { once: true });
      next.addEventListener('focusin', (event) => {
        if (restoreFocus && event.target.closest('.source-browser__viewer')) {
          heading.focus({ preventScroll: true });
          heading.scrollIntoView({ block: 'start' });
        }
      });
      setTimeout(stopRestoring, 2000);
      if (push) window.history.pushState({}, '', url);
      Drupal.attachBehaviors(next, settings);
      next.querySelector('[data-source-browser-status]').textContent = Drupal.t('Browser updated.');
      if (heading) {
        heading.tabIndex = -1;
        requestAnimationFrame(() => {
          heading.focus({ preventScroll: true });
          heading.scrollIntoView({ block: 'start' });
        });
      }
    } catch (error) {
      if (error.name === 'AbortError') return;
      setLoading(browser, false);
      browser.querySelector('[data-source-browser-status]').textContent = Drupal.t('Unable to update the browser. Please retry or reload the page.');
    } finally {
      if (pending === controller) pending = null;
    }
  }
  Drupal.behaviors.lehighSourceBrowser = {
    attach(context) {
      const browsers = [...context.querySelectorAll('[data-source-browser]')];
      if (context.matches && context.matches('[data-source-browser]')) browsers.unshift(context);
      once('lehigh-source-browser', browsers).forEach((browser) => {
        browser.querySelector('[data-source-browser-navigation]').open = window.matchMedia('(min-width: 768px)').matches;
        const form = browser.querySelector('form');
        form.addEventListener('submit', (event) => {
          event.preventDefault();
          const url = new URL(form.action, window.location.href);
          url.search = new URLSearchParams(new FormData(form)).toString();
          navigate(browser, url.href);
        });
        browser.querySelector('[data-source-browser-source]').addEventListener('change', (event) => {
          const url = new URL(form.action, window.location.href);
          url.search = new URLSearchParams({ source: event.target.value }).toString();
          navigate(browser, url.href);
        });
        browser.querySelector('[data-source-browser-issue]').addEventListener('change', (event) => {
          const option = event.target.selectedOptions[0];
          if (option) navigate(browser, option.dataset.url);
        });
        const pageSelect = browser.querySelector('[data-source-browser-page]');
        let currentUrl = new URL(window.location.href);
        let changingCanvas = false;
        const initialPage = pageSelect && pageSelect.value;
        const syncPage = (option, historyMode) => {
          pageSelect.value = option.value;
          const url = new URL(window.location.href);
          url.searchParams.set('page', option.value);
          if (historyMode === 'push' && url.href !== window.location.href) window.history.pushState({}, '', url);
          if (historyMode === 'replace') window.history.replaceState({}, '', url);
          currentUrl = new URL(window.location.href);
          const toolbarPage = browser.querySelector('.source-browser__toolbar input[name="page"]');
          if (toolbarPage) toolbarPage.value = option.value;
          browser.querySelectorAll('.source-browser__tabs [data-source-browser-link]').forEach((link) => {
            const target = new URL(link.href, window.location.href);
            target.searchParams.set('page', option.value);
            link.href = target.href;
          });
          [['[data-page-previous]', -1], ['[data-page-next]', 1]].forEach(([selector, direction]) => {
            const link = browser.querySelector(selector);
            const neighbor = pageSelect.options[pageSelect.selectedIndex + direction];
            if (link) {
              link.hidden = !neighbor;
              link.href = neighbor ? neighbor.dataset.url : '#';
            }
          });
          browser.querySelectorAll('[data-page-id]').forEach((row) => {
            if (row.dataset.pageId === option.value) row.setAttribute('aria-current', 'page');
            else row.removeAttribute('aria-current');
          });
        };
        const selectCanvas = (option, historyMode = 'push') => {
          const tab = browser.querySelector('[data-source-browser-page-form] input[name="tab"]');
          const instances = Drupal.IslandoraMirador && Drupal.IslandoraMirador.instances;
          const entry = Object.entries(instances || {}).find(([selector]) => browser.querySelector(selector));
          if (!option || !option.dataset.canvas || !tab || tab.value !== 'pages' || !entry || typeof Mirador === 'undefined') return false;
          if (!browser.querySelector(`[data-page-id="${option.value}"]`)) return false;
          const store = entry[1].store;
          const windowId = Object.keys(store.getState().windows || {})[0];
          if (!windowId) return false;
          changingCanvas = true;
          try {
            store.dispatch(Mirador.actions.setCanvas(windowId, option.dataset.canvas));
          } finally {
            changingCanvas = false;
          }
          syncPage(option, historyMode);
          prefetchTabs(browser);
          return true;
        };
        if (pageSelect) {
          pageNavigation.set(browser, (target) => {
            const previous = new URL(currentUrl);
            const next = new URL(target);
            previous.searchParams.delete('page');
            next.searchParams.delete('page');
            if (previous.href !== next.href) return false;
            const id = new URL(target).searchParams.get('page') || initialPage;
            const option = [...pageSelect.options].find((item) => item.value === id);
            return selectCanvas(option, 'none');
          });
          pageSelect.addEventListener('change', () => {
            const option = pageSelect.selectedOptions[0];
            if (!selectCanvas(option)) navigate(browser, option.dataset.url);
          });
        }
        // Legacy page positions are one-based manifest positions, not node IDs.
        const legacyUrl = new URL(window.location.href);
        const hashPage = legacyUrl.hash.match(/(?:^#|\/)page\/(\d+)(?:\/|$)/);
        const position = Number(hashPage ? hashPage[1] : legacyUrl.searchParams.get('pageNumber'));
        const legacyOption = position > 0 && pageSelect && [...pageSelect.options].find((option) => Number(option.dataset.pageNumber) === position);
        if (legacyOption && legacyOption.value !== pageSelect.value) {
          const target = new URL(legacyOption.dataset.url, window.location.href);
          target.hash = legacyUrl.hash;
          target.searchParams.delete('pageNumber');
          navigate(browser, target.href, false);
          window.history.replaceState({}, '', target.href);
          return;
        }
        const zoom = legacyUrl.hash.match(/(?:^#|\/)(cdmzoom:\d+\/\d+\/\d+)(?:\/|$)/);
        if (zoom) {
          let attempts = 0;
          const timer = setInterval(() => {
            if (!browser.isConnected || ++attempts > 200) { clearInterval(timer); return; }
            const instances = Drupal.IslandoraMirador && Drupal.IslandoraMirador.instances;
            const entry = Object.entries(instances || {}).find(([selector]) => browser.querySelector(selector));
            if (!entry) return;
            const state = entry[1].store.getState();
            const windowId = Object.keys(state.windows || {})[0];
            const selected = pageSelect && pageSelect.selectedOptions[0];
            if (!windowId || !selected || state.windows[windowId].canvasId !== selected.dataset.canvas) return;
            if (Drupal.behaviors.lehighNode.applyCdmzoom(entry[1], windowId, zoom[1], true)) clearInterval(timer);
          }, 100);
        }
        // Keep browser links and URL aligned with Mirador's current canvas.
        if (pageSelect && browser.querySelector('.source-browser__viewer [id^="mirador-"]')) {
          let attempts = 0;
          const timer = setInterval(() => {
            if (!browser.isConnected || ++attempts > 100) { clearInterval(timer); return; }
            const instances = Drupal.IslandoraMirador && Drupal.IslandoraMirador.instances;
            const entry = Object.entries(instances || {}).find(([selector]) => browser.querySelector(selector));
            if (!entry) return;
            clearInterval(timer);
            const store = entry[1].store;
            const initialWindows = Object.values(store.getState().windows || {});
            let lastCanvas = initialWindows[0] && initialWindows[0].canvasId;
            const unsubscribe = store.subscribe(() => {
              if (!browser.isConnected) { unsubscribe(); return; }
              const windows = Object.values(store.getState().windows || {});
              const canvas = windows[0] && windows[0].canvasId;
              if (!canvas || canvas === lastCanvas) return;
              // The first canvas is initialization, not a reader navigation.
              const initialCanvas = !lastCanvas;
              lastCanvas = canvas;
              if (initialCanvas || pending || changingCanvas) return;
              const option = [...pageSelect.options].find((item) => item.dataset.canvas && item.dataset.canvas === canvas);
              if (!option || option.value === pageSelect.value) return;
              if (!browser.querySelector(`[data-page-id="${option.value}"]`)) {
                navigate(browser, option.dataset.url);
                return;
              }
              syncPage(option, 'replace');
              prefetchTabs(browser);
            });
          }, 50);
        }
        const pageForm = browser.querySelector('[data-source-browser-page-form]');
        if (pageForm) pageForm.addEventListener('submit', (event) => {
          event.preventDefault();
          const url = new URL(form.action, window.location.href);
          url.search = new URLSearchParams(new FormData(pageForm)).toString();
          if (!selectCanvas(pageSelect && pageSelect.selectedOptions[0])) navigate(browser, url.href);
        });
        browser.querySelectorAll('[data-source-browser-link]').forEach((link) => {
          link.addEventListener('click', (event) => {
            if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0) return;
            event.preventDefault();
            const target = new URL(link.href, window.location.href);
            const isPageLink = link.matches('[data-page-previous], [data-page-next]') || link.closest('[data-page-id]');
            const option = pageSelect && [...pageSelect.options].find((item) => item.value === target.searchParams.get('page'));
            if (!(isPageLink && target.searchParams.get('tab') === 'pages' && selectCanvas(option))) navigate(browser, link.href);
          });
        });
        prefetchTabs(browser);
      });
      once('lehigh-source-browser-history', 'html', context).forEach(() => {
        window.matchMedia('(min-width: 768px)').addEventListener('change', (event) => {
          const navigation = document.querySelector('[data-source-browser-navigation]');
          if (navigation) navigation.open = event.matches;
        });
        window.addEventListener('popstate', () => {
          const browser = document.querySelector('[data-source-browser]');
          if (browser && !(pageNavigation.get(browser) && pageNavigation.get(browser)(window.location.href))) navigate(browser, window.location.href, false);
        });
      });
    },
  };
})(Drupal, once);
