// Kickoff Turf Frontend App (HTML + CSS + JS talking to minimal api.php)
let sessionState = {
    logged_in: false,
    fname: '',
    is_admin: false,
    csrf: '',
    offer_eligible: false,
    offer_amount: 100,
    cancel_hours: 4
};

function esc(s) {
    return String(s ?? '').replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
}

function showFeedback(elId, msg, isErr) {
    const el = document.getElementById(elId);
    if (!el) return;
    el.innerHTML = msg ? '<p class="' + (isErr ? 'err' : 'msg') + '">' + esc(msg) + '</p>' : '';
}

function showFlash(elId) {
    const msg = sessionStorage.getItem('kt_flash');
    if (msg) {
        showFeedback(elId, msg, false);
        sessionStorage.removeItem('kt_flash');
    }
}

async function apiGet(action, params) {
    const qs = new URLSearchParams(Object.assign({ action: action }, params || {}));
    const res = await fetch('api.php?' + qs.toString(), { credentials: 'same-origin' });
    return res.json();
}

async function apiPost(action, data) {
    const body = new URLSearchParams(Object.assign({ action: action, csrf: sessionState.csrf }, data || {}));
    const res = await fetch('api.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString()
    });
    return res.json();
}

// Highlight current page in navigation
function initNavActive() {
    const page = location.pathname.split('/').pop() || 'index.html';
    document.querySelectorAll('nav a').forEach(function (a) {
        const href = (a.getAttribute('href') || '').split('?')[0].split('#')[0];
        if (href === page) a.classList.add('active');
    });
}

// Sync header auth state across all .html pages
async function syncSessionUI() {
    try {
        const data = await apiGet('me');
        if (!data.ok) return;
        sessionState = data;

        const who = document.getElementById('who-bar') || document.querySelector('.who');
        if (who) who.textContent = data.logged_in ? 'Hi, ' + data.fname : '';

        const navUl = document.getElementById('nav-links') || document.querySelector('nav ul');
        if (navUl) {
            navUl.querySelectorAll('.auth-user, .auth-guest').forEach(function (li) { li.style.display = ''; });
            if (data.logged_in) {
                navUl.querySelectorAll('.auth-guest').forEach(function (li) { li.remove(); });
                if (!navUl.querySelector('.auth-user')) {
                    const addLink = function (href, label, id) {
                        const li = document.createElement('li');
                        li.className = 'auth-user';
                        li.innerHTML = '<a href="' + href + '"' + (id ? ' id="' + id + '"' : '') + '>' + label + '</a>';
                        navUl.appendChild(li);
                    };
                    addLink('my-bookings.html', 'MY BOOKINGS');
                    if (data.is_admin) addLink('admin.html', 'ADMIN');
                    addLink('#logout', 'LOGOUT', 'logout-link');
                    const logoutEl = document.getElementById('logout-link');
                    if (logoutEl) {
                        logoutEl.addEventListener('click', async function (e) {
                            e.preventDefault();
                            await apiGet('logout');
                            location.href = 'login.html';
                        });
                    }
                }
            }
            initNavActive();
        }
    } catch (e) {
        // Static preview fallback when PHP server isn't running
    }
}

// Show or hide password on signup form
function showpwd() {
    const x = document.getElementById('pwd');
    if (x) x.type = (x.type === 'password') ? 'text' : 'password';
}

