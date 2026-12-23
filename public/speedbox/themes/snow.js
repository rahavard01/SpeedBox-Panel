(() => {
  const setup = () => {
    const c = document.createElement("canvas");
    c.id = "flakes";
    c.setAttribute("aria-hidden", "true");
    document.body.append(c);
    const ctx = c.getContext("2d"), rand = () => (seed = Math.imul(1664525, seed) + 1013904223 >>> 0) / 4294967296;
    let seed = 1357, w = document.documentElement.clientWidth, h = Math.max(innerHeight, document.body.offsetHeight), d = Math.min(1.5, devicePixelRatio, 3500 / Math.max(w, h));
    c.width = w * d;
    c.height = h * d;
    c.style.height = h + "px";
    ctx.setTransform(d, 0, 0, d, 0, 0);
    const rects = (s) => [...document.querySelectorAll(s)].map((e) => {
      const r = e.getBoundingClientRect();
      r.y += scrollY;
      return r;
    });
    const avoid = rects(".who,.mainval,.address,.code,.copy,.info,.guide,.bardata,.notice,.subscription-bot-link,header b,.heading,.acts,.bar,#subscriptionConnection,.reservation-note");
    const safe = (x, y) => !avoid.some((r) => x >= r.left - 2 && x <= r.right + 2 && y >= r.top - 3 && y <= r.bottom + 3);
    const terrain = rects(".sum,.learn,.linkpanel").map((r, k) => {
      const len = Math.floor(r.width) - 21;
      const shape = Array.from({ length: len }, (_, i) => {
        const edge = Math.min(1, i / 18, (len - i - 1) / 18);
        const thick = 6 + 1.65 * Math.sin(i * 0.048 + k * 2) + 1.2 * Math.sin(i * 0.084) + 0.5 * Math.sin(i * 0.157 + k) + 0.27 * Math.sin(i * 0.37) + 0.32 * rand();
        return Math.max(0, thick * Math.pow(edge, 0.45));
      });
      return { x: r.x + 10, y: r.y + 1, len, shape, k };
    });
    const pool = Array.from({ length: Math.min(930, Math.round(w * h / 1360)) }, (_, i) => {
      const z = rand() ** 2;
      return { x: rand() * w, y: rand() * h, r: 0.42 + z * 1.85, speed: 31 + 64 * z, f: rand() * 6.283, a: 0.38 + 0.59 * rand(), near: i % 29 === 1 };
    });
    const touches = terrain.map((s) => Array.from({ length: Math.floor(s.len * 0.28) }, () => [rand() * s.len, rand() * 11, rand() * 0.8 + 0.36, rand() * 3]));
    function flake(x, y, r, a, blur) {
      ctx.globalAlpha = a;
      ctx.fillStyle = "#f5fcff";
      if (blur > 0) {
        ctx.shadowColor = "#e5f4ff";
        ctx.shadowBlur = blur;
      }
      ctx.beginPath();
      ctx.arc(x, y, r, 0, Math.PI * 2);
      ctx.fill();
      ctx.shadowBlur = 0;
    }
    function cap(s, t) {
      let { x, y, len, shape, k } = s;
      let amount = 1 - Math.exp(-t * 0.225);
      const level = (i) => amount * shape[i] * (1 + Math.sin(i * 0.09 + k) * Math.exp(-t * 0.47));
      if (t < 0.04) return;
      ctx.globalAlpha = Math.min(1, t * 0.84);
      ctx.save();
      ctx.translate(x, y);
      let g = ctx.createLinearGradient(0, -7 * amount, 0, 3);
      g.addColorStop(0, "#ffffff");
      g.addColorStop(0.47, "#e2f0ff");
      g.addColorStop(0.82, "#a4c8ea");
      g.addColorStop(1, "#638bb3");
      ctx.fillStyle = g;
      ctx.shadowColor = "#062d555e";
      ctx.shadowBlur = 4;
      ctx.shadowOffsetY = 2;
      ctx.beginPath();
      ctx.moveTo(0, 0);
      for (let i = 1; i < len; i++) ctx.lineTo(i, -level(i));
      for (let i = len - 1; i >= 0; i--) {
        let l = level(i);
        ctx.lineTo(i, l * (0.25 + 0.14 * Math.sin(0.12 * i + k) + 0.07 * Math.cos(0.31 * i)));
      }
      ctx.closePath();
      ctx.fill();
      ctx.shadowBlur = 0;
      ctx.shadowOffsetY = 0;
      ctx.fillStyle = "#ffffffaa";
      for (let i = 1; i < len - 1; i += 3) {
        let ht = level(i);
        ctx.fillRect(i, -ht + 0.2, 1, 0.55);
        if (i % 7 === 0) ctx.fillRect(i + 1, -ht * 0.65, 0.7, 0.7);
      }
      ctx.restore();
      for (const [u, start, r, f] of touches[k]) {
        let age = (t + 11 - start) % 11, px = Math.floor(u);
        if (age < 0.65) flake(x + u - 5 * age, y - level(px) - age * 18, r, 0.85 * (1 - age / 0.7), 0);
      }
    }
    const hero = rects(".winter")[0];
    function paint2(t) {
      ctx.clearRect(0, 0, w, h);
      for (const s of pool) {
        const x = (s.x + w + t * (5 + s.speed * 0.046) + 7 * Math.sin(s.f + t * 1.05) + 4 * Math.sin(0.5 * t)) % w;
        const y = (s.y + t * s.speed) % h;
        const inSky = x > hero.left && x < hero.right && y > hero.top && y < hero.bottom;
        if (!safe(x, y)) continue;
        const edge = x < 14 || x > w - 14 || w > 980 && (x < (w - 1040) / 2 || x > (w + 1040) / 2);
        let a = s.a * (inSky || edge || y < hero.top ? 1 : 0.54);
        if (s.near) {
          const rad = s.r * 2.4;
          const gl = ctx.createRadialGradient(x, y, 0, x, y, rad * 1.6);
          gl.addColorStop(0, "#e9f6ffcc");
          gl.addColorStop(0.4, "#e9f6ff80");
          gl.addColorStop(1, "#e9f6ff00");
          ctx.fillStyle = gl;
          ctx.globalAlpha = a * 0.96;
          ctx.fillRect(x - rad * 1.6, y - rad * 1.6, rad * 3.2, rad * 3.2);
        } else flake(x, y, s.r, a * (0.89 + 0.1 * Math.sin(s.f + t * 1.2)), s.r > 1.35 ? 3 : 0);
      }
      for (let s of terrain) cap(s, t);
      ctx.globalAlpha = 1;
    }
    return paint2;
  };
  let paint = setup();
  let time = 1.4;
  function resize() {
    document.getElementById("flakes").remove();
    paint = setup();
    paint(time);
  }
  ;
  if (window.ResizeObserver) new ResizeObserver(resize).observe(document.body);
  else window.addEventListener("resize", resize);
  window.speedboxAnimate((t) => {
    time = t;
    paint(t);
  }, 22);
})();
