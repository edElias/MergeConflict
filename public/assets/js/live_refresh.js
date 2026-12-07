// DASH-06 (MER-73): Keep open pages current without a manual browser refresh.
//
// Each signed-in page's <main> carries the data version it was drawn with (includes/nav.php).
// Pages marked data-live-refresh check data_version.php every 20 seconds while visible, when
// the tab becomes visible again, and as soon as another tab shows a newer version (a tab that
// just posted a transaction, ran an import, or saved a planning record announces its version
// when its next page loads). When the version differs, the page fetches itself again and swaps
// in the new <main>, so every figure on it comes from the same new read. Nothing is swapped
// while the user is typing in or using something on the page; it waits until they stop. A check
// or redraw that fails is reported on the page with a Retry button, and the old figures stay.
(() => {
  const main = document.querySelector('main.app-main[data-version]');
  if (!main) return;

  const CHECK_EVERY = 20 * 1000;
  const channel = 'BroadcastChannel' in window ? new BroadcastChannel('civicfunds-data') : null;
  const live = main.hasAttribute('data-live-refresh');
  let version = main.dataset.version;
  let checking = false;
  let pending = false;
  let stopped = false;
  let drawnAt = new Date();

  // Tell the other open tabs which data this page was drawn with.
  channel?.postMessage({ version });
  if (!live) return;

  const time = (d) => d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });

  // A small notice at the top of <main>: "updated" (fades) or "failed" (stays, with Retry).
  const notice = document.createElement('div');
  notice.className = 'live-refresh-notice';
  notice.setAttribute('role', 'status');
  notice.setAttribute('aria-live', 'polite');
  const say = (kind, text) => {
    notice.replaceChildren();
    notice.hidden = !kind;
    if (!kind) {
      notice.className = 'live-refresh-notice'; // d-flex would override [hidden] and leave an empty bar
      return;
    }
    notice.className = 'live-refresh-notice alert py-2 px-3 small d-flex align-items-center gap-2 '
      + (kind === 'failed' ? 'alert-warning' : 'alert-success');
    const icon = document.createElement('i');
    icon.className = 'bi ' + (kind === 'failed' ? 'bi-exclamation-triangle' : 'bi-arrow-repeat');
    icon.setAttribute('aria-hidden', 'true');
    const message = document.createElement('span');
    message.className = 'me-auto';
    message.textContent = text;
    notice.append(icon, message);
    if (kind === 'failed') {
      const retry = document.createElement('button');
      retry.type = 'button';
      retry.className = 'btn btn-sm btn-outline-secondary py-0';
      retry.textContent = 'Retry';
      retry.addEventListener('click', () => check(true));
      notice.append(retry);
    }
  };
  let fade = null;
  const place = () => { if (notice.parentNode !== main) main.prepend(notice); };

  // Someone is working on the page: typing, a focused control, or an open menu or dialog.
  const busy = () => {
    const active = document.activeElement;
    return (active && main.contains(active) && active.matches('input, select, textarea, [contenteditable]'))
      || document.querySelector('.dropdown-menu.show, .modal.show, .offcanvas.show') !== null;
  };

  const failed = (what) => {
    place();
    say('failed', `${what} Showing figures from ${time(drawnAt)}.`);
  };

  // Fetch this page again and swap in its <main>.
  const redraw = async () => {
    if (busy()) {
      pending = true; // try again when the user is done
      return;
    }
    pending = false;
    let response;
    try {
      response = await fetch(location.href, { headers: { 'X-Live-Refresh': '1' }, cache: 'no-store' });
    } catch (e) {
      failed('This page could not be updated with the latest changes.');
      return;
    }
    if (response.redirected && /login\.php|logout\.php/.test(response.url)) {
      stopped = true; // signed out; idle.js and the next click take care of it
      return;
    }
    const page = response.ok ? new DOMParser().parseFromString(await response.text(), 'text/html') : null;
    const fresh = page?.querySelector('main.app-main[data-version]');
    if (!fresh) {
      failed('This page could not be updated with the latest changes.');
      return;
    }
    if (busy()) {
      pending = true;
      return;
    }
    const scroll = [window.scrollX, window.scrollY];
    main.replaceChildren(...fresh.childNodes);
    // Parts of the page outside <main> that show data too (the sidebar's alert count).
    document.querySelectorAll('[data-live-part][id]').forEach((part) => {
      const next = page.getElementById(part.id);
      if (next) part.replaceChildren(...next.childNodes);
    });
    version = main.dataset.version = fresh.dataset.version;
    drawnAt = new Date();
    window.initCivicFunds?.(main);
    window.scrollTo(...scroll);
    place();
    say('updated', `Updated with the latest changes at ${time(drawnAt)}.`);
    clearTimeout(fade);
    fade = setTimeout(() => say(null), 6000);
  };

  // Ask the server for the current version; redraw if it changed. A retry always redraws.
  const check = async (force = false) => {
    if (checking || stopped || (document.hidden && !force)) return;
    checking = true;
    try {
      const response = await fetch('data_version.php', { cache: 'no-store' });
      if (response.status === 401) {
        stopped = true;
        return;
      }
      const data = await response.json();
      if (!response.ok || !data.version) {
        failed('Could not check for the latest changes.');
        return;
      }
      if (force || data.version !== version) {
        await redraw();
      } else if (!notice.hidden && notice.classList.contains('alert-warning')) {
        say(null); // the connection is back and nothing changed
      }
    } catch (e) {
      failed('Could not check for the latest changes.');
    } finally {
      checking = false;
    }
  };

  setInterval(check, CHECK_EVERY);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) check(); });
  channel?.addEventListener('message', (event) => {
    if (event.data?.version && event.data.version !== version) check();
  });
  // A redraw that waited for the user runs once they leave the field or close the menu.
  document.addEventListener('focusout', () => setTimeout(() => { if (pending) redraw(); }, 300));
  document.addEventListener('hidden.bs.dropdown', () => { if (pending) redraw(); });
})();
