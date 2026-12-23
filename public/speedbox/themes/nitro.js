(() => {
  const motion = {};
  const smoke = async () => {
    const hero = document.querySelector(".arcade"), photo = hero.querySelector(".photo");
    if (photo.decode) await photo.decode();
    const f = Math.PI / 2;
    motion.slip = (t) => 0.5 - 0.405 * Math.cos(f * t) - 0.095 * Math.cos(f * t * 2);
    motion.spin = (t, rear) => rear ? 2.875 * t - 1.27 * Math.sin(f * t) / f - 0.298 * Math.sin(2 * f * t) / (2 * f) : 1.5 * t - 0.32 * Math.sin(f * t) / f;
    const c = document.createElement("canvas");
    c.width = 224;
    c.height = 134;
    c.style.cssText = "position:absolute;pointer-events:none;z-index:-2;";
    hero.insertBefore(c, photo.nextSibling);
    function fit() {
      const w = Math.max(photo.clientWidth, photo.clientHeight * photo.naturalWidth / photo.naturalHeight);
      const h = w * photo.naturalHeight / photo.naturalWidth;
      c.style.width = 0.56 * w + "px";
      c.style.height = 0.64 * h + "px";
      c.style.left = photo.offsetLeft + photo.clientWidth / 2 - 0.06 * w + "px";
      c.style.top = photo.offsetTop + photo.clientHeight / 2 - 0.19 * h + "px";
    }
    fit();
    if (window.ResizeObserver) {
      const observer = new ResizeObserver(fit);
      observer.observe(photo);
      observer.observe(hero);
    } else window.addEventListener("resize", fit);
    const cx = c.getContext("2d"), frame = cx.createImageData(c.width, c.height), buf = frame.data;
    const noise = new Float32Array(65536);
    let seed = 87;
    for (let j = 0; j < noise.length; j++) noise[j] = (seed = Math.imul(seed, 1664525) + 1013904223 >>> 0) / 4294967296;
    function N(x, y) {
      const i = Math.floor(x), j = Math.floor(y);
      let u = x - i, v = y - j;
      u *= u * (3 - 2 * u);
      v *= v * (3 - 2 * v);
      const k = i & 255, m = i + 1 & 255, f2 = (j & 255) << 8, h = (j + 1 & 255) << 8;
      return (noise[f2 + k] * (1 - u) + noise[f2 + m] * u) * (1 - v) + (noise[h + k] * (1 - u) + noise[h + m] * u) * v;
    }
    function F(x, y) {
      return 0.5 * N(x, y) + 0.26 * N(y * 2.12 + 18, -x * 2.12) + 0.138 * N(x * 4.33, y * 4.33) + 0.07 * N(x * 8.92, y * 8.92) + 0.032 * N(y * 17.9, -x * 17.9);
    }
    const clip = (x) => Math.max(0, Math.min(1, x));
    function smooth(x) {
      x = clip(x);
      return x * x * (3 - 2 * x);
    }
    function flow(t) {
      const wind = t * 1.95 - 0.58 * Math.sin(f * t) / f;
      for (let j = 0; j < c.height; j++) {
        let y = j / c.height * 0.64 + 0.31;
        for (let i = 0; i < c.width; i++) {
          let x = i / c.width * 0.56 + 0.44, d = (x - 0.5) * 2, k = (i + j * c.width) * 4;
          buf[k + 3] = 0;
          let r = Math.max(0, d), power = motion.slip(t - 0.77 * r), w = 0.042 + (0.152 + 0.129 * power) * r, mid = 0.741 - 0.076 * r - (0.085 + 0.064 * power) * r * r;
          if (d < -0.085 || y < mid - 2.25 * w || y > 0.88) continue;
          let u = x * 11 - wind, v = y * 6.3 + t * 0.41;
          const qx = F(u + 37.6, v - t * 0.15) - 0.5, qy = F(u * 0.87, v + 27.9) - 0.5;
          const wx = u + 2.4 * qx, wy = v + 2.2 * qy;
          const cloud = F(wx, wy), lobe = F(u * 1.82 - 1.35 * qy, v * 1.75 + 1.66 * qx - t * 0.6);
          const span = (y - mid) / w + 0.85 * qy + 0.44 * qx;
          const wisps = cloud * 0.62 + lobe * 0.38;
          const weight = smooth((d + 0.085) / 0.16) * smooth((0.866 - y) / 0.11) * smooth((y - 0.325) / 0.14);
          const fog = clip((wisps - 0.17) * 2.3 - 0.38 * span * span) * weight;
          let alpha = (0.41 + 0.69 * power + 0.09 * Math.sin(2.55 * t - 7 * r)) * fog;
          const trail = (y - 0.753 + 0.062 * r) / (0.021 + 0.05 * r);
          alpha += (0.21 + 0.21 * power) * weight * clip(1 - trail * trail) * smooth(0.65 + qx * 2);
          const tint = clip(0.23 + r * 0.82);
          const light = 42 * cloud + 34 * lobe - 29;
          buf[k] = 161 + 60 * tint + light;
          buf[k + 1] = 195 - 13 * tint + light;
          buf[k + 2] = 236 + light;
          buf[k + 3] = Math.min(0.88, alpha) * 255;
        }
      }
      cx.putImageData(frame, 0, 0);
    }
    motion.flow = (t) => {
      if (t < 7) {
        flow(t);
        return;
      }
      flow(t);
      const copy = buf.slice();
      flow(t - 8);
      const a = smooth(t - 7);
      for (let i = 3; i < buf.length; i += 4) buf[i] = a * buf[i] + (1 - a) * copy[i];
      cx.putImageData(frame, 0, 0);
    };
    flow(0);
  };
  const wheels = () => {
    const photo = document.querySelector(".arcade .photo"), hero = photo.parentElement;
    const canvas = document.createElement("canvas"), ctx = canvas.getContext("2d");
    canvas.width = 1672;
    canvas.height = 410;
    canvas.style.cssText = "position:absolute;pointer-events:none;z-index:-2";
    hero.insertBefore(canvas, photo.nextSibling);
    function fit() {
      const w = Math.max(photo.clientWidth, photo.clientHeight * 1672 / 941), h = w * 941 / 1672;
      canvas.style.width = w + "px";
      canvas.style.height = h * 410 / 941 + "px";
      canvas.style.left = photo.offsetLeft + photo.clientWidth / 2 - w / 2 + "px";
      canvas.style.top = photo.offsetTop + photo.clientHeight / 2 + h * (401 / 941 - 0.5) + "px";
    }
    fit();
    if (window.ResizeObserver) {
      const observer = new ResizeObserver(fit);
      observer.observe(photo);
      observer.observe(hero);
    } else window.addEventListener("resize", fit);
    const tau = Math.PI * 2, cos = Math.cos, sin = Math.sin, clamp = (x) => Math.min(1, Math.max(0, x));
    const wheels2 = [{ x: 236, y: 510, w: 26.8, h: 80, s: -0.083, hub: 7, rear: false }, { x: 811, y: 574, w: 79.7, h: 109, s: 0.076, hub: 12, rear: true }];
    const disk = (x, y, r, color) => {
      ctx.beginPath();
      ctx.arc(x, y, r, 0, tau);
      ctx.fillStyle = color;
      ctx.fill();
    };
    function ring(x, y, r, width, color, start = 0, end = tau) {
      ctx.lineWidth = width;
      ctx.strokeStyle = color;
      ctx.beginPath();
      ctx.arc(x, y, r, start, end);
      ctx.stroke();
    }
    function fill(points, color) {
      ctx.beginPath();
      points.forEach(([x, y], i) => i ? ctx.lineTo(x, y) : ctx.moveTo(x, y));
      ctx.closePath();
      ctx.fillStyle = color;
      ctx.fill();
    }
    function grad(x, y, u, v, colors) {
      const g = ctx.createLinearGradient(x, y, u, v);
      colors.forEach((c, i) => g.addColorStop(i / (colors.length - 1), c));
      return g;
    }
    function paintWheel(w, t) {
      let { x, y, h, s, hub, rear } = w;
      const a = -tau * motion.spin(t, rear);
      ctx.save();
      ctx.translate(x, y - 401);
      ctx.transform(w.w / 100, 0, s * h / 100, h / 100, 0, 0);
      ctx.beginPath();
      ctx.arc(0, 0, 100, 0, tau);
      ctx.clip();
      const off = hub * 100 / w.w;
      disk(0, 0, 101, "#070b12");
      ring(0, 0, 93, 11, grad(0, -100, 20, 92, ["#10131b", "#0d0d11", "#304560", "#101015", "#779abb"]));
      ring(0, 0, 98, 2.4, grad(0, -100, 15, 94, ["#b4cbeb", "#090e14", "#172f49", "#25324c", "#b8dcf6"]));
      disk(off - 8, 0, 77, grad(0, -75, 0, 75, ["#06070a", "#131721", "#040715", "#101621", "#070910"]));
      for (let i = 0; i < 9; i++) ring(off - 8, 0, 44 + i * 3.9, 0.48, "#8195ad32");
      for (let i = 0; i < 26; i++) {
        let v = i * tau / 26 + a;
        disk(off - 8 + cos(v) * 69, 69 * sin(v), 1.6, "#090c13");
      }
      ctx.save();
      ctx.translate(off - 8, 0);
      if (!rear) ctx.scale(-1, 1);
      ctx.rotate(0.09);
      const brake = grad(-73, -34, -32, 20, ["#ffad16", "#ffdd2e", "#fcae06", "#ba720a"]);
      ring(0, 0, 62, 26, brake, 2.56, 3.72);
      ring(0, 0, 67, 3, "#ffdf59", 2.72, 3.56);
      ring(0, 0, 57, 2, "#633600", 2.65, 3.6);
      ctx.restore();
      disk(off, 0, 26, "#0d1119");
      for (let i = 0; i < 5; i++) {
        let v = a + i * tau / 5;
        const pos = (r, phi, z = 0) => [off * (1 - r / 100) + r * cos(v + phi) + z, r * sin(v + phi)];
        const P = (r, offset, z = 0) => pos(r, offset, z);
        const spec = Math.pow(0.5 + 0.5 * cos(2 * v + 1.13), 3);
        const col = Math.round(140 + spec * 78);
        const edge = "rgb(" + col + "," + (col + 18) + "," + (col + 35) + ")";
        const body = grad(...P(16, 0), ...P(98, 0), ["#566675", "#1c2636", spec > 0.56 ? "#8998ac" : "#49576a", "#303c50", "#131926"]);
        for (const k of [-1, 1]) {
          let l = k < 0 ? -0.14 : 0.065, r = k < 0 ? -0.043 : 0.136;
          let pts = [P(15, k * 0.43), P(52, k * 0.04 - 0.1), P(98, l), P(98, r), P(50, k * 0.05 + 0.08), P(16, k * 0.11)];
          fill(pts.map(([x2, y2]) => [x2 - 6, y2 + 1]), "#05070a");
          fill(pts, body);
          fill([pts[0], pts[1], pts[2], P(98, l + 0.049), P(52, k * 0.04 - 0.01), P(17, k * 0.34)], edge);
        }
      }
      disk(off, 0, 18, "#080c13");
      ring(off, 0, 17, 2, "#606f81");
      for (let i = 0; i < 5; i++) {
        const v = a + tau * i / 5 + 0.6;
        disk(off + 13 * cos(v), 13 * sin(v), 2.3, "#8c9bac");
        disk(off + 13 * cos(v), 13 * sin(v), 1.4, "#161e2d");
      }
      disk(off, 0, 9, "#303b4a");
      disk(off, 0, 6, "#16191d");
      ring(0, 0, 94, 3.7, "#c9eaff", a, a + 0.22);
      ring(0, 0, 94, 4.5, "#ffc839", a + 0.24, a + 0.54);
      ring(0, 0, 94, 2.3, "#70c7ff", a + 2.5, a + 2.68);
      ring(0, 0, 95, 1.85, "#eefaff90", 1.34, 2.45);
      ctx.restore();
    }
    const streaks = Array.from({ length: 46 }, (_, i) => ({ p: i * 0.61803 % 1, l: 55 + 110 * (0.5 + 0.5 * sin(i * 53)), height: 4 + 31 * (0.5 + 0.5 * cos(i * 17.3)), v: 13 + i % 12 }));
    function spray(t, slip) {
      ctx.save();
      ctx.lineCap = "round";
      for (let [i, seed] of streaks.entries()) {
        const f = (seed.p + seed.v * t / 8) % 1;
        let rear = i > 10;
        const x = (rear ? 835 : 247) + (rear ? 2.1 : 1.15) * f * seed.l;
        const y = (rear ? 706 : 607) + i % 11 * 1.38 - 4 * seed.height * f * (1 - f) * (rear ? 1 : 0.52);
        ctx.globalAlpha = (rear ? 0.41 : 0.21) * sin(f * Math.PI) * (0.45 + 0.55 * slip);
        ctx.lineWidth = i % 3 === 0 ? 2 : 1.2;
        ctx.strokeStyle = i % 4 ? "#d9ebff" : "#a6dcff";
        ctx.beginPath();
        ctx.moveTo(x, y - 401);
        ctx.lineTo(x + 4 + i % 6, y - 401 + (f - 0.5) * 4);
        ctx.stroke();
      }
      ctx.restore();
    }
    motion.drive = (t) => {
      ctx.clearRect(0, 0, 1672, 410);
      for (let w of wheels2) for (let j = 0; j < 5; j++) {
        ctx.globalAlpha = j === 0 ? 1 : 0.265;
        paintWheel(w, t + (j - 2) * 178e-5);
      }
      ctx.globalAlpha = 1;
      spray(t, motion.slip(t));
    };
    motion.drive(0);
  };
  if (!matchMedia("(prefers-reduced-motion: reduce)").matches) smoke().then(() => {
    wheels();
    let last = -1;
    window.speedboxAnimate((t) => {
      motion.drive(t % 8);
      if (t - last >= 0.074) {
        last = t;
        motion.flow(t % 8);
      }
    }, 30, document.querySelector(".arcade"));
  }).catch(error => {console.warn(error);
  });
})();