// --- BOOKING PAGE (book.html) ---
async function initBookPage() {
    const app = document.getElementById('book-app');
    if (!app) return;

    const urlParams = new URLSearchParams(location.search);
    let curTurf = urlParams.get('turf') || '';
    let curDate = urlParams.get('date') || '';
    let curSport = urlParams.get('sport') || 'Football';
    let selHour = urlParams.has('hour') ? parseInt(urlParams.get('hour'), 10) : null;

    async function loadSlots() {
        const data = await apiGet('slots', { turf: curTurf, date: curDate });
        if (!data.ok) return;
        curTurf = String(data.turf.id);
        curDate = data.date;

        const turfTabs = document.getElementById('turf-tabs');
        turfTabs.innerHTML = data.turfs.map(function (t) {
            const on = String(t.id) === curTurf ? 'on' : '';
            return '<a class="' + on + '" href="#" data-turf="' + t.id + '">' + esc(t.name) + '</a>';
        }).join('');
        turfTabs.querySelectorAll('a').forEach(function (a) {
            a.addEventListener('click', function (e) {
                e.preventDefault();
                curTurf = a.dataset.turf;
                selHour = null;
                loadSlots();
            });
        });

        const dayTabs = document.getElementById('day-tabs');
        dayTabs.innerHTML = data.days.map(function (d) {
            const on = d.date === curDate ? 'on' : '';
            return '<a class="' + on + '" href="#" data-date="' + d.date + '">' + esc(d.label) + '</a>';
        }).join('');
        dayTabs.querySelectorAll('a').forEach(function (a) {
            a.addEventListener('click', function (e) {
                e.preventDefault();
                curDate = a.dataset.date;
                selHour = null;
                loadSlots();
            });
        });

        document.getElementById('slots-heading').innerHTML = esc(data.date_label) + ' &mdash; ' + esc(data.turf.name);
        document.getElementById('turf-desc').textContent = data.turf.description;

        const grid = document.getElementById('slots-grid');
        grid.innerHTML = data.slots.map(function (s) {
            const peak = s.peak ? ' peak' : '';
            const label = '<b>' + esc(s.label) + '</b>';
            if (s.status === 'taken') {
                return '<span class="slot taken' + peak + '">' + label + '<br>Booked' + (s.booked_by ? ' | ' + esc(s.booked_by) : '') + '</span>';
            }
            if (s.status === 'past') {
                return '<span class="slot past' + peak + '">' + label + '<br>Past</span>';
            }
            return '<a class="slot free' + peak + '" href="#booking-form-wrap" data-hour="' + s.hour + '">' + label + '<br>Rs ' + s.price + '</a>';
        }).join('');

        grid.querySelectorAll('a.free').forEach(function (a) {
            a.addEventListener('click', function (e) {
                e.preventDefault();
                selHour = parseInt(a.dataset.hour, 10);
                renderBookingForm(data);
                document.getElementById('booking-form-wrap').scrollIntoView({ behavior: 'smooth' });
            });
        });

        renderBookingForm(data);
    }

    function renderBookingForm(data) {
        const wrap = document.getElementById('booking-form-wrap');
        if (selHour === null) { wrap.innerHTML = ''; return; }
        const slot = data.slots.find(function (s) { return s.hour === selHour && s.status === 'free'; });
        if (!slot) { wrap.innerHTML = ''; return; }

        if (!sessionState.logged_in) {
            wrap.innerHTML = '<p class="msg"><a href="login.html">Log in</a> or <a href="signup.html">sign up</a> to book this slot.</p>';
            return;
        }

        const nextSlot = data.slots.find(function (s) { return s.hour === selHour + 1 && s.status === 'free'; });
        const p1 = slot.price;
        const p2 = nextSlot ? p1 + nextSlot.price : 0;
        const disc = sessionState.offer_eligible ? sessionState.offer_amount : 0;
        const sports = ['Football', 'Cricket', 'Box cricket', 'Other'];

        wrap.innerHTML = `
            <form id="bookform">
                <fieldset>
                    <legend>${esc(data.turf.name)} &bull; ${esc(data.date_label)} &bull; ${esc(slot.short_label)}</legend>
                    <label>Choose Sport</label>
                    <div class="sport-picker">
                        <div class="sport-option" data-sport="Football"><img src="images/sport-football.jpg" alt="Football"><span>Football</span></div>
                        <div class="sport-option" data-sport="Cricket"><img src="images/sport-cricket.jpg" alt="Cricket"><span>Cricket</span></div>
                        <div class="sport-option" data-sport="Box cricket"><img src="images/sport-box-cricket.jpg" alt="Box cricket"><span>Box Cricket</span></div>
                        <div class="sport-option" data-sport="Other"><img src="images/sport-other.jpg" alt="Other"><span>Other</span></div>
                    </div>
                    <label for="sport-select">Sport
                        <select name="sport" id="sport-select">
                            ${sports.map(function (sp) { return '<option value="' + esc(sp) + '"' + (curSport === sp ? ' selected' : '') + '>' + esc(sp) + '</option>'; }).join('')}
                        </select>
                    </label>
                    <label for="duration">Duration
                        <select name="duration" id="duration">
                            <option value="1">1 hour</option>
                            ${nextSlot ? '<option value="2">2 hours</option>' : ''}
                        </select>
                    </label>
                    <p><b id="total"></b></p>
                    <input type="submit" value="Confirm booking">
                </fieldset>
            </form>
        `;

        const sportSelect = document.getElementById('sport-select');
        const sportCards = wrap.querySelectorAll('.sport-option');
        function syncSport() {
            curSport = sportSelect.value;
            sportCards.forEach(function (c) { c.classList.toggle('selected', c.dataset.sport === curSport); });
        }
        sportCards.forEach(function (c) {
            c.addEventListener('click', function () { sportSelect.value = c.dataset.sport; syncSport(); });
        });
        sportSelect.addEventListener('change', syncSport);
        syncSport();

        const dur = document.getElementById('duration');
        function updTotal() {
            const base = dur.value === '2' ? p2 : p1;
            const total = Math.max(0, base - disc);
            document.getElementById('total').textContent = 'Total: Rs ' + total + (disc ? ' (welcome offer applied)' : '');
        }
        dur.addEventListener('change', updTotal);
        updTotal();

        document.getElementById('bookform').addEventListener('submit', async function (e) {
            e.preventDefault();
            const res = await apiPost('book', {
                turf_id: curTurf,
                date: curDate,
                hour: selHour,
                duration: dur.value,
                sport: sportSelect.value
            });
            if (res.ok) {
                showFeedback('book-feedback', res.message, false);
                selHour = null;
                await syncSessionUI();
                await loadSlots();
            } else {
                showFeedback('book-feedback', res.error || 'Booking failed.', true);
                if (res.redirect) location.href = res.redirect;
            }
        });
    }

    loadSlots();
}

