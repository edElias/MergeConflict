// Page behaviors. initCivicFunds(root) sets them up on everything inside root: the whole
// document on load, and again on content swapped in by live_refresh.js (DASH-06).
function initCivicFunds(root = document) {
  // Bootstrap client-side validation for forms marked .needs-validation.
  // Server-side checks in PHP remain the source of truth.
  root.querySelectorAll('form.needs-validation').forEach((form) => {
    form.addEventListener('submit', (event) => {
      if (!form.checkValidity()) {
        event.preventDefault();
        event.stopPropagation();
      }
      form.classList.add('was-validated');
    });
  });

  // Cash summary donuts: show the hovered slice's share in the center of the chart.
  // The center keeps showing the last slice hovered until another one is hovered.
  root.querySelectorAll('.cash-donut').forEach((donut) => {
    const percent = donut.querySelector('.cash-donut-percent');
    const name = donut.querySelector('.cash-donut-name');

    donut.querySelectorAll('.cash-donut-segment').forEach((segment) => {
      segment.addEventListener('mouseenter', () => {
        percent.textContent = segment.dataset.percent;
        name.textContent = segment.dataset.name;
      });
    });
  });

  // MER-29: Filter the fund summaries on the Funds page by name as the user types.
  root.querySelectorAll('[data-fund-search]').forEach((input) => {
    const rows = root.querySelectorAll('.fund-row');
    const empty = root.querySelector('[data-fund-empty]');

    input.addEventListener('input', () => {
      const query = input.value.trim().toLowerCase();
      let shown = 0;
      rows.forEach((row) => {
        const match = row.dataset.fundName.includes(query);
        row.classList.toggle('d-none', !match);
        if (match) shown += 1;
      });
      empty.classList.toggle('d-none', shown > 0);
    });
  });

  // MER-26: Upload the profile photo as soon as one is chosen.
  root.querySelectorAll('[data-photo-input]').forEach((input) => {
    input.addEventListener('change', () => {
      if (input.files.length) {
        input.closest('form').submit();
      }
    });
  });

  // MER-26: 6-digit verification code boxes — move to the next box as digits are typed,
  // go back on Backspace, and spread a pasted code across all boxes.
  root.querySelectorAll('[data-code-inputs]').forEach((group) => {
    const boxes = [...group.querySelectorAll('input')];

    const fill = (start, digits) => {
      digits.split('').forEach((digit, offset) => {
        if (boxes[start + offset]) boxes[start + offset].value = digit;
      });
      boxes[Math.min(start + digits.length, boxes.length - 1)].focus();
    };

    boxes.forEach((box, i) => {
      box.addEventListener('input', (event) => {
        // A single typed character replaces the box's digit; anything longer (autofill,
        // a pasted or typed-at-once code) is spread across the boxes from here.
        const typed = event.inputType === 'insertText' && event.data && event.data.length === 1;
        const digits = (typed ? event.data : box.value).replace(/\D/g, '');
        if (!digits) {
          // Ignore non-digits but keep the digit that was already there.
          box.value = box.value.replace(/\D/g, '').slice(0, 1);
          return;
        }
        box.value = '';
        fill(i, digits);
      });
      box.addEventListener('keydown', (event) => {
        if (event.key === 'Backspace' && !box.value && i > 0) {
          boxes[i - 1].value = '';
          boxes[i - 1].focus();
          event.preventDefault();
        }
      });
      box.addEventListener('paste', (event) => {
        const digits = (event.clipboardData.getData('text') || '').replace(/\D/g, '').slice(0, boxes.length);
        if (digits) {
          event.preventDefault();
          fill(0, digits);
        }
      });
    });
  });

  // Filter forms marked data-auto-submit apply as soon as a filter changes, so there is no
  // Apply button (Transactions, Inflows & Commitments). Dropdowns and dates submit on change;
  // text search waits until typing pauses. After the reload, the search box gets the focus
  // back with the cursor at the end, so typing can continue.
  root.querySelectorAll('form[data-auto-submit]').forEach((form) => {
    const key = 'refocus:' + location.pathname;
    let timer = null;
    const submit = (field) => {
      clearTimeout(timer);
      try {
        if (field && field.type === 'search') sessionStorage.setItem(key, field.name);
      } catch (e) { /* storage unavailable: the filter still applies */ }
      form.requestSubmit ? form.requestSubmit() : form.submit();
    };

    form.querySelectorAll('select, input[type="date"]').forEach((field) => {
      field.addEventListener('change', () => submit(field));
    });

    form.querySelectorAll('input[type="search"]').forEach((field) => {
      let last = field.value;
      field.addEventListener('input', () => {
        clearTimeout(timer);
        timer = setTimeout(() => {
          if (field.value.trim() !== last.trim()) submit(field);
        }, 500);
      });
      // The browser's clear (x) button and Enter both apply right away.
      field.addEventListener('search', () => { if (field.value !== last) submit(field); });
    });

    try {
      const name = sessionStorage.getItem(key);
      sessionStorage.removeItem(key);
      const field = name && form.querySelector(`[name="${name}"]`);
      if (field) {
        field.focus();
        field.setSelectionRange(field.value.length, field.value.length);
      }
    } catch (e) { /* nothing to restore */ }
  });

  // ML-04 / DASH-04: Forecast chart readout. Hovering over the chart (or using the left and right
  // arrow keys when it has focus) shows the values at the nearest point: the date, the balance
  // with the ML estimate, its range, and the known-only balance. The forecast is weekly, so the
  // readout snaps to the reference date or a week's end rather than inventing values in between.
  root.querySelectorAll('[data-forecast-chart]').forEach((wrap) => {
    const svg = wrap.querySelector('svg');
    const tip = wrap.querySelector('.forecast-tooltip');
    const hover = svg.querySelector('.forecast-hover');
    const guide = hover.querySelector('.forecast-hover-line');
    const dotMl = hover.querySelector('.forecast-hover-ml');
    const dotKnown = hover.querySelector('.forecast-hover-known');
    const { points, range_label: rangeLabel } = JSON.parse(wrap.dataset.forecastChart);
    const box = svg.viewBox.baseVal;
    let current = -1;

    const row = (label, value, className) => {
      const line = document.createElement('div');
      if (className) line.className = className;
      const name = document.createElement('span');
      name.className = 'text-body-secondary';
      name.textContent = label + ': ';
      line.append(name, value);
      return line;
    };

    const show = (i) => {
      current = i;
      const p = points[i];
      guide.setAttribute('x1', p.x);
      guide.setAttribute('x2', p.x);
      dotMl.setAttribute('cx', p.x);
      dotMl.setAttribute('cy', p.y_ml);
      dotKnown.setAttribute('cx', p.x);
      dotKnown.setAttribute('cy', p.y_known);
      hover.setAttribute('visibility', 'visible');

      const title = document.createElement('div');
      title.className = 'fw-semibold';
      title.textContent = p.title;
      const note = document.createElement('div');
      note.className = 'text-body-secondary mb-1';
      note.textContent = p.note;
      tip.replaceChildren(title, note, row('With ML estimate', p.ml, 'fw-semibold'));
      if (p.range) tip.append(row(rangeLabel, p.range));
      tip.append(row('Known only', p.known));

      // Place the readout beside the point, on whichever side has room. When neither side does
      // (the narrow dashboard chart), center it over the point above the chart, kept in bounds.
      tip.hidden = false;
      tip.style.maxWidth = svg.clientWidth + 'px'; // wrap rather than spill out of a narrow chart
      const scale = svg.clientWidth / box.width;
      const px = p.x * scale;
      const py = Math.min(p.y_ml, p.y_known) * scale;
      const w = tip.offsetWidth;
      const h = tip.offsetHeight;
      const gap = 14;
      let left;
      let top = py - h / 2;
      if (px + gap + w <= svg.clientWidth) {
        left = px + gap;
      } else if (px - gap - w >= 0) {
        left = px - gap - w;
      } else {
        left = Math.max(0, Math.min(svg.clientWidth - w, px - w / 2));
        top = -h - 6;
      }
      tip.style.left = left + 'px';
      tip.style.top = top + 'px';
    };

    const hide = () => {
      current = -1;
      hover.setAttribute('visibility', 'hidden');
      tip.hidden = true;
    };

    svg.addEventListener('pointermove', (event) => {
      const rect = svg.getBoundingClientRect();
      const x = (event.clientX - rect.left) / rect.width * box.width;
      let nearest = 0;
      points.forEach((p, i) => {
        if (Math.abs(p.x - x) < Math.abs(points[nearest].x - x)) nearest = i;
      });
      if (nearest !== current) show(nearest);
    });
    svg.addEventListener('pointerleave', () => { if (document.activeElement !== wrap) hide(); });

    wrap.addEventListener('focus', () => show(current < 0 ? points.length - 1 : current));
    wrap.addEventListener('blur', hide);
    wrap.addEventListener('keydown', (event) => {
      const step = { ArrowLeft: -1, ArrowRight: 1 }[event.key];
      if (step) {
        event.preventDefault();
        show(Math.max(0, Math.min(points.length - 1, current + step)));
      } else if (event.key === 'Escape') {
        hide();
      }
    });
  });
}

initCivicFunds();
