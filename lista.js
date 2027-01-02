// Lista "Na później": przyciski w Odcinkach i strona lista.html. Ładowany po site.js.
// Lista jest w localStorage tej przeglądarki; po zalogowaniu (konto.php) ta sama na wszystkich urządzeniach.
// Wpis: { id, t: chwila zmiany w ms, d: 1 = usunięty, n: tytuł, c: kanał, s: start w sekundach, l: długość w sekundach }.
// Usunięcie też jest wpisem: przy scalaniu wygrywa nowsza zmiana, więc inne urządzenie nie przywróci odcinka.
(() => {
  const KEY = "ss-lista", ACCOUNT = "ss-konto";
  const { el } = SS;
  const watchers = new Set();
  let memory = [], storage = true;  // gdy przeglądarka blokuje localStorage, lista żyje do zamknięcia karty
  const get = k => { try { return localStorage.getItem(k); } catch { storage = false; return null; } };
  const put = (k, v) => { try { v === null ? localStorage.removeItem(k) : localStorage.setItem(k, v); } catch { storage = false; } };

  const valid = i => i && /^[\w-]{11}$/.test(i.id) && Number.isInteger(i.t);
  function read() {
    const raw = get(KEY);
    if (!storage) return memory;
    try { return (JSON.parse(raw) || []).filter(valid); } catch { return []; }
  }
  function write(items) { memory = items; put(KEY, JSON.stringify(items)); watchers.forEach(f => f()); }
  // dla każdego odcinka zostaje nowsza zmiana
  function merge(a, b) {
    const m = new Map(a.map(i => [i.id, i]));
    for (const i of b) if (valid(i) && (!m.has(i.id) || i.t > m.get(i.id).t)) m.set(i.id, i);
    return [...m.values()];
  }

  const items = () => read().filter(i => !i.d).sort((a, b) => b.t - a.t);
  const has = id => read().some(i => i.id === id && !i.d);
  // odcinek z data/odcinki.json -> wpis listy
  const fromEpisode = e => ({ id: e.id, n: e.title, c: e.channel, s: (e.start_s || 0) > 5 ? e.start_s : 0, l: e.duration || 0 });
  function set(item, on) {
    const old = read(), prev = old.find(i => i.id === item.id);
    const t = Math.max(Date.now(), prev ? prev.t + 1 : 0);
    write([...old.filter(i => i.id !== item.id), { ...prev, ...item, t, d: on ? 0 : 1 }]);
    later();
  }

  // ---------- konto ----------
  async function api(body) {
    const r = await fetch("konto.php", body
      ? { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) } : { cache: "no-store" });
    const d = await r.json().catch(() => ({}));
    return { ...d, status: r.status };
  }
  const logged = () => get(ACCOUNT) === "1";
  let timer = 0, running = null, again = false;
  // jedna synchronizacja naraz; zmiana w trakcie uruchamia następną
  function sync() {
    clearTimeout(timer);
    if (running) { again = true; return running; }
    running = (async () => {
      try {
        const d = await api({ action: "sync", items: read() });
        if (d.status === 401) put(ACCOUNT, null);  // sesja wygasła: lista zostaje w tej przeglądarce
        if (d.ok) write(merge(d.items, read()));
        else watchers.forEach(f => f());
        return d.ok === true;
      } catch { return false; } finally { running = null; if (again) { again = false; if (logged()) sync(); } }
    })();
    return running;
  }
  function later() { if (logged()) { clearTimeout(timer); timer = setTimeout(sync, 800); } }
  async function login(email, code) {
    const d = await api({ action: "login", email, code });
    if (d.ok) { put(ACCOUNT, "1"); await sync(); }
    return d;
  }
  // wylogowanie czyści listę w tej przeglądarce (może być cudza); najpierw zapisujemy ostatnie zmiany
  async function logout() {
    if (!await sync() && logged()) return false;
    const d = await api({ action: "logout" });
    if (d.ok) { put(ACCOUNT, null); write([]); }
    return d.ok === true;
  }
  async function remove() {
    const d = await api({ action: "delete" });
    if (d.ok) { put(ACCOUNT, null); watchers.forEach(f => f()); }
    return d.ok === true;
  }

  // ---------- przycisk przy odcinku ----------
  function button(item, title) {
    const b = el("button", "save"); b.type = "button"; b.dataset.id = item.id;
    const show = () => {
      const on = has(item.id);
      b.textContent = on ? "✓ Na liście" : "+ Na później";
      b.setAttribute("aria-pressed", String(on));
      b.setAttribute("aria-label", "Na później: " + title);
    };
    b.addEventListener("click", () => { set(item, !has(item.id)); show(); });
    b.refresh = show; show();
    return b;
  }

  // zmiana w innej karcie albo na innym urządzeniu
  addEventListener("storage", e => { if (e.key === KEY || e.key === ACCOUNT) watchers.forEach(f => f()); });
  document.addEventListener("visibilitychange", () => { if (document.visibilityState === "visible" && logged()) sync(); });
  watchers.add(() => document.querySelectorAll("button.save").forEach(b => b.refresh && b.refresh()));
  SS.list = { items, has, set, fromEpisode, button, sync, login, logout, remove, logged, api, watch: f => watchers.add(f),
              mark: on => put(ACCOUNT, on ? "1" : null), stored: () => { get(KEY); return storage; } };
  if (logged()) sync();
})();
