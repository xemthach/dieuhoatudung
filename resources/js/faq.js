/**
 * FAQ hub + accordion progressive enhancement.
 * No-JS: answers stay visible. JS collapses after init.
 */

const WHITELIST = ['q', 'topic', 'sort', 'context', 'context_id', 'page'];

function debounce(fn, wait) {
    let timer = 0;
    const wrapped = (...args) => {
        window.clearTimeout(timer);
        timer = window.setTimeout(() => fn(...args), wait);
    };
    wrapped.cancel = () => window.clearTimeout(timer);
    return wrapped;
}

function setItemOpen(item, open) {
    const button = item.querySelector('[data-faq-trigger]');
    const panel = item.querySelector('[data-faq-panel]');
    const icon = item.querySelector('[data-faq-icon]');
    if (!button || !panel) return;
    button.setAttribute('aria-expanded', open ? 'true' : 'false');
    panel.hidden = !open;
    item.classList.toggle('ring-2', open);
    item.classList.toggle('ring-primary-100', open);
    item.classList.toggle('border-primary-300', open);
    if (icon) icon.classList.toggle('rotate-180', open);
}

function hashTargetId() {
    const hash = window.location.hash.replace(/^#/, '');
    return hash || '';
}

function initAccordions(root = document) {
    const scopes = root.matches?.('[data-faq-root]')
        ? [root]
        : [...root.querySelectorAll('[data-faq-root]')];
    if (scopes.length === 0) scopes.push(root);
    const hashId = hashTargetId();
    scopes.forEach((scope) => {
        const firstOpen = scope.dataset?.firstOpen !== 'false';
        const items = [...scope.querySelectorAll('[data-faq-item]')];
        items.forEach((item, index) => {
            const button = item.querySelector('[data-faq-trigger]');
            if (!button) return;
            const openByHash = hashId !== '' && item.id === hashId;
            const openByDefault = hashId === '' && firstOpen && item.dataset.faqOpen === 'true' && index === 0;
            setItemOpen(item, openByHash || openByDefault);
            if (button.dataset.faqBound === '1') return;
            button.dataset.faqBound = '1';
            button.addEventListener('click', () => {
                const expanded = button.getAttribute('aria-expanded') === 'true';
                setItemOpen(item, !expanded);
                if (!expanded && item.id) {
                    history.replaceState(history.state, '', `#${item.id}`);
                }
            });
        });
    });
    if (hashId) {
        const target = document.getElementById(hashId);
        if (target?.hasAttribute('data-faq-item')) {
            target.scrollIntoView({ block: 'start' });
        }
    }
}

function whitelistUrl(inputUrl) {
    const url = new URL(inputUrl, window.location.origin);
    const next = new URL(url.pathname, window.location.origin);
    WHITELIST.forEach((key) => {
        const value = url.searchParams.get(key);
        if (value) next.searchParams.set(key, value);
    });
    return next;
}

function jsonLdNodes(raw) {
    const data = JSON.parse(raw);
    const items = Array.isArray(data) ? data : [data];
    const nodes = [];
    items.forEach((item) => {
        if (!item || typeof item !== 'object') return;
        nodes.push(item);
        if (Array.isArray(item['@graph'])) nodes.push(...item['@graph']);
    });
    return nodes;
}

function isFaqPageScript(script) {
    try {
        return jsonLdNodes(script.textContent || '').some((node) => {
            const type = node['@type'];
            return type === 'FAQPage' || (Array.isArray(type) && type.includes('FAQPage'));
        });
    } catch {
        return false;
    }
}

function applyIncomingHead(parsed) {
    const incomingCanonical = parsed.querySelector('link[rel="canonical"]');
    const currentCanonical = document.head.querySelector('link[rel="canonical"]');
    if (incomingCanonical) {
        if (currentCanonical) {
            currentCanonical.setAttribute('href', incomingCanonical.getAttribute('href') || '');
        } else {
            const link = document.createElement('link');
            link.setAttribute('rel', 'canonical');
            link.setAttribute('href', incomingCanonical.getAttribute('href') || '');
            document.head.appendChild(link);
        }
    }

    const incomingRobots = parsed.querySelector('meta[name="robots"]');
    const currentRobots = document.head.querySelector('meta[name="robots"]');
    if (incomingRobots) {
        if (currentRobots) {
            currentRobots.setAttribute('content', incomingRobots.getAttribute('content') || '');
        } else {
            const meta = document.createElement('meta');
            meta.setAttribute('name', 'robots');
            meta.setAttribute('content', incomingRobots.getAttribute('content') || '');
            document.head.appendChild(meta);
        }
    }

    const incomingFaq = [...parsed.querySelectorAll('script[type="application/ld+json"]')].filter(isFaqPageScript);
    const currentFaq = [...document.head.querySelectorAll('script[type="application/ld+json"]')].filter(isFaqPageScript);
    currentFaq.forEach((script) => script.remove());
    incomingFaq.forEach((script) => {
        const node = document.createElement('script');
        node.type = 'application/ld+json';
        node.textContent = script.textContent || '';
        document.head.appendChild(node);
    });
}

function syncFormFromUrl(form, href) {
    if (!form) return;
    const url = new URL(href, window.location.origin);
    WHITELIST.forEach((key) => {
        if (key === 'page') return;
        const field = form.elements.namedItem(key);
        if (!field || field instanceof RadioNodeList) return;
        field.value = url.searchParams.get(key) || '';
    });
}

function initHub(hub) {
    if (!hub || hub.dataset.faqHubReady === '1' || hub.dataset.faqEnhanced === 'false') return;
    hub.dataset.faqHubReady = '1';

    const form = hub.querySelector('[data-faq-search-form]');
    const input = hub.querySelector('[data-faq-search-input]');
    const status = hub.querySelector('[data-faq-status]');
    const searchEnabled = hub.dataset.searchEnabled !== 'false';
    const wait = Number.parseInt(hub.dataset.debounceMs || '300', 10) || 300;
    let sequence = 0;
    let controller = null;
    let nativeFallback = false;

    const setStatus = (message) => {
        if (status) status.textContent = message;
    };

    const invalidateInFlight = () => {
        sequence += 1;
        controller?.abort();
        controller = null;
        return sequence;
    };

    const replaceResults = (parsed) => {
        const incoming = parsed.querySelector('[data-faq-results]');
        const current = hub.querySelector('[data-faq-results]');
        if (!incoming || !current) return false;
        const active = document.activeElement;
        const restoreSearch = active === input;
        const restoreName = active?.getAttribute?.('name');
        current.replaceWith(incoming);
        applyIncomingHead(parsed);
        initAccordions(hub);
        if (restoreSearch) {
            hub.querySelector('[data-faq-search-input]')?.focus();
        } else if (restoreName) {
            hub.querySelector(`[name="${restoreName}"]`)?.focus();
        }
        const total = incoming.getAttribute('data-total') || '';
        setStatus(total === '0' ? 'Không tìm thấy câu hỏi phù hợp.' : `Đã cập nhật ${total} câu hỏi.`);
        return true;
    };

    const load = async (rawUrl, { push = true, fallback = null } = {}) => {
        const url = whitelistUrl(rawUrl);
        const thisSeq = sequence;
        controller = new AbortController();
        setStatus('Đang tải câu hỏi…');
        try {
            const res = await fetch(url.toString(), {
                method: 'GET',
                headers: { Accept: 'text/html' },
                credentials: 'same-origin',
                signal: controller.signal,
            });
            if (thisSeq !== sequence) return false;
            if (!res.ok) {
                if (fallback) fallback(url);
                else setStatus('Không tải được kết quả. Dùng nút Tìm kiếm.');
                return false;
            }
            const html = await res.text();
            if (thisSeq !== sequence) return false;
            const parsed = new DOMParser().parseFromString(html, 'text/html');
            if (!replaceResults(parsed)) {
                window.location.assign(url.toString());
                return false;
            }
            if (push) {
                history.pushState({ faq: true }, '', url.toString());
            }
            return true;
        } catch (error) {
            if (error?.name === 'AbortError' || thisSeq !== sequence) return false;
            if (fallback) fallback(url);
            else setStatus('Không tải được kết quả. Dùng nút Tìm kiếm.');
            return false;
        }
    };

    const urlFromForm = () => {
        const action = form?.getAttribute('action') || window.location.pathname;
        const url = new URL(action, window.location.origin);
        if (form) {
            const data = new FormData(form);
            WHITELIST.forEach((key) => {
                if (key === 'page') return;
                const value = data.get(key);
                if (value) url.searchParams.set(key, String(value));
            });
        }
        return url;
    };

    const requestFromForm = () => {
        invalidateInFlight();
        return load(urlFromForm(), { push: true });
    };

    const scheduleFormLoad = debounce(() => {
        const thisSeq = sequence;
        if (thisSeq !== sequence) return;
        load(urlFromForm(), { push: true });
    }, wait);

    if (form && searchEnabled) {
        form.addEventListener('submit', (event) => {
            if (nativeFallback) return;
            event.preventDefault();
            scheduleFormLoad.cancel();
            requestFromForm().then((ok) => {
                if (ok) return;
                nativeFallback = true;
                form.submit();
            });
        });
        form.querySelectorAll('select[name="topic"], select[name="sort"]').forEach((select) => {
            select.addEventListener('change', () => {
                scheduleFormLoad.cancel();
                requestFromForm();
            });
        });
        if (input) {
            input.addEventListener('input', () => {
                invalidateInFlight();
                setStatus('Đang tải câu hỏi…');
                scheduleFormLoad();
            });
        }
    }

    hub.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0) return;
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link = event.target.closest('nav[aria-label="Phân trang câu hỏi"] a[href]');
        if (!link || !hub.querySelector('[data-faq-results]')?.contains(link)) return;
        if (link.target && link.target !== '_self') return;
        let url;
        try {
            url = new URL(link.href, window.location.origin);
        } catch {
            return;
        }
        if (url.origin !== window.location.origin) return;
        if (url.pathname !== new URL(window.location.href).pathname) return;
        event.preventDefault();
        scheduleFormLoad.cancel();
        invalidateInFlight();
        load(url, {
            push: true,
            fallback: (next) => window.location.assign(next.toString()),
        });
    });

    window.addEventListener('popstate', () => {
        if (!document.contains(hub)) return;
        scheduleFormLoad.cancel();
        syncFormFromUrl(form, window.location.href);
        invalidateInFlight();
        load(window.location.href, { push: false, fallback: (next) => window.location.assign(next.toString()) });
    });
}

function boot() {
    initAccordions(document);
    document.querySelectorAll('[data-faq-hub]').forEach(initHub);
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
} else {
    boot();
}

window.addEventListener('hashchange', () => initAccordions(document));