// --- MY BOOKINGS (my-bookings.html) ---
async function initMyBookings() {
    const body = document.getElementById('my-bookings-body');
    if (!body) return;
    showFlash('my-bookings-feedback');
    const data = await apiGet('my_bookings');
    if (!data.ok) {
        if (data.redirect) location.href = data.redirect;
        return;
    }
    const note = document.getElementById('cancel-note');
    if (note) note.textContent = 'Free cancellation closes ' + sessionState.cancel_hours + ' hours before the slot.';

    if (!data.bookings.length) {
        body.innerHTML = '<tr><td colspan="6">No bookings yet. <a href="book.html">Book a slot</a></td></tr>';
        return;
    }
    body.innerHTML = data.bookings.map(function (b) {
        const act = b.can_cancel
            ? '<button type="button" class="btn cancel-btn" data-id="' + b.id + '" style="padding:6px 12px;font-size:13px;">Cancel</button>'
            : '-';
        return '<tr><td>' + esc(b.turf_name) + '</td><td>' + esc(b.play_date) + '</td><td>' + esc(b.time_label) + '</td><td>' + esc(b.sport) + '</td><td>Rs ' + b.to_pay + '</td><td>' + act + '</td></tr>';
    }).join('');

    body.querySelectorAll('.cancel-btn').forEach(function (btn) {
        btn.addEventListener('click', async function () {
            const res = await apiPost('cancel', { id: btn.dataset.id });
            if (res.ok) {
                showFeedback('my-bookings-feedback', res.message, false);
                initMyBookings();
            } else {
                showFeedback('my-bookings-feedback', res.error, true);
            }
        });
    });
}

