(function () {
    'use strict';
    var csrfMeta = document.querySelector('meta[name="csrf"]');
    var csrf = csrfMeta ? csrfMeta.content : '';

    function fmt(n, cur, dec) {
        if (!isFinite(n)) n = 0;
        return (cur || '') + n.toLocaleString('en-IN', { minimumFractionDigits: dec || 0, maximumFractionDigits: dec || 0 });
    }

    /* Mobile sidebar */
    var menuBtn = document.getElementById('menu-btn');
    if (menuBtn) {
        menuBtn.addEventListener('click', function () {
            document.getElementById('sidebar').classList.toggle('open');
        });
    }

    /* Confirm before destructive forms */
    document.addEventListener('submit', function (ev) {
        var msg = ev.target.getAttribute && ev.target.getAttribute('data-confirm');
        if (msg && !window.confirm(msg)) { ev.preventDefault(); return; }
        /* AI requests take a while: show progress and prevent double submits */
        var busy = ev.target.getAttribute && ev.target.getAttribute('data-busy');
        if (busy && !ev.defaultPrevented) {
            if (ev.target.dataset.sent) { ev.preventDefault(); return; }
            ev.target.dataset.sent = '1';
            var btns = ev.target.querySelectorAll('button[type=submit]');
            for (var i = 0; i < btns.length; i++) { btns[i].disabled = true; btns[i].classList.add('is-busy'); }
            var note = document.createElement('div');
            note.className = 'ai-busy';
            note.textContent = busy;
            ev.target.appendChild(note);
        }
    });

    /* "/" jumps to the search box (unless typing in a field) */
    document.addEventListener('keydown', function (ev) {
        if (ev.key !== '/' || ev.ctrlKey || ev.metaKey || ev.altKey) return;
        var tag = (ev.target.tagName || '').toLowerCase();
        if (tag === 'input' || tag === 'textarea' || tag === 'select' || ev.target.isContentEditable) return;
        var box = document.getElementById('help-search') || document.getElementById('global-search');
        if (box) { ev.preventDefault(); box.focus(); box.select(); }
    });

    /* Help & guide: open the topic a link points to, and filter topics as you type */
    var helpSearch = document.getElementById('help-search');
    function openTopic(hash) {
        var el = hash && hash.length > 1 ? document.getElementById(hash.slice(1)) : null;
        if (el && el.tagName === 'DETAILS') { el.open = true; el.scrollIntoView({ block: 'start' }); }
    }
    if (helpSearch) {
        openTopic(window.location.hash);
        window.addEventListener('hashchange', function () { openTopic(window.location.hash); });
        document.addEventListener('click', function (ev) {
            var a = ev.target.closest ? ev.target.closest('.help-toc a') : null;
            if (a) openTopic(a.getAttribute('href'));
        });
        window.addEventListener('beforeprint', function () {
            var all = document.querySelectorAll('details.help-topic');
            for (var k = 0; k < all.length; k++) all[k].open = true;
        });
        var items = document.querySelectorAll('.help-item');
        var none = document.getElementById('help-none');
        helpSearch.addEventListener('input', function () {
            var words = helpSearch.value.toLowerCase().split(/\s+/).filter(Boolean);
            var shown = 0;
            for (var i = 0; i < items.length; i++) {
                var text = items[i].textContent.toLowerCase();
                var hit = words.every(function (w) { return text.indexOf(w) !== -1; });
                items[i].style.display = hit ? '' : 'none';
                if (items[i].tagName === 'DETAILS') items[i].open = words.length > 0 && hit;
                if (hit) shown++;
            }
            var heads = document.querySelectorAll('.section-title');
            for (var j = 0; j < heads.length; j++) heads[j].style.display = words.length ? 'none' : '';
            if (none) none.style.display = shown ? 'none' : 'block';
        });
    }

    /* AI assistant: example questions fill the question box; Ctrl+Enter sends */
    document.addEventListener('click', function (ev) {
        var chip = ev.target.closest ? ev.target.closest('[data-fill]') : null;
        if (!chip) return;
        var box = document.querySelector(chip.getAttribute('data-fill'));
        if (box && !box.disabled) { box.value = chip.textContent; box.focus(); }
    });
    var aiBox = document.getElementById('ai-question');
    if (aiBox) {
        aiBox.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter' && (ev.ctrlKey || ev.metaKey) && aiBox.form) {
                ev.preventDefault();
                if (aiBox.form.requestSubmit) aiBox.form.requestSubmit(); else aiBox.form.submit();
            }
        });
        var last = document.getElementById('last');
        if (last) last.scrollIntoView({ block: 'start' });
        else if (!aiBox.disabled && aiBox.value === '') aiBox.focus();
    }

    /* Dropdowns that apply immediately (no inline handlers: the Content-Security-Policy forbids them) */
    document.addEventListener('change', function (ev) {
        if (ev.target.classList && ev.target.classList.contains('autosubmit') && ev.target.form) ev.target.form.submit();
    });
    document.addEventListener('click', function (ev) {
        var t = ev.target.closest ? ev.target.closest('[data-print],[data-copy],[data-restore]') : null;
        if (!t) return;
        if (t.hasAttribute('data-print')) {
            window.print();
        } else if (t.hasAttribute('data-copy')) {
            var src = document.getElementById(t.getAttribute('data-copy'));
            var text = src ? (src.value !== undefined ? src.value : src.textContent) : '';
            var done = function () { var old = t.textContent; t.textContent = 'Copied'; setTimeout(function () { t.textContent = old; }, 1500); };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(done);
            } else {
                var ta = document.createElement('textarea');
                ta.value = text;
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                ta.remove();
                done();
            }
        } else if (t.hasAttribute('data-restore')) {
            var sel = document.getElementById('r_file');
            if (sel) {
                sel.value = t.getAttribute('data-restore');
                document.getElementById('restore-form').scrollIntoView({ behavior: 'smooth' });
                document.getElementById('r_confirm').focus();
            }
        }
    });

    /* Auto-hide success messages */
    document.querySelectorAll('.alert-success').forEach(function (el) {
        setTimeout(function () { el.classList.add('fade'); }, 4000);
    });

    /* ---------- Type-to-search for linked records (large tables) ---------- */
    document.querySelectorAll('.fk-search').forEach(function (box) {
        var hidden = box.querySelector('input[type=hidden]');
        var input = box.querySelector('.fk-input');
        var list = box.querySelector('.fk-results');
        var timer = null, seq = 0;
        var choose = function (id, label) {
            hidden.value = id;
            input.value = label;
            list.hidden = true;
            if (box.classList.contains('fk-autosubmit') && box.closest('form')) box.closest('form').submit();
        };
        var search = function () {
            var my = ++seq;
            fetch('index.php?p=do&a=lookup&m=' + encodeURIComponent(box.getAttribute('data-module')) + '&q=' + encodeURIComponent(input.value), { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (items) {
                    if (my !== seq) return;
                    list.innerHTML = '';
                    (items || []).forEach(function (it) {
                        var b = document.createElement('button');
                        b.type = 'button';
                        b.textContent = it.label;
                        b.addEventListener('mousedown', function (ev) { ev.preventDefault(); choose(String(it.id), it.label); });
                        list.appendChild(b);
                    });
                    if (!items || !items.length) list.innerHTML = '<span class="muted">No matches</span>';
                    list.hidden = false;
                });
        };
        input.addEventListener('input', function () {
            hidden.value = '';
            clearTimeout(timer);
            timer = setTimeout(search, 250);
            if (input.value === '' && box.classList.contains('fk-autosubmit')) choose('', '');
        });
        input.addEventListener('focus', function () { if (!input.value) search(); });
        input.addEventListener('blur', function () { setTimeout(function () { list.hidden = true; if (!hidden.value) input.value = ''; }, 150); });
    });

    /* ---------- Role permission grid ---------- */
    document.querySelectorAll('.perm-matrix').forEach(function (grid) {
        var boxes = function (row) { return Array.prototype.slice.call(row.querySelectorAll('input.perm-cb')); };
        var syncRow = function (row) {
            var all = row.querySelector('.row-all');
            var list = boxes(row);
            if (all && list.length) all.checked = list.every(function (cb) { return cb.checked; });
        };
        grid.addEventListener('change', function (ev) {
            var t = ev.target;
            if (t.type !== 'checkbox') return;
            var row = t.closest('tr');
            if (t.classList.contains('row-all')) {
                boxes(row).forEach(function (cb) { cb.checked = t.checked; });
                return;
            }
            var view = row.querySelector('input.perm-cb[data-act="view"]');
            if (t.checked && t.getAttribute('data-act') !== 'view' && view) view.checked = true;   // any action needs view
            if (!t.checked && t.getAttribute('data-act') === 'view') boxes(row).forEach(function (cb) { cb.checked = false; });
            syncRow(row);
        });
        var form = grid.closest('form');
        if (!form) return;
        form.querySelectorAll('[data-preset]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var mode = btn.getAttribute('data-preset');
                grid.querySelectorAll('tbody tr').forEach(function (row) {
                    boxes(row).forEach(function (cb) {
                        cb.checked = mode === 'all' || (mode === 'view' && cb.getAttribute('data-act') === 'view');
                    });
                    syncRow(row);
                });
            });
        });
    });

    /* ---------- Line items (quotations and invoices) ---------- */
    var table = document.getElementById('items-table');
    if (table) {
        var cur = table.getAttribute('data-currency') || '';
        var body = table.querySelector('tbody');
        var discountEl = document.getElementById('t-discount');

        var recalc = function () {
            var sub = 0, lines = [];
            body.querySelectorAll('.item-row').forEach(function (row) {
                var qty = parseFloat(row.querySelector('.item-qty').value) || 0;
                var price = parseFloat(row.querySelector('.item-price').value) || 0;
                var tax = parseFloat(row.querySelector('.item-tax').value) || 0;
                var line = Math.round(qty * price * 100) / 100;
                row.querySelector('.item-total').textContent = fmt(line, cur, 2);
                sub += line;
                lines.push([line, tax]);
            });
            var discount = Math.min(sub, Math.max(0, parseFloat(discountEl.value) || 0));
            var ratio = sub > 0 ? (sub - discount) / sub : 0;
            var taxTotal = 0;
            lines.forEach(function (l) { taxTotal += l[0] * l[1] / 100 * ratio; });
            taxTotal = Math.round(taxTotal * 100) / 100;
            document.getElementById('t-subtotal').textContent = fmt(sub, cur, 2);
            document.getElementById('t-tax').textContent = fmt(taxTotal, cur, 2);
            document.getElementById('t-total').textContent = fmt(sub - discount + taxTotal, cur, 2);
        };

        table.addEventListener('input', recalc);
        discountEl.addEventListener('input', recalc);
        table.addEventListener('change', function (ev) {
            if (!ev.target.classList.contains('item-product')) return;
            var opt = ev.target.options[ev.target.selectedIndex];
            var row = ev.target.closest('.item-row');
            if (opt && opt.value) {
                row.querySelector('.item-desc').value = opt.getAttribute('data-name') || '';
                row.querySelector('.item-unit').value = opt.getAttribute('data-unit') || '';
                row.querySelector('.item-price').value = opt.getAttribute('data-price') || 0;
                row.querySelector('.item-tax').value = opt.getAttribute('data-tax') || 0;
            }
            recalc();
        });
        table.addEventListener('click', function (ev) {
            if (!ev.target.classList.contains('item-remove')) return;
            if (body.querySelectorAll('.item-row').length > 1) {
                ev.target.closest('.item-row').remove();
            } else {
                ev.target.closest('.item-row').querySelectorAll('input').forEach(function (i) { i.value = ''; });
                ev.target.closest('.item-row').querySelector('select').value = '';
            }
            recalc();
        });
        document.getElementById('item-add').addEventListener('click', function () {
            var tpl = document.getElementById('item-template');
            body.appendChild(tpl.content.cloneNode(true));
            recalc();
        });
        recalc();
    }

    /* ---------- Kanban drag and drop ---------- */
    var kanban = document.getElementById('kanban');
    if (kanban) {
        var dragged = null;
        kanban.addEventListener('dragstart', function (ev) {
            var card = ev.target.closest('.kb-card');
            if (!card) return;
            dragged = card;
            card.classList.add('dragging');
            ev.dataTransfer.effectAllowed = 'move';
            ev.dataTransfer.setData('text/plain', card.getAttribute('data-id'));
        });
        kanban.addEventListener('dragend', function () {
            if (dragged) dragged.classList.remove('dragging');
            kanban.querySelectorAll('.kb-col').forEach(function (c) { c.classList.remove('over'); });
        });
        kanban.querySelectorAll('.kb-col').forEach(function (col) {
            col.addEventListener('dragover', function (ev) {
                ev.preventDefault();
                col.classList.add('over');
            });
            col.addEventListener('dragleave', function (ev) {
                if (!col.contains(ev.relatedTarget)) col.classList.remove('over');
            });
            col.addEventListener('drop', function (ev) {
                ev.preventDefault();
                col.classList.remove('over');
                if (!dragged) return;
                var card = dragged;
                var from = card.closest('.kb-col');
                if (from === col) return;
                col.querySelector('.kb-cards').prepend(card);
                var bump = function (c, d) {
                    var el = c.querySelector('.kb-count');
                    el.textContent = Math.max(0, (parseInt(el.textContent, 10) || 0) + d);
                };
                bump(from, -1);
                bump(col, 1);
                var data = new URLSearchParams();
                data.append('csrf', csrf);
                data.append('id', card.getAttribute('data-id'));
                data.append('status', col.getAttribute('data-status'));
                fetch('index.php?p=do&a=lead_move', { method: 'POST', body: data, credentials: 'same-origin' })
                    .then(function (r) { if (!r.ok) throw new Error('failed'); })
                    .catch(function () {
                        from.querySelector('.kb-cards').prepend(card);
                        bump(from, 1);
                        bump(col, -1);
                        window.alert('Could not move the lead. Refresh the page and try again.');
                    });
            });
        });
    }

    /* ---------- Solar calculator ---------- */
    var calc = document.getElementById('calc');
    if (calc) {
        var c = calc.getAttribute('data-currency') || '';
        var val = function (id) { return parseFloat(document.getElementById(id).value) || 0; };
        var set = function (id, text) { document.getElementById(id).textContent = text; };
        var run = function () {
            var bill = val('c-bill'), tariff = val('c-tariff'), gen = val('c-gen'), offset = val('c-offset') / 100;
            var cost = val('c-cost'), subsidy = val('c-subsidy'), panelW = val('c-panel') || 540, area = val('c-area'), esc = val('c-esc') / 100;
            var units = tariff > 0 ? bill / tariff : 0;
            var kw = val('c-kw');
            if (!kw) {
                kw = gen > 0 ? (units * offset) / (gen * 30) : 0;
                kw = Math.ceil(kw * 2) / 2; // round up to the nearest 0.5 kW
            }
            var yearGen = kw * gen * 365;
            var usable = Math.min(yearGen, units * 12);
            var yearSave = usable * tariff;
            var gross = kw * cost;
            var net = Math.max(0, gross - subsidy);
            var life = 0, cum = 0, payback = null;
            for (var y = 1; y <= 25; y++) {
                var s = usable * Math.pow(0.995, y - 1) * tariff * Math.pow(1 + esc, y - 1);
                if (payback === null && cum + s >= net && s > 0) payback = (y - 1) + (net - cum) / s;
                cum += s;
                life += s;
            }
            set('r-kw', kw ? kw.toLocaleString('en-IN') : '–');
            set('r-units', Math.round(units).toLocaleString('en-IN') + ' kWh');
            set('r-panels', Math.ceil(kw * 1000 / panelW) + ' × ' + panelW + ' W');
            set('r-area', Math.round(kw * area).toLocaleString('en-IN') + ' sq ft');
            set('r-gen', Math.round(yearGen).toLocaleString('en-IN') + ' kWh');
            set('r-cost', fmt(gross, c));
            set('r-net', fmt(net, c));
            set('r-msave', fmt(yearSave / 12, c));
            set('r-ysave', fmt(yearSave, c));
            set('r-payback', payback !== null ? payback.toFixed(1) + ' years' : 'More than 25 years');
            set('r-life', fmt(life, c));
            set('r-co2', (yearGen * 0.82 / 1000).toFixed(1) + ' tonnes');
            set('r-trees', Math.round(yearGen * 0.82 / 21).toLocaleString('en-IN'));
            var lead = document.getElementById('c-lead');
            if (lead) {
                lead.href = 'index.php?p=leads&a=new&monthly_bill=' + encodeURIComponent(bill) + '&system_size_kw=' + encodeURIComponent(kw)
                    + '&estimated_value=' + encodeURIComponent(Math.round(gross)) + '&system_type=On-Grid';
            }
        };
        calc.addEventListener('input', run);
        run();
    }
})();
