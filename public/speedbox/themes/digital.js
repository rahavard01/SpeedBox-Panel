(() => {
  const mode = document.body.dataset.theme.replace(/^./, (letter) => letter.toUpperCase());
  const figure = ((mode2) => {
    const c = document.querySelector(".figure canvas"), g = c.getContext("2d"), pi = Math.PI, cos = Math.cos, sin = Math.sin;
    const palette = { Matrix: ["#51ff9c", "#08c886", "#aaffd5", "#02705e"], Binary: ["#55e8ff", "#348bff", "#c3f8ff", "#086ac3"], Terminal: ["#ce8cff", "#a45bff", "#eedeff", "#713cea"] }[mode2];
    const [a, b, hi, low] = palette;
    function line(d, col, w = 1, glow2 = 0, fill = null) {
      g.beginPath();
      d.forEach(([x, y], i) => i ? g.lineTo(x, y) : g.moveTo(x, y));
      g.lineCap = "round";
      g.lineJoin = "round";
      g.lineWidth = w;
      if (fill) {
        g.closePath();
        g.fillStyle = fill;
        g.fill();
      }
      if (glow2) {
        g.shadowColor = a;
        g.shadowBlur = glow2;
      }
      g.strokeStyle = col;
      g.stroke();
      g.shadowBlur = 0;
    }
    function spark(x, y, r, col) {
      g.fillStyle = col;
      g.beginPath();
      g.arc(x, y, r, 0, pi * 2);
      g.fill();
    }
    function glow(x, y, r, col) {
      const f = g.createRadialGradient(x, y, 0, x, y, r);
      f.addColorStop(0, col);
      f.addColorStop(1, col.slice(0, 7) + "00");
      g.fillStyle = f;
      g.fillRect(x - r, y - r, r * 2, r * 2);
    }
    function gradient(x, y, z, w, ...cols) {
      let f = g.createLinearGradient(x, y, z, w);
      cols.forEach((c2, i) => f.addColorStop(i / (cols.length - 1), c2));
      return f;
    }
    function matrix(t) {
      const angle = 0.69 + 0.14 * sin(t * 0.6), pitch = 0.48 + 0.075 * cos(0.73 * t);
      function p(x, y, z) {
        let tx = cos(angle) * x - sin(angle) * z, tz = sin(angle) * x + cos(angle) * z;
        return [tx, cos(pitch) * y + sin(pitch) * tz];
      }
      const pts = [[1, 1], [1, -1], [-1, -1], [-1, 1], [1, 1]];
      for (let layer = 3; layer >= 0; layer--) {
        let y = layer * 17 - 28, f = (x, z, dy = 0) => p(35 * x, y + dy, 35 * z), surface = pts.map(([x, z]) => f(x, z));
        let side = (u, v, i) => line([f(...u), f(...v), f(...v, 9), f(...u, 9)], a + "a6", 0.7, 0, gradient(-49, 0, 49, 0, "#08a86e", "#005041", "#042c2a"));
        side(pts[3], pts[0], 1);
        side(pts[0], pts[1], 2);
        line(surface, a, 1, 7, gradient(-43, y - 24, 38, y + 21, layer ? "#03735c" : "#27dc91", "#084535", "#097a5c"));
        for (let i = 1; i < 7; i++) {
          const k = i / 3.5 - 1;
          line([f(-1, k), f(1, k)], hi + "46", 0.55);
          line([f(k, -1), f(k, 1)], hi + "46", 0.55);
        }
        line([f(-1, 1), f(1, 1), f(1, -1)], hi, 1, 6);
        for (let i = 0; i < 11; i++) {
          if ((i + layer * 3) % 4 === 0) continue;
          let u = f(1, -0.88 + i * 0.164, 4.3);
          spark(...u, 0.85, hi);
        }
        for (let pt of surface.slice(0, 4)) spark(...pt, 1.5, hi);
      }
    }
    function binary(t) {
      const phase = t * 0.56, tilt = 0.88 + cos(phase) * 0.06, h = -0.65 + 0.16 * sin(phase);
      const coords = (u, v) => {
        const R = 36 + 14 * cos(v), x = R * cos(u), y = R * sin(u), z = 14 * sin(v), Y = y * cos(tilt) - z * sin(tilt);
        return [(x * cos(h) - Y * sin(h)) * 1.09, (x * sin(h) + Y * cos(h)) * 1.09, y * sin(tilt) + z * cos(tilt)];
      };
      let mesh = [];
      for (let j = 0; j < 52; j++) {
        const u = (j + phase * 0.92) * pi / 26;
        for (let k = 0; k < 20; k++) {
          const v = (k + phase * 0.5) * pi / 10;
          let d = [coords(u, v), coords(u + pi / 26, v), coords(u + pi / 26, v + pi / 10), coords(u, v + pi / 10)];
          let z = d.reduce((acc, p) => acc + p[2], 0) / 4;
          mesh.push({ d, z, k, j, v, u });
        }
      }
      mesh.sort((m, n) => m.z - n.z);
      for (let { d, z, k, j, v, u } of mesh) {
        let f = 0.5 + 0.5 * cos(v - 1.6 + cos(u) * 0.68), m = 0.5 + 0.5 * z / 50;
        let shade = "rgb(8," + (30 + 65 * f * m) + "," + (63 + 124 * f * m) + ")";
        line(d, "rgba(85,224,255," + (0.18 + 0.67 * f * m) + ")", 0.6, 0, shade);
        if (j % 2 === 0 && k % 2 === 0) spark(...d[0].slice(0, 2), 0.7, a);
      }
      for (let i = 0; i < 3; i++) {
        let u = t * 0.44 + 2.094 * i, [x, y] = coords(u, 1.6);
        glow(x, y, 10, a + "8c");
        spark(x, y, 1.75, hi);
      }
    }
    function terminal(t) {
      g.rotate(-0.16 + sin(t * 0.52) * 0.04);
      const f = (offset) => {
        let d = [];
        for (let i = 0; i < 4; i++) for (let j = 0; j <= 8; j++) {
          let angle = (i + j / 8) * pi / 2;
          let x = (i === 0 || i === 3 ? 35 : -35) + cos(angle) * 10, y = (i < 2 ? 24 : -24) + sin(angle) * 10;
          d.push([x + offset * 0.61, y + offset + x * 0.078]);
        }
        return d;
      };
      for (let i = 9; i > 0; i--) line(f(i), i === 9 ? a : "#7342b2", 1, 0, low);
      line(f(0), a, 1.3, 12, gradient(-40, -35, 35, 30, "#af63ef", "#492185", "#211741"));
      line([[-44, -17.4], [44, -10.5]], a + "b0", 1);
      for (let i = 0; i < 3; i++) spark(-33 + i * 7, -25 + i * 0.56, 1.85, hi);
      line([[-22, -5], [-9, 8], [-22, 19]], hi, 4.2, 12);
      line([[0, 20], [21, 21.7]], "#9fecff", 4.2, 10);
      line([[42, -3], [42, 14]], a + "52", 1);
    }
    return (t) => {
      g.setTransform(3, 0, 0, 3, 270, 240);
      g.clearRect(-90, -80, 180, 160);
      g.save();
      g.scale(1, 0.18);
      glow(0, 321, 60, b + "88");
      g.restore();
      g.translate(0, -2 + 2.4 * sin(t * 1.3));
      glow(0, 0, 75, b + "48");
      for (let i = 0; i < 26; i++) {
        let x = sin(i * 12 + 2) * 71, y = (i * 47 + 1200 - t * (4 + i % 4)) % 120 - 60;
        spark(x, y, i % 4 === 1 ? 1 : 0.65, a + (i % 3 === 0 ? "a2" : "60"));
      }
      if (mode2 === "Matrix") matrix(t);
      else if (mode2 === "Binary") binary(t);
      else terminal(t);
    };
  })(mode);
  const setup = (mode2) => {
    const canvas = document.createElement("canvas");
    canvas.id = "rain";
    canvas.setAttribute("aria-hidden", "true");
    document.body.prepend(canvas);
    const ctx = canvas.getContext("2d"), scheme = { Matrix: ["80,255,142", "#010906", "#02160df0", "#71ffad", "#032710", "#037842"], Binary: ["65,202,255", "#010816", "#03172cf0", "#68eaff", "#072959", "#086bb7"], Terminal: ["192,135,255", "#0c0616", "#1b0f2af0", "#daa4ff", "#2d1247", "#7838b7"] }[mode2];
    let [color, bg, card, accent, base, btn] = scheme;
    canvas.style.display = "block";
    let w, h, dpr, rs = 2422;
    const rand = () => (rs = Math.imul(rs, 1664525) + 1013904223 >>> 0) / 4294967296;
    let streams = [];
    function setup2() {
      w = innerWidth;
      h = innerHeight;
      dpr = Math.min(1.25, devicePixelRatio, 1900 / Math.max(w, h));
      canvas.width = w * dpr;
      canvas.height = h * dpr;
      canvas.style.cssText = "display:block;position:fixed;height:" + h + "px;width:100%;top:0;bottom:auto";
      ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
      rs = 2422;
      streams = [];
      let gap = mode2 === "Matrix" ? 15 : mode2 === "Binary" ? 20 : 102;
      for (let i = 0; i < Math.ceil(w / gap) + 1; i++) {
        for (let j = 0; j < Math.ceil(h / 380); j++) {
          streams.push({ x: i * gap + (mode2 === "Terminal" ? rand() * 55 - 36 : gap * 0.48), y: (j + rand()) * 380, v: 32 + rand() * 70, l: 8 + Math.floor(rand() * 17), a: 0.38 + rand() * 0.58, k: ~~(rand() * 1280) });
        }
      }
    }
    const glyphs = "01ABCDEF79<>{}=+()[]:;Z@#$234568xyz";
    const parts = ["import { api }", "return data;", "fn.connect()", "const id = 0x2A", "<main>", "end();", "async () => {", "await next()", "0xA037F", "port: 443,", "} else {", "let t = 1;", "[ OK ]", "if (ready) {", "</div>", "init();", "true,", "export { ui }", "</>", "<code>"];
    function paint2(t) {
      ctx.clearRect(0, 0, w, h);
      ctx.direction = "ltr";
      ctx.textAlign = "center";
      for (const s of streams) {
        let term = mode2 === "Terminal", bin = mode2 === "Binary", g = bin ? 18 : 15, l = term ? 10 : s.l;
        let end = (s.y + t * s.v * (term ? 0.55 : bin ? 1.32 : 1)) % (h + g * l) - 12;
        if (bin) {
          const grad = ctx.createLinearGradient(s.x, end - g * l, s.x, end);
          grad.addColorStop(0, "rgba(45,112,255,0)");
          grad.addColorStop(1, "rgba(33,178,255,.34)");
          ctx.globalAlpha = s.a;
          ctx.fillStyle = grad;
          ctx.fillRect(s.x - 1, end - g * l, 1.5, g * l);
        }
        for (let j = 0; j < l; j++) {
          const y = end - j * g;
          if (y < -22 || y > h + 20) continue;
          const n = s.k + j * 31 + Math.floor(t * (bin ? 2 : term ? 0.45 : 3) + j * 0.9);
          const c = term ? parts[n % parts.length] : bin ? String((n + Math.floor(n / 7)) % 2) : glyphs[n % glyphs.length];
          ctx.font = (term ? "bold 12" : bin ? "bold 13" : "bold 14") + "px monospace";
          ctx.fillStyle = j === 0 ? "#e2fffa" : term && j % 3 === 1 ? "#65def9" : "rgb(" + color + ")";
          ctx.globalAlpha = (1 - j / l) ** 1.3 * s.a * (term ? 1.26 : bin ? 1.24 : 0.95);
          if (j === 0) {
            ctx.shadowColor = accent;
            ctx.shadowBlur = 8;
          }
          ctx.fillText(c, s.x, y);
          ctx.shadowBlur = 0;
        }
      }
    }
    setup2();
    return paint2;
  };
  let rain = setup(mode);
  window.addEventListener("resize", () => {
    document.getElementById("rain").remove();
    rain = setup(mode);
    paint(1.4);
  });
  function paint(t) {
    rain(t);
    figure(t);
  }
  window.speedboxAnimate(paint, 18);
})();