// --- ADMIN (admin.html) ---
async function initAdminPage() {
    const statsEl = document.getElementById('admin-stats');
    if (!statsEl) return;
    const data = await apiGet('admin');
    if (!data.ok) {
        if (data.redirect) location.href = data.redirect;
        return;
    }
    statsEl.innerHTML = '<b>' + data.stat.hrs + '</b> upcoming hours booked | Expected income: <b>Rs ' + data.stat.inc + '</b>';

    const bBody = document.getElementById('admin-bookings-body');
    bBody.innerHTML = data.bookings.length ? data.bookings.map(function (b) {
        return '<tr><td>' + esc(b.turf) + '</td><td>' + esc(b.play_date) + '</td><td>' + esc(b.time_label) + '</td><td>' + esc(b.fname + ' ' + b.lname) + '</td><td>' + esc(b.phone) + '</td><td>' + esc(b.sport) + '</td><td>Rs ' + b.to_pay + '</td><td><button type="button" class="btn cancel-btn" data-id="' + b.id + '" style="padding:6px 12px;font-size:13px;">Cancel</button></td></tr>';
    }).join('') : '<tr><td colspan="8">No upcoming bookings.</td></tr>';

    bBody.querySelectorAll('.cancel-btn').forEach(function (btn) {
        btn.addEventListener('click', async function () {
            const res = await apiPost('cancel', { id: btn.dataset.id });
            if (res.ok) {
                showFeedback('admin-feedback', res.message, false);
                initAdminPage();
            } else {
                showFeedback('admin-feedback', res.error, true);
            }
        });
    });

    const lBody = document.getElementById('admin-leads-body');
    lBody.innerHTML = data.leads.length ? data.leads.map(function (l) {
        return '<tr><td>' + esc(l.name) + '</td><td>' + esc(l.turf_name) + '</td><td>' + esc(l.city) + '</td><td>' + esc(l.phone) + '</td><td>' + esc(l.created_at) + '</td></tr>';
    }).join('') : '<tr><td colspan="5">No requests yet.</td></tr>';

    const mBody = document.getElementById('admin-messages-body');
    mBody.innerHTML = data.messages.length ? data.messages.map(function (m) {
        return '<tr><td>' + esc(m.name) + '</td><td>' + esc(m.email) + '</td><td>' + esc(m.phone || '-') + '</td><td>' + esc(m.subject) + '</td><td>' + esc(m.message) + '</td><td>' + esc(m.created_at) + '</td></tr>';
    }).join('') : '<tr><td colspan="6">No contact messages yet.</td></tr>';
}

// --- SIMPLE FORM HANDLERS (login, signup, contact, partner) ---
function bindJsonForm(formId, action, feedbackId, onSuccess) {
    const form = document.getElementById(formId);
    if (!form) return;
    form.addEventListener('submit', async function (e) {
        e.preventDefault();
        if (formId === 'signup-form' && form.password.value !== form.cpassword.value) {
            showFeedback(feedbackId, 'Password mismatch.', true);
            return;
        }
        const payload = {};
        new FormData(form).forEach(function (v, k) { payload[k] = v; });
        const res = await apiPost(action, payload);
        if (res.ok) {
            if (onSuccess) onSuccess(res, form);
        } else {
            showFeedback(feedbackId, res.error || 'Request failed.', true);
        }
    });
}

// --- FAQ LIVE SEARCH ---
const faqSearch = document.getElementById('faq-search');
if (faqSearch) {
    const items = document.querySelectorAll('.faq-item');
    faqSearch.addEventListener('input', function () {
        const q = faqSearch.value.trim().toLowerCase();
        items.forEach(function (el) {
            el.style.display = el.textContent.toLowerCase().includes(q) ? '' : 'none';
        });
    });
}

// Boot
document.addEventListener('DOMContentLoaded', async function () {
    initNavActive();
    await syncSessionUI();
    showFlash('login-feedback');

    initBookPage();
    initMyBookings();
    initAdminPage();

    bindJsonForm('login-form', 'login', 'login-feedback', function (res) {
        location.href = res.redirect || 'book.html';
    });
    bindJsonForm('signup-form', 'signup', 'signup-feedback', function (res) {
        sessionStorage.setItem('kt_flash', res.message || 'Account created. Please log in.');
        location.href = res.redirect || 'login.html';
    });
    bindJsonForm('contact-form', 'contact', 'contact-feedback', function (res, form) {
        showFeedback('contact-feedback', res.message, false);
        form.reset();
    });
    bindJsonForm('partner-form', 'partner', 'partner-feedback', function (res, form) {
        showFeedback('partner-feedback', res.message, false);
        form.reset();
    });
});
