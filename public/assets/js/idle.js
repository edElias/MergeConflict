// AUTH-06 / UC-11 (MER-22): End the session after 10 minutes without mouse or keyboard activity,
// with a warning one minute before.
//
// - Activity in any open CivicFunds tab counts for all of them (shared through localStorage),
//   so a dashboard left open in another tab doesn't sign out someone who is working.
// - While the user is active, the server is told once a minute (ping.php), so its own
//   10-minute check (includes/auth.php) stays in step.
// - At 9 minutes a dialog says when the session will end, counts down, and offers
//   "Stay signed in" and "Sign out". Once it is open, only those choices close it;
//   moving the mouse doesn't.
// - At 10 minutes the browser opens logout.php?reason=idle, and the sign-in page says why.
(() => {
  const IDLE_LIMIT = 10 * 60 * 1000;
  const WARN_BEFORE = 60 * 1000;
  const PING_EVERY = 60 * 1000;
  const KEY = 'civicfunds-last-activity';

  let lastPing = Date.now();
  let warning = null; // { modal, element, count } once built
  let warned = false;
  let ending = false;

  let ownActivity = Date.now();
  const lastActivity = () => {
    let shared = 0;
    try {
      shared = Number(localStorage.getItem(KEY)) || 0;
    } catch (e) { /* storage unavailable */ }
    return Math.max(shared, ownActivity);
  };

  const ping = () => {
    lastPing = Date.now();
    return fetch('ping.php', { cache: 'no-store' }).catch(() => {});
  };

  const markActive = () => {
    if (warned || ending) return; // the warning needs an answer
    ownActivity = Date.now();
    try {
      localStorage.setItem(KEY, String(ownActivity));
    } catch (e) { /* storage unavailable: this tab still tracks itself */ }
    if (Date.now() - lastPing >= PING_EVERY) ping();
  };

  const signOut = (reason) => {
    if (ending) return;
    ending = true;
    window.location.href = 'logout.php' + (reason ? '?reason=' + reason : '');
  };

  const buildWarning = () => {
    const element = document.createElement('div');
    element.className = 'modal fade';
    element.id = 'idle-warning';
    element.tabIndex = -1;
    element.setAttribute('aria-labelledby', 'idle-warning-title');
    element.setAttribute('aria-describedby', 'idle-warning-text');
    element.innerHTML = `
      <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
          <div class="modal-header">
            <h2 class="modal-title h5" id="idle-warning-title">
              <i class="bi bi-clock-history me-2" aria-hidden="true"></i>Still there?
            </h2>
          </div>
          <div class="modal-body">
            <p class="mb-0" id="idle-warning-text">
              You haven't been active for 9 minutes. For security, you'll be signed out in
              <strong><span data-idle-count>60</span> seconds</strong>.
            </p>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" data-idle-signout>Sign out</button>
            <button type="button" class="btn btn-primary" data-idle-stay>Stay signed in</button>
          </div>
        </div>
      </div>`;
    document.body.append(element);
    element.querySelector('[data-idle-stay]').addEventListener('click', stay);
    element.querySelector('[data-idle-signout]').addEventListener('click', () => signOut());
    const modal = window.bootstrap
      ? new bootstrap.Modal(element, { backdrop: 'static', keyboard: false })
      : null;
    return { modal, element, count: element.querySelector('[data-idle-count]') };
  };

  const showWarning = () => {
    warned = true;
    warning ??= buildWarning();
    if (warning.modal) {
      warning.modal.show();
    } else {
      warning.element.classList.add('show', 'd-block'); // Bootstrap's JS isn't loaded
    }
    warning.element.addEventListener('shown.bs.modal',
      () => warning.element.querySelector('[data-idle-stay]').focus(), { once: true });
  };

  const hideWarning = () => {
    warned = false;
    if (!warning) return;
    if (warning.modal) {
      warning.modal.hide();
    } else {
      warning.element.classList.remove('show', 'd-block');
    }
  };

  // "Stay signed in": counts as activity here and in every tab, and tells the server now
  // (its clock is about 9 minutes old by this point).
  function stay() {
    hideWarning();
    markActive();
    ping();
  }

  const tick = () => {
    if (ending) return;
    const idle = Date.now() - lastActivity();
    if (idle >= IDLE_LIMIT) {
      signOut('idle');
    } else if (idle >= IDLE_LIMIT - WARN_BEFORE) {
      if (!warned) showWarning();
      warning.count.textContent = String(Math.max(1, Math.ceil((IDLE_LIMIT - idle) / 1000)));
    } else if (warned) {
      hideWarning(); // "Stay signed in" was chosen in another tab
    }
  };

  ['mousemove', 'mousedown', 'keydown', 'scroll', 'touchstart'].forEach((type) =>
    document.addEventListener(type, markActive, { passive: true }));
  markActive();
  setInterval(tick, 1000);
})();
