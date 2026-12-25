// Wspólne dla wszystkich zakładek Samo Sedno: menu, licznik wizyt w stopce i drobne funkcje pomocnicze (SS).
// Ładowany zaraz po menu, bez defer: przewinięcie menu na telefonie dzieje się przed pierwszym malowaniem.
// fb.html (strona robocza) ładuje go z data-visits="off": bez zgłaszania wizyty.
(() => {
  const me = document.currentScript;

  // telefon: zakładki przewijają się w bok, logo jest przyklejone z lewej (style.css). Przewijamy tylko wtedy,
  // gdy aktywna zakładka nie mieści się na ekranie, i tylko tyle, żeby była cała widoczna przed zanikaniem.
  const tabs = document.querySelector(".tabs-in"), cur = tabs && tabs.querySelector("[aria-current]");
  if (cur && tabs.scrollWidth > tabs.clientWidth) {
    const FADE = 32;  // 2rem zanikania przy prawej krawędzi
    const right = cur.offsetLeft + cur.offsetWidth + FADE;
    if (right > tabs.clientWidth) tabs.scrollLeft = right - tabs.clientWidth;
  }

  const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; };
  // odmiana: 1 odcinek, 2–4 odcinki (ale 12–14 odcinków), 5+ odcinków
  const plural = (n, one, few, many) => n === 1 ? one : (n % 10 >= 2 && n % 10 <= 4 && (n % 100 < 12 || n % 100 > 14)) ? few : many;
  const day = iso => new Date(iso).toLocaleDateString("pl-PL", { day: "2-digit", month: "2-digit" });
  const updated = iso => "Ostatnia aktualizacja: " + new Date(iso).toLocaleString("pl-PL", { day: "2-digit", month: "2-digit", hour: "2-digit", minute: "2-digit" });
  window.SS = { el, plural, day, updated };

  if (me && me.dataset.visits === "off") return;
  // licznik wspólny dla stron novvicki.pl: web.js zgłasza wizytę do Splunka,
  // count.php zwraca łączną liczbę sesji tej strony (cache 1 minuta)
  const s = document.createElement("script"); s.src = "https://novvicki.pl/api/web.js"; s.async = true; document.head.append(s);
  fetch("https://novvicki.pl/api/count.php?host=" + location.hostname)
    .then(r => r.ok ? r.json() : null)
    .then(d => {
      if (!d || !d.sessions) return;
      const show = () => {
        const v = document.getElementById("visits");
        if (!v) return;
        v.querySelector("b").textContent = d.sessions.toLocaleString("pl-PL");
        v.hidden = false;
      };
      if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", show); else show();
    })
    .catch(() => {});
})();
